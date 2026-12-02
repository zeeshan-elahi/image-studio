<?php

use App\Generations\Generation;
use App\Generations\GenerationStateMachine;
use App\Generations\GenerationStatus;
use App\Generations\LedgerEntry;
use App\Generations\ProviderSnapshot;
use App\Generations\StaleGenerationSync;
use App\Generations\SubmitGeneration;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/helpers.php';

const GENERATION_URL = 'https://pixelforge.promptedit.dev/v1/generations/'.PROVIDER_ID;

beforeEach(function () {
	config(['services.pixelforge.api_key' => 'pf_test_key']);
	app()->forgetInstance(\App\Pixelforge\PixelforgeClient::class);
});

/**
 * A generation Pixelforge accepted, last heard from the given number of seconds ago.
 */
function acceptedGeneration(string $status, int $secondsSinceLastHeard): \App\Generations\Generation
{
	$generation = submittingGeneration();
	$lastHeardAt = CarbonImmutable::now()->subSeconds($secondsSinceLastHeard);
	$generation->update([
		'status' => $status,
		'provider_generation_id' => PROVIDER_ID,
		'last_synced_at' => $lastHeardAt,
	]);

	return $generation;
}

function runSync(): array
{
	return app(StaleGenerationSync::class)->run();
}

it('polls a generation we have not heard about and applies the result', function () {
	$generation = acceptedGeneration('processing', 120);
	$succeededObject = pixelforgeGeneration($generation, 'succeeded');
	Http::fake([GENERATION_URL => Http::response($succeededObject)]);

	$result = runSync();

	expect($result['polled'])->toBe(1)
		->and($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
		->and($generation->user_price_nanodollars)->toBe(381_887_500);
});

it('leaves alone a generation heard from in the last minute', function () {
	acceptedGeneration('processing', 10);
	Http::fake();

	runSync();

	Http::assertNothingSent();
});

it('never polls a finished generation', function () {
	acceptedGeneration('succeeded', 3600);
	Http::fake();

	runSync();

	Http::assertNothingSent();
});

it('does not poll the same quiet generation again on the next run', function () {
	// The poll stamps last_synced_at even when nothing changed, so the next run skips it.
	$generation = acceptedGeneration('processing', 120);
	$processingObject = pixelforgeGeneration($generation, 'processing');
	Http::fake([GENERATION_URL => Http::response($processingObject)]);

	runSync();
	runSync();

	Http::assertSentCount(1);
});

it('stops polling for this run when Pixelforge rate limits us', function () {
	acceptedGeneration('processing', 120);
	$errorBody = ['error' => ['type' => 'rate_limit_error', 'code' => 'rate_limit_exceeded', 'message' => 'Too many requests.']];
	Http::fake([GENERATION_URL => Http::response($errorBody, 429, ['Retry-After' => '30'])]);

	$result = runSync();

	expect($result['polled'])->toBe(0);
});

it('polls at most the per-run limit', function () {
	$count = StaleGenerationSync::MAXIMUM_POLLS_PER_RUN + 5;

	for ($index = 0; $index < $count; $index++) {
		$generation = submittingGeneration();
		$providerGenerationId = 'gen_'.$index;
		$lastHeardAt = CarbonImmutable::now()->subMinutes(5);
		$generation->update(['status' => 'processing', 'provider_generation_id' => $providerGenerationId, 'last_synced_at' => $lastHeardAt]);
	}

	Http::fake(fn () => Http::response(['id' => 'gen_x', 'status' => 'processing', 'metadata' => []]));

	runSync();

	Http::assertSentCount(StaleGenerationSync::MAXIMUM_POLLS_PER_RUN);
});

it('re-queues a submission whose job seems to have died', function () {
	Queue::fake();
	$generation = submittingGeneration();
	$this->travel(StaleGenerationSync::RESUBMIT_AFTER_SECONDS + 60)->seconds();

	$result = runSync();

	expect($result['resubmitted'])->toBe(1);
	Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $generation->id);
});

it('does not double up a submission that is only waiting to retry', function () {
	Queue::fake();
	submittingGeneration();
	$this->travel(30)->seconds();

	runSync();

	Queue::assertNothingPushed();
});

it('does not re-queue the same abandoned submission on the next run', function () {
	Queue::fake();
	submittingGeneration();
	$this->travel(StaleGenerationSync::RESUBMIT_AFTER_SECONDS + 60)->seconds();

	runSync();
	runSync();

	Queue::assertPushed(SubmitGeneration::class, 1);
});

/**
 * An accepted generation with its own Pixelforge id.
 */
function quietGeneration(string $providerGenerationId, int $secondsSinceLastHeard): \App\Generations\Generation
{
	$generation = submittingGeneration();
	$generation->update([
		'status' => 'processing',
		'provider_generation_id' => $providerGenerationId,
		'last_synced_at' => CarbonImmutable::now()->subSeconds($secondsSinceLastHeard),
	]);

	return $generation;
}

