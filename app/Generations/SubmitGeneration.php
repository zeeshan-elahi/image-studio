<?php

namespace App\Generations;

use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeRejectedRequest;
use App\Pixelforge\PixelforgeTemporarilyUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends a generation to Pixelforge, retrying with a growing delay.
 *
 * Every attempt sends the same Idempotency-Key (our uuid), so a retry returns the generation an
 * earlier attempt created instead of making and billing a second one.
 *
 * The rule that protects the money: a generation is only failed here when we know Pixelforge has
 * nothing for it. unconfirmed_since is saved before each request, so even a killed worker leaves
 * it set, and it is cleared only by an answer proving that this request created nothing when no
 * earlier one was in doubt. While it is set, running out of attempts ends the job but leaves the
 * generation "submitting"; StaleGenerationSync queues it again later with the same key, until
 * the generation is Generation::SEND_FOR_SECONDS old. After that only an operator resends it.
 *
 * Run one queue worker. The unique lock normally keeps one job per generation, but it can expire
 * while a job is still waiting. With one worker two copies still run one after the other; with
 * several, one could fail a generation while the other's request is still unanswered.
 */
class SubmitGeneration implements ShouldBeUnique, ShouldQueue
{
	use Queueable;

	/**
	 * Requests that may fail before we stop retrying quickly. Limit waits are not counted.
	 */
	public const MAXIMUM_ATTEMPTS = 8;

	/**
	 * Waits for a rate or concurrency limit before giving up (about half an hour in all).
	 */
	public const MAXIMUM_LIMIT_WAITS = 40;

	/**
	 * Rejections that mean the prompt or parameters can never be accepted. Any other rejection
	 * (a bad key, the daily quota) says nothing about what an earlier attempt created.
	 */
	private const FINAL_REJECTION_STATUSES = [400, 422];

	/**
	 * Rejections that never fail a generation: request timeout and idempotency key conflict.
	 */
	private const POSSIBLY_CREATED_STATUSES = [408, 409];

	/**
	 * Our own wait before each retry, in seconds; Pixelforge's Retry-After wins when it is longer.
	 */
	private const BACKOFF_SECONDS = [2, 5, 10, 20, 30, 60];

	/**
	 * The limits above end the job, so the queue's own attempt count must not.
	 */
	public int $tries = 0;

	/**
	 * A backstop for errors thrown outside the handling below, such as the database being down.
	 */
	public int $maxExceptions = 3;

	/**
	 * Seconds the queue waits after such an error.
	 *
	 * @var array<int, int>
	 */
	public array $backoff = [10, 30, 60];

	/**
	 * One job per generation, so two can't overwrite each other's unconfirmed_since. The lock
	 * expires after this long in case a job is ever lost.
	 */
	public int $uniqueFor = 3600;

	public function __construct(public int $generationId, public bool $isOperatorResend = false) {}

	public function uniqueId(): string
	{
		return (string) $this->generationId;
	}

	public function handle(PixelforgeClient $pixelforge, GenerationStateMachine $stateMachine): void
	{
		$generation = Generation::find($this->generationId);
		$isStillSubmitting = ($generation !== null && $generation->status === GenerationStatus::Submitting) ? true : false;

		// A webhook (or an earlier attempt) may already have told us Pixelforge accepted it.
		if (! $isStillSubmitting) {
			return;
		}

		// A job held up in the queue must not send long after the user asked.
		if ($generation->needsReview() && ! $this->isOperatorResend) {
			return;
		}

		$wasAlreadyUnconfirmed = ($generation->unconfirmed_since !== null) ? true : false;

		if (! $wasAlreadyUnconfirmed) {
			$generation->unconfirmed_since = CarbonImmutable::now();
		}

		$generation->submission_attempts++;
		$generation->save();

		$parameters = $this->parametersFor($generation);

		try {
			$generationObject = $pixelforge->createGeneration($generation->uuid, $parameters);
			$snapshot = ProviderSnapshot::fromPixelforge($generationObject);
			$stateMachine->apply($snapshot);
		} catch (PixelforgeTemporarilyUnavailable $exception) {
			$this->handleTemporaryError($generation, $exception, $wasAlreadyUnconfirmed, $stateMachine);
		} catch (PixelforgeRejectedRequest $exception) {
			$this->handleRejection($generation, $exception, $wasAlreadyUnconfirmed, $stateMachine);
		} catch (Throwable $exception) {
			// A response we couldn't parse or apply. Pixelforge may well have the generation.
			report($exception);
			$this->retryIfAttemptsLeft($generation, 0);
		}
	}

