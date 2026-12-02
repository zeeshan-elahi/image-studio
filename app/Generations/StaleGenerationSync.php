<?php

namespace App\Generations;

use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeRejectedRequest;
use App\Pixelforge\PixelforgeTemporarilyUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The safety net under webhooks. Pixelforge doesn't guarantee delivery, so once a minute this:
 *
 * 1. Polls generations Pixelforge has accepted but we haven't heard about for a while, and applies
 *    what it returns through the same state machine a webhook would use.
 * 2. Re-queues generations still "submitting" whose submission job seems to have died (the worker
 *    restarted, the job was lost). Resending is safe: the Idempotency-Key is our uuid, so Pixelforge
 *    returns the generation it already made instead of making (and billing) another.
 * 3. Logs, once each, generations too old to keep chasing (see Generation::needsReview). Both
 *    steps above leave those alone.
 */
class StaleGenerationSync
{
	/**
	 * A generation is polled once we've heard nothing about it for this long.
	 */
	public const POLL_AFTER_SECONDS = 60;

	/**
	 * Most polls per run. Pixelforge allows 60 requests a minute across the account, and submissions
	 * share that allowance, so the poller takes well under half of it.
	 */
	public const MAXIMUM_POLLS_PER_RUN = 20;

	/**
	 * A "submitting" generation untouched for this long is assumed to have lost its job. Longer than
	 * the job's usual backoff; if a job is in fact still waiting, its unique lock drops the second
	 * one. This is also how often an unconfirmed submission is retried.
	 */
	public const RESUBMIT_AFTER_SECONDS = 300;

	/**
	 * Most submissions re-queued per run; the oldest go first and the rest wait their turn.
	 */
	public const MAXIMUM_RESUBMITS_PER_RUN = 20;

	public function __construct(
		private PixelforgeClient $pixelforge,
		private GenerationStateMachine $stateMachine,
	) {}

	/**
	 * @return array{polled: int, resubmitted: int}
	 */
	public function run(): array
	{
		$polledCount = $this->pollQuietGenerations();
		$resubmittedCount = $this->resubmitAbandonedSubmissions();
		$this->logGenerationsNeedingReview();

		return ['polled' => $polledCount, 'resubmitted' => $resubmittedCount];
	}

	private function pollQuietGenerations(): int
	{
		$quietSince = CarbonImmutable::now()->subSeconds(self::POLL_AFTER_SECONDS);
		$activeStatuses = [GenerationStatus::Queued, GenerationStatus::Processing];
		$oldestToPoll = CarbonImmutable::now()->subSeconds(Generation::POLL_FOR_SECONDS);

		$quietGenerations = Generation::query()
			->whereIn('status', $activeStatuses)
			->where(function ($query) use ($oldestToPoll) {
				$query->where('accepted_at', '>', $oldestToPoll)
					->orWhere(fn ($fallback) => $fallback->whereNull('accepted_at')->where('created_at', '>', $oldestToPoll));
			})
			->whereNotNull('provider_generation_id')
			->where(function ($query) use ($quietSince) {
				$query->where('last_synced_at', '<', $quietSince)->orWhereNull('last_synced_at');
			})
			->orderBy('last_synced_at')
			->limit(self::MAXIMUM_POLLS_PER_RUN)
			->get();

		$polledCount = 0;

		foreach ($quietGenerations as $generation) {
			$providerGenerationId = $generation->provider_generation_id;

			try {
				$generationObject = $this->pixelforge->getGeneration($providerGenerationId);
				$snapshot = ProviderSnapshot::fromPixelforge($generationObject);
				$this->stateMachine->apply($snapshot);
				$polledCount++;
			} catch (PixelforgeTemporarilyUnavailable $exception) {
				// Stop here and let the next run carry on. Unless we are rate limited, this record
				// goes to the back first, in case it is the one that keeps failing.
				Log::info('Polling paused: Pixelforge is temporarily unavailable.', ['code' => $exception->errorCode]);

				if (! $exception->isLimit()) {
					$this->markChecked($generation);
				}

				break;
			} catch (PixelforgeRejectedRequest $exception) {
				Log::warning('Pixelforge refused a poll; skipping this generation.', ['generation_id' => $generation->id, 'code' => $exception->errorCode]);
				$this->markChecked($generation);
			} catch (Throwable $exception) {
				// One unreadable record must not stop the others, or the resubmissions.
				report($exception);
				$this->markChecked($generation);
			}
		}

		return $polledCount;
	}

	/**
	 * Moves a record whose check failed to the back of the polling order. Only that column is
	 * written, so a status a webhook has changed meanwhile is left alone.
	 */
	private function markChecked(Generation $generation): void
	{
		Generation::query()->whereKey($generation->id)->update(['last_synced_at' => CarbonImmutable::now()]);
	}

	private function resubmitAbandonedSubmissions(): int
	{
		$abandonedSince = CarbonImmutable::now()->subSeconds(self::RESUBMIT_AFTER_SECONDS);

		$oldestToSend = CarbonImmutable::now()->subSeconds(Generation::SEND_FOR_SECONDS);

		$abandonedGenerations = Generation::query()
			->where('status', GenerationStatus::Submitting)
			->where('created_at', '>', $oldestToSend)
			->where('updated_at', '<', $abandonedSince)
			->orderBy('updated_at')
			->limit(self::MAXIMUM_RESUBMITS_PER_RUN)
			->get();

		foreach ($abandonedGenerations as $generation) {
			// Touching the row restarts the clock, so the next run doesn't queue it again straight away.
			$generation->touch();

			$generationId = $generation->id;
			SubmitGeneration::dispatch($generationId);
		}

		return $abandonedGenerations->count();
	}

	private function logGenerationsNeedingReview(): void
	{
		$unfinishedStatuses = [GenerationStatus::Submitting, GenerationStatus::Queued, GenerationStatus::Processing];

		$unloggedGenerations = Generation::query()
			->whereIn('status', $unfinishedStatuses)
			->whereNull('review_logged_at')
			->get()
			->filter(fn (Generation $generation) => $generation->needsReview());

		foreach ($unloggedGenerations as $generation) {
			Log::warning('A generation needs review: automatic checks have stopped.', ['generation_id' => $generation->id, 'status' => $generation->status->value]);
			Generation::query()->whereKey($generation->id)->update(['review_logged_at' => CarbonImmutable::now()]);
		}
	}
}
