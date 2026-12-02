<?php

namespace App\Http\Controllers;

use App\Generations\GenerationStateMachine;
use App\Generations\ProviderSnapshot;
use App\Generations\WebhookEvent;
use App\Pixelforge\WebhookSignature;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Receives Pixelforge's webhook events.
 *
 * Delivery is at least once and in any order, so every request is verified against the raw body,
 * every event id is stored once (a repeated delivery is recognised by it), and generations only ever
 * move forward through the state machine. The route is registered outside the web middleware group,
 * so there is no session or CSRF check.
 */
class PixelforgeWebhookController
{
	private const GENERATION_EVENT_PREFIX = 'generation.';

	public function __invoke(Request $request, GenerationStateMachine $stateMachine): Response
	{
		$signingSecret = (string) config('services.pixelforge.webhook_secret');

		if ($signingSecret === '') {
			Log::error('Pixelforge webhook received but PIXELFORGE_WEBHOOK_SECRET is not set.');

			abort(500, 'Webhook signing secret is not configured.');
		}

		// Verify against the raw body, before any JSON decoding changes it.
		$rawBody = $request->getContent();
		$signatureHeader = $request->header('Pixelforge-Signature');
		$currentUnixTime = CarbonImmutable::now()->getTimestamp();
		$signature = new WebhookSignature($signingSecret);
		$isSigned = $signature->isValid($rawBody, $signatureHeader, $currentUnixTime);

		if (! $isSigned) {
			abort(400, 'Invalid Pixelforge signature.');
		}

		$event = json_decode($rawBody, true);
		$eventId = $event['id'] ?? null;
		$eventType = $event['type'] ?? null;
		$isWellFormed = (is_string($eventId) && is_string($eventType)) ? true : false;

		if (! $isWellFormed) {
			abort(400, 'Webhook body is not a Pixelforge event.');
		}

		$deliveryAttemptHeader = $request->header('Pixelforge-Delivery-Attempt');
		$deliveryAttempt = (ctype_digit((string) $deliveryAttemptHeader)) ? (int) $deliveryAttemptHeader : null;

		// The event is stored and applied inside this request, in one transaction.
		// Applying is a few indexed queries, well inside Pixelforge's 10-second limit, and it keeps
		// a single deduplication point: if applying fails, the event isn't stored, we answer 500, and
		// Pixelforge's own retry (10s, 30s, 2m, 10m, 15m) gets a clean second chance.
		$this->recordAndApply($event, $eventId, $eventType, $deliveryAttempt, $stateMachine);

		return response()->noContent();
	}

	/**
	 * Stores the event and applies it in one transaction. A repeated delivery stops at the insert.
	 *
	 * @param  array<string, mixed>  $event
	 */
	private function recordAndApply(array $event, string $eventId, string $eventType, ?int $deliveryAttempt, GenerationStateMachine $stateMachine): void
	{
		DB::transaction(function () use ($event, $eventId, $eventType, $deliveryAttempt, $stateMachine) {
			$generationObject = $event['data']['object'] ?? null;
			$isGenerationEvent = (str_starts_with($eventType, self::GENERATION_EVENT_PREFIX) && is_array($generationObject)) ? true : false;
			$processedAt = CarbonImmutable::now();

			// insertOrIgnore returns 0 when this event id is already stored: a repeated delivery.
			$insertedRows = $this->insertEvent($event, $eventId, $eventType, $deliveryAttempt, $processedAt);
			$isRepeatDelivery = ($insertedRows === 0) ? true : false;

			if ($isRepeatDelivery || ! $isGenerationEvent) {
				return;
			}

			$snapshot = ProviderSnapshot::fromPixelforge($generationObject);
			$generation = $stateMachine->apply($snapshot);

			if ($generation === null) {
				Log::warning('Pixelforge webhook for a generation we do not know.', ['event_id' => $eventId]);
			}
		});
	}

	/**
	 * Inserts the event unless its id is already stored. Returns the number of rows inserted (0 or 1).
	 *
	 * @param  array<string, mixed>  $event
	 */
	private function insertEvent(array $event, string $eventId, string $eventType, ?int $deliveryAttempt, CarbonImmutable $processedAt): int
	{
		$generationObject = $event['data']['object'] ?? null;
		$providerGenerationId = (is_array($generationObject)) ? ($generationObject['id'] ?? null) : null;
		$payloadJson = json_encode($event);
		$now = CarbonImmutable::now();

		return WebhookEvent::query()->insertOrIgnore([
			'event_id' => $eventId,
			'event_type' => $eventType,
			'provider_generation_id' => $providerGenerationId,
			'delivery_attempt' => $deliveryAttempt,
			'payload' => $payloadJson,
			'processed_at' => $processedAt,
			'created_at' => $now,
			'updated_at' => $now,
		]);
	}
}
