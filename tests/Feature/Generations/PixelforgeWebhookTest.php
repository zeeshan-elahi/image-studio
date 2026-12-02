<?php

use App\Generations\GenerationStatus;
use App\Generations\LedgerEntry;
use App\Generations\WebhookEvent;
use Carbon\CarbonImmutable;

require_once __DIR__.'/helpers.php';

const WEBHOOK_SECRET = 'whsec_test_secret';

beforeEach(function () {
	config(['services.pixelforge.webhook_secret' => WEBHOOK_SECRET]);
});

/**
 * A Pixelforge event body, encoded exactly as it will be sent and signed.
 *
 * @param  array<string, mixed>|null  $generationObject
 */
function eventBody(string $eventId, string $eventType, ?array $generationObject): string
{
	$event = [
		'id' => $eventId,
		'object' => 'event',
		'type' => $eventType,
		'created_at' => '2026-11-04T14:03:29Z',
		'data' => ['object' => $generationObject],
	];

	return json_encode($event);
}

function signatureFor(string $body, int $timestamp, string $secret = WEBHOOK_SECRET): string
{
	$signedContent = $timestamp.'.'.$body;
	$signature = hash_hmac('sha256', $signedContent, $secret);

	return 't='.$timestamp.',v1='.$signature;
}

/**
 * Posts a raw body the way Pixelforge does, so the signature covers the exact bytes received.
 */
function deliver(string $body, ?string $signatureHeader = null): \Illuminate\Testing\TestResponse
{
	$currentTimestamp = CarbonImmutable::now()->getTimestamp();
	$header = $signatureHeader ?? signatureFor($body, $currentTimestamp);
	$serverHeaders = [
		'CONTENT_TYPE' => 'application/json',
		'HTTP_PIXELFORGE_SIGNATURE' => $header,
		'HTTP_PIXELFORGE_DELIVERY_ATTEMPT' => '1',
	];

	return test()->call('POST', '/webhooks/pixelforge', [], [], [], $serverHeaders, $body);
}

it('applies a signed succeeded event and charges the generation', function () {
	$generation = submittingGeneration();
	$generationObject = pixelforgeGeneration($generation, 'succeeded');
	$body = eventBody('evt_1', 'generation.succeeded', $generationObject);

	deliver($body)->assertNoContent();

	$generation->refresh();

	expect($generation->status)->toBe(GenerationStatus::Succeeded)
		->and($generation->user_price_nanodollars)->toBe(381_887_500)
		->and(LedgerEntry::count())->toBe(1)
		->and(WebhookEvent::first()->event_id)->toBe('evt_1');
});

it('rejects a request whose signature does not match', function () {
	$generation = submittingGeneration();
	$generationObject = pixelforgeGeneration($generation, 'succeeded');
	$body = eventBody('evt_1', 'generation.succeeded', $generationObject);
	$currentTimestamp = CarbonImmutable::now()->getTimestamp();
	$forgedHeader = signatureFor($body, $currentTimestamp, 'whsec_wrong_secret');

	deliver($body, $forgedHeader)->assertStatus(400);

	expect($generation->refresh()->status)->toBe(GenerationStatus::Submitting)
		->and(WebhookEvent::count())->toBe(0);
});

it('rejects a body changed after signing', function () {
	$generation = submittingGeneration();
	$generationObject = pixelforgeGeneration($generation, 'succeeded');
	$body = eventBody('evt_1', 'generation.succeeded', $generationObject);
	$currentTimestamp = CarbonImmutable::now()->getTimestamp();
	$headerForOriginal = signatureFor($body, $currentTimestamp);
	$tamperedBody = str_replace('"reasoning_tokens":3184', '"reasoning_tokens":1', $body);

	deliver($tamperedBody, $headerForOriginal)->assertStatus(400);

	expect(LedgerEntry::count())->toBe(0);
});

it('rejects a replay of an old signed request', function () {
	$generation = submittingGeneration();
	$generationObject = pixelforgeGeneration($generation, 'succeeded');
	$body = eventBody('evt_1', 'generation.succeeded', $generationObject);
	$sixMinutesAgo = CarbonImmutable::now()->subMinutes(6)->getTimestamp();
	$oldHeader = signatureFor($body, $sixMinutesAgo);

	deliver($body, $oldHeader)->assertStatus(400);
});

it('rejects a request with no signature header', function () {
	$body = eventBody('evt_1', 'ping', null);

	deliver($body, '')->assertStatus(400);
});

it('acts on a repeated delivery of the same event only once', function () {
	$generation = submittingGeneration();
	$generationObject = pixelforgeGeneration($generation, 'succeeded');
	$body = eventBody('evt_1', 'generation.succeeded', $generationObject);

	deliver($body)->assertNoContent();
	deliver($body)->assertNoContent();

	expect(WebhookEvent::count())->toBe(1)
		->and(LedgerEntry::count())->toBe(1);
});

it('keeps succeeded when a retried processing event arrives afterwards', function () {
	$generation = submittingGeneration();
	$succeededObject = pixelforgeGeneration($generation, 'succeeded');
	$processingObject = pixelforgeGeneration($generation, 'processing');
	$succeededBody = eventBody('evt_2', 'generation.succeeded', $succeededObject);
	$processingBody = eventBody('evt_1', 'generation.processing', $processingObject);

	deliver($succeededBody)->assertNoContent();
	deliver($processingBody)->assertNoContent();

	expect($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
		->and(LedgerEntry::count())->toBe(1);
});

it('answers a test ping without touching any generation', function () {
	$body = eventBody('evt_ping', 'ping', null);

	deliver($body)->assertNoContent();

	expect(WebhookEvent::first()->event_type)->toBe('ping');
});

it('accepts an event for a generation that is not ours, so Pixelforge stops retrying it', function () {
	$generationObject = [
		'id' => 'gen_someone_else',
		'status' => 'processing',
		'metadata' => [],
	];
	$body = eventBody('evt_other', 'generation.processing', $generationObject);

	deliver($body)->assertNoContent();
});

it('answers 500 and forgets the event when it cannot be applied, so the retry is processed', function () {
	$generation = submittingGeneration();
	$generationObject = pixelforgeGeneration($generation, 'succeeded');
	$generationObject['usage'] = null;
	$body = eventBody('evt_1', 'generation.succeeded', $generationObject);

	$this->withoutExceptionHandling();

	expect(fn () => deliver($body))->toThrow(RuntimeException::class);

	expect(WebhookEvent::count())->toBe(0)
		->and($generation->refresh()->status)->toBe(GenerationStatus::Submitting);
});

it('refuses webhooks when no signing secret is configured', function () {
	config(['services.pixelforge.webhook_secret' => null]);
	$body = eventBody('evt_1', 'ping', null);

	deliver($body)->assertStatus(500);
});
