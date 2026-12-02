<?php

namespace App\Generations;

use App\Pricing\CostCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The one place a generation's status and money change in response to Pixelforge.
 *
 * Webhook events, polls and the create response all arrive here as a ProviderSnapshot. Each is
 * applied inside a transaction that locks the generation row, so two deliveries of the same news
 * can't race. A snapshot only takes effect if it moves the generation forward; succeeded and failed
 * are final. The charge is written in the same transaction as the move into succeeded, and the
 * ledger's unique generation_id backs that up, so a generation is charged exactly once.
 */
final class GenerationStateMachine
{
	public function __construct(private CostCalculator $costCalculator) {}

	/**
	 * Applies what Pixelforge reports. Returns the generation, or null when it isn't one of ours.
	 */
	public function apply(ProviderSnapshot $snapshot): ?Generation
	{
		return DB::transaction(function () use ($snapshot) {
			$generation = $this->lockedGenerationFor($snapshot);

			if ($generation === null) {
				return null;
			}

			$this->recordProviderIdentity($generation, $snapshot);

			$currentStatus = $generation->status;
			$isStepForward = $currentStatus->canMoveTo($snapshot->status);

			if ($isStepForward) {
				$this->moveForward($generation, $snapshot);
			}

			$generation->last_synced_at = CarbonImmutable::now();
			$generation->save();

			return $generation;
		});
	}

	/**
	 * Marks a generation failed because Pixelforge never accepted it (the prompt was blocked, a
	 * parameter was invalid, or every attempt was turned away). The caller must only do this when
	 * it knows Pixelforge has nothing for it; see SubmitGeneration. Does nothing if Pixelforge has
	 * meanwhile reported on it, e.g. a webhook arrived while we were retrying.
	 */
	public function failBeforeAcceptance(Generation $generation, string $errorCode, string $errorMessage): Generation
	{
		return DB::transaction(function () use ($generation, $errorCode, $errorMessage) {
			$lockedGeneration = Generation::query()->whereKey($generation->id)->lockForUpdate()->firstOrFail();
			$isStillSubmitting = ($lockedGeneration->status === GenerationStatus::Submitting) ? true : false;

			if (! $isStillSubmitting) {
				return $lockedGeneration;
			}

			$lockedGeneration->status = GenerationStatus::Failed;
			$lockedGeneration->unconfirmed_since = null;
			$lockedGeneration->provider_cost_nanodollars = 0;
			$lockedGeneration->user_price_nanodollars = 0;
			$lockedGeneration->error_code = $errorCode;
			$lockedGeneration->error_message = $errorMessage;
			$lockedGeneration->completed_at = CarbonImmutable::now();
			$lockedGeneration->save();

			return $lockedGeneration;
		});
	}

	/**
	 * Finds the generation by Pixelforge's id, or by our uuid in its metadata when a webhook
	 * arrives before the create request has returned and the id hasn't been stored yet. A uuid
	 * match that already holds a different Pixelforge id is another generation, and is refused.
	 */
	private function lockedGenerationFor(ProviderSnapshot $snapshot): ?Generation
	{
		$generation = Generation::query()
			->where('provider_generation_id', $snapshot->providerGenerationId)
			->lockForUpdate()
			->first();

		$canMatchByUuid = ($generation === null && $snapshot->generationUuid !== null) ? true : false;

		if ($canMatchByUuid) {
			$generation = Generation::query()
				->where('uuid', $snapshot->generationUuid)
				->lockForUpdate()
				->first();

			// Checked here rather than in the query: another transaction may be saving this same id
			// while we wait for the lock, and the row must still match once we get it.
			$storedProviderId = $generation?->provider_generation_id;
			$holdsAnotherId = ($storedProviderId !== null && $storedProviderId !== $snapshot->providerGenerationId) ? true : false;

			if ($holdsAnotherId) {
				Log::warning('Ignored a Pixelforge update: its uuid belongs to a generation with a different Pixelforge id.', [
					'generation_id' => $generation->id,
					'received_provider_id' => $snapshot->providerGenerationId,
				]);

				return null;
			}
		}

		return $generation;
	}

	private function recordProviderIdentity(Generation $generation, ProviderSnapshot $snapshot): void
	{
		// Pixelforge has told us about it, so nothing is in doubt any more.
		$generation->unconfirmed_since = null;

		if ($generation->provider_generation_id === null) {
			$generation->provider_generation_id = $snapshot->providerGenerationId;
			$generation->accepted_at = CarbonImmutable::now();
			// If it gets stuck again after this, it should be logged again.
			$generation->review_logged_at = null;
		}

		if ($generation->provider_created_at === null) {
			$generation->provider_created_at = $snapshot->createdAt;
		}
	}

	private function moveForward(Generation $generation, ProviderSnapshot $snapshot): void
	{
		$generation->status = $snapshot->status;

		if ($snapshot->startedAt !== null) {
			$generation->started_at = $snapshot->startedAt;
		}

		if ($snapshot->status === GenerationStatus::Succeeded) {
			$this->recordSuccessAndCharge($generation, $snapshot);
		}

		if ($snapshot->status === GenerationStatus::Failed) {
			$this->recordFailure($generation, $snapshot);
		}
	}

	private function recordSuccessAndCharge(Generation $generation, ProviderSnapshot $snapshot): void
	{
		$usage = $snapshot->usage;
		$rates = $snapshot->rates;
		$completedAt = $snapshot->completedAt;
		$hasBillingData = ($usage !== null && $rates !== null && $completedAt !== null) ? true : false;

		// Without usage we can't know the cost. Throwing rolls the transaction back, and the
		// webhook answers with an error so Pixelforge retries; a poll can also fill it in later.
		if (! $hasBillingData) {
			throw new RuntimeException("Generation {$snapshot->providerGenerationId} succeeded without usage, rates or a completion time.");
		}

		$providerCost = $this->costCalculator->providerCost($usage, $rates);
		$userPrice = $this->costCalculator->userPrice($providerCost);

		$generation->usage = $usage->toPixelforge();
		$generation->billing_rates = $rates->toPixelforge();
		$generation->provider_cost_nanodollars = $providerCost->amount;
		$generation->user_price_nanodollars = $userPrice->amount;
		$generation->image_url = $snapshot->imageUrl;
		$generation->image_url_expires_at = $snapshot->imageUrlExpiresAt;
		$generation->completed_at = $completedAt;
		$generation->save();

		$chargeAmount = -$userPrice->amount;

		LedgerEntry::create([
			'user_id' => $generation->user_id,
			'generation_id' => $generation->id,
			'type' => LedgerEntry::TYPE_GENERATION_CHARGE,
			'amount_nanodollars' => $chargeAmount,
			'provider_cost_nanodollars' => $providerCost->amount,
			'occurred_at' => $completedAt,
		]);
	}

	/**
	 * Failed generations are never billed by Pixelforge, so they cost the user nothing either.
	 */
	private function recordFailure(Generation $generation, ProviderSnapshot $snapshot): void
	{
		$generation->provider_cost_nanodollars = 0;
		$generation->user_price_nanodollars = 0;
		$generation->error_code = $snapshot->errorCode;
		$generation->error_message = $snapshot->errorMessage;
		$generation->completed_at = $snapshot->completedAt;
	}
}