	/**
	 * The create request body. Reference images are only sent when there are some, and our uuid
	 * goes in metadata so webhooks can be matched to this row even before we know Pixelforge's id.
	 *
	 * @return array<string, mixed>
	 */
	private function parametersFor(Generation $generation): array
	{
		$parameters = [
			'prompt' => $generation->prompt,
			'size' => $generation->size,
			'quality' => $generation->quality,
			'metadata' => ['generation_uuid' => $generation->uuid],
		];

		$referenceImages = $generation->reference_images;
		$hasReferenceImages = (is_array($referenceImages) && count($referenceImages) > 0) ? true : false;

		if ($hasReferenceImages) {
			$parameters['reference_images'] = $referenceImages;
		}

		return $parameters;
	}

	private function handleTemporaryError(Generation $generation, PixelforgeTemporarilyUnavailable $exception, bool $wasAlreadyUnconfirmed, GenerationStateMachine $stateMachine): void
	{
		$retryAfterSeconds = $exception->retryAfterSeconds;

		if ($exception->isOutcomeUnknown()) {
			$this->retryIfAttemptsLeft($generation, $retryAfterSeconds);

			return;
		}

		// This request created nothing, so it leaves no doubt of its own behind.
		if (! $wasAlreadyUnconfirmed) {
			$generation->unconfirmed_since = null;
			$generation->save();
		}

		if ($exception->isLimit()) {
			// Waiting our turn is not a failed attempt.
			$generation->submission_attempts--;
			$generation->limit_waits++;
			$generation->save();

			$waitsMade = $generation->limit_waits;
			$hasWaitsLeft = ($waitsMade < self::MAXIMUM_LIMIT_WAITS) ? true : false;

			if ($hasWaitsLeft) {
				$this->releaseAfterBackoff($waitsMade, $retryAfterSeconds);

				return;
			}
		} elseif ($this->retryIfAttemptsLeft($generation, $retryAfterSeconds)) {
			return;
		}

		if ($wasAlreadyUnconfirmed) {
			return;
		}

		$errorMessage = 'We gave up waiting for Pixelforge: '.$exception->getMessage();
		$stateMachine->failBeforeAcceptance($generation, $exception->errorCode, $errorMessage);
	}

	private function handleRejection(Generation $generation, PixelforgeRejectedRequest $exception, bool $wasAlreadyUnconfirmed, GenerationStateMachine $stateMachine): void
	{
		$isFinalRejection = (in_array($exception->httpStatus, self::FINAL_REJECTION_STATUSES, true)) ? true : false;
		// A conflict means Pixelforge has already seen this key, and a request timeout doesn't say
		// what was done with the request. Either way it may hold a generation.
		$mayExist = (in_array($exception->httpStatus, self::POSSIBLY_CREATED_STATUSES, true)) ? true : false;
		$isUnsettled = (($wasAlreadyUnconfirmed && ! $isFinalRejection) || $mayExist) ? true : false;

		if ($isUnsettled) {
			Log::warning('Pixelforge rejected a request without settling an unconfirmed generation.', ['generation_id' => $generation->id, 'code' => $exception->errorCode]);

			return;
		}

		$stateMachine->failBeforeAcceptance($generation, $exception->errorCode, $exception->getMessage());
	}

	/**
	 * Puts the job back on the queue unless the attempts are used up. Returns whether it did.
	 */
	private function retryIfAttemptsLeft(Generation $generation, int $retryAfterSeconds): bool
	{
		$attemptsMade = $generation->submission_attempts;
		$hasAttemptsLeft = ($attemptsMade < self::MAXIMUM_ATTEMPTS) ? true : false;

		if ($hasAttemptsLeft) {
			$this->releaseAfterBackoff($attemptsMade, $retryAfterSeconds);
		}

		return $hasAttemptsLeft;
	}

	private function releaseAfterBackoff(int $timesTried, int $retryAfterSeconds): void
	{
		$backoffIndex = min($timesTried, count(self::BACKOFF_SECONDS)) - 1;
		$ourBackoffSeconds = self::BACKOFF_SECONDS[$backoffIndex];
		$delaySeconds = max($ourBackoffSeconds, $retryAfterSeconds);

		$this->release($delaySeconds);
	}
}