it('carries on past a record it cannot apply, and still re-queues lost submissions', function () {
	Queue::fake();
	$lost = submittingGeneration();
	$this->travel(StaleGenerationSync::RESUBMIT_AFTER_SECONDS + 60)->seconds();
	$broken = quietGeneration('gen_broken', 600);
	$healthy = quietGeneration('gen_healthy', 120);
	Http::fake([
		'*/generations/gen_broken' => Http::response(['id' => 'gen_broken', 'status' => 'succeeded', 'metadata' => []]),
		'*/generations/gen_healthy' => Http::response(['id' => 'gen_healthy', 'status' => 'failed', 'metadata' => []]),
	]);
	// Without usage, the success above can't be charged and is rolled back.
	$result = runSync();

	expect($result)->toBe(['polled' => 1, 'resubmitted' => 1])
		->and($healthy->refresh()->status)->toBe(GenerationStatus::Failed)
		->and($broken->refresh()->status)->toBe(GenerationStatus::Processing)
		->and($broken->last_synced_at->gt(CarbonImmutable::now()->subSeconds(60)))->toBeTrue();
	Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $lost->id);
});

it('does not let rejected records starve the ones behind them', function () {
	for ($index = 0; $index < StaleGenerationSync::MAXIMUM_POLLS_PER_RUN; $index++) {
		quietGeneration('gen_gone_'.$index, 600);
	}

	$waiting = quietGeneration('gen_waiting', 120);
	Http::fake([
		'*/generations/gen_waiting' => Http::response(['id' => 'gen_waiting', 'status' => 'failed', 'metadata' => []]),
		'*' => Http::response(['error' => ['code' => 'not_found', 'message' => 'No such resource.']], 404),
	]);

	runSync();
	runSync();

	expect($waiting->refresh()->status)->toBe(GenerationStatus::Failed);
});

it('stops on a temporary error, moving the record back unless we are rate limited', function (int $httpStatus, int $expectedRequests) {
	quietGeneration('gen_first', 600);
	quietGeneration('gen_second', 120);
	Http::fake(['*' => Http::response(['error' => ['code' => 'busy', 'message' => 'Busy.']], $httpStatus)]);

	runSync();
	Http::assertSentCount(1);

	runSync();
	$secondUrlWasTried = Http::recorded(fn ($request) => str_ends_with($request->url(), 'gen_second'))->count();

	expect($secondUrlWasTried)->toBe($expectedRequests);
})->with([
	'server error' => [500, 1],
	'rate limit' => [429, 0],
]);

it('stops resending after the sending window, logs it once, and still charges a late success', function () {
	Queue::fake();
	Log::spy();
	$generation = submittingGeneration();
	$this->travel(Generation::SEND_FOR_SECONDS + 1)->seconds();

	$first = runSync();
	runSync();

	expect($first['resubmitted'])->toBe(0)
		->and($generation->refresh()->status)->toBe(GenerationStatus::Submitting)
		->and($generation->needsReview())->toBeTrue();
	Queue::assertNothingPushed();
	Log::shouldHaveReceived('warning')->once();

	$succeededObject = pixelforgeGeneration($generation, 'succeeded');
	app(GenerationStateMachine::class)->apply(ProviderSnapshot::fromPixelforge($succeededObject));

	expect($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
		->and(LedgerEntry::count())->toBe(1);
});

it('stops polling an accepted generation after the polling window', function () {
	$generation = acceptedGeneration('processing', 120);
	$this->travel(Generation::POLL_FOR_SECONDS + 1)->seconds();
	Http::fake();

	runSync();

	Http::assertNothingSent();
	expect($generation->refresh()->needsReview())->toBeTrue();
});

it('re-queues at most the per-run limit', function () {
	Queue::fake();

	for ($index = 0; $index < StaleGenerationSync::MAXIMUM_RESUBMITS_PER_RUN + 3; $index++) {
		submittingGeneration();
	}

	$this->travel(StaleGenerationSync::RESUBMIT_AFTER_SECONDS + 60)->seconds();

	expect(runSync()['resubmitted'])->toBe(StaleGenerationSync::MAXIMUM_RESUBMITS_PER_RUN)
		->and(runSync()['resubmitted'])->toBe(3);
});

it('keeps polling a generation accepted long after it was asked for, and charges it', function () {
	$generation = submittingGeneration();
	$this->travel(Generation::POLL_FOR_SECONDS + 3600)->seconds();

	// An operator resend: Pixelforge only now says it has the generation, still queued.
	$queuedObject = pixelforgeGeneration($generation, 'queued');
	app(GenerationStateMachine::class)->apply(ProviderSnapshot::fromPixelforge($queuedObject));

	expect($generation->refresh()->needsReview())->toBeFalse();

	// The success webhook is lost, so only the poller can find out.
	$this->travel(StaleGenerationSync::POLL_AFTER_SECONDS + 1)->seconds();
	$succeededObject = pixelforgeGeneration($generation, 'succeeded');
	Http::fake([GENERATION_URL => Http::response($succeededObject)]);

	runSync();

	expect($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
		->and(LedgerEntry::count())->toBe(1);
});
