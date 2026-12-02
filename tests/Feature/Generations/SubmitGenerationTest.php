<?php

use App\Generations\Generation;
use App\Generations\GenerationStateMachine;
use App\Generations\GenerationStatus;
use App\Generations\LedgerEntry;
use App\Generations\ProviderSnapshot;
use App\Generations\SubmitGeneration;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeTemporarilyUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/helpers.php';

const CREATE_URL = 'https://pixelforge.promptedit.dev/v1/generations';

/**
 * Runs the job once, the way a queue worker would, with releases recorded instead of queued.
 */
function runSubmission(int $generationId): SubmitGeneration
{
	$job = (new SubmitGeneration($generationId))->withFakeQueueInteractions();
	app()->call([$job, 'handle']);

	return $job;
}

function pixelforgeError(int $httpStatus, string $type, string $code, ?int $retryAfterSeconds = null): Closure
{
	$body = ['error' => ['type' => $type, 'code' => $code, 'message' => "Pixelforge said {$code}."]];
	$headers = ($retryAfterSeconds !== null) ? ['Retry-After' => (string) $retryAfterSeconds] : [];

	return fn () => Http::response($body, $httpStatus, $headers);
}

beforeEach(function () {
	config(['services.pixelforge.api_key' => 'pf_test_key']);
	app()->forgetInstance(\App\Pixelforge\PixelforgeClient::class);
});

it('sends the generation with our uuid as the idempotency key and in metadata', function () {
	$generation = submittingGeneration();
	$queuedObject = pixelforgeGeneration($generation, 'queued');
	Http::fake([CREATE_URL => Http::response($queuedObject, 202)]);

	runSubmission($generation->id);

	Http::assertSent(function (Request $request) use ($generation) {
		$body = $request->data();

		return $request->url() === CREATE_URL
			&& $request->hasHeader('Idempotency-Key', $generation->uuid)
			&& $request->hasHeader('Authorization', 'Bearer pf_test_key')
			&& $body['metadata'] === ['generation_uuid' => $generation->uuid]
			&& $body['reference_images'] === ['https://example.com/style.png'];
	});

	$generation->refresh();

	expect($generation->status)->toBe(GenerationStatus::Queued)
		->and($generation->provider_generation_id)->toBe(PROVIDER_ID)
		->and($generation->submission_attempts)->toBe(1);
});

it('leaves reference_images out when there are none, since unknown or empty values are rejected', function () {
	$generation = submittingGeneration([]);
	$queuedObject = pixelforgeGeneration($generation, 'queued');
	Http::fake([CREATE_URL => Http::response($queuedObject, 202)]);

	runSubmission($generation->id);

	Http::assertSent(fn (Request $request) => ! array_key_exists('reference_images', $request->data()));
});

it('waits for Retry-After when Pixelforge is overloaded, and tries again with the same key', function () {
	$generation = submittingGeneration();
	Http::fake([CREATE_URL => pixelforgeError(503, 'api_error', 'overloaded', 2)]);

	$job = runSubmission($generation->id);

	// Our first backoff is 2 s and Pixelforge asked for 2 s, so the job comes back in 2 s.
	$job->assertReleased(delay: 2);

	$generation->refresh();

	expect($generation->status)->toBe(GenerationStatus::Submitting)
		->and($generation->submission_attempts)->toBe(1);
});

it('waits for a free slot when the concurrency limit is reached', function () {
	$generation = submittingGeneration();
	Http::fake([CREATE_URL => pixelforgeError(429, 'rate_limit_error', 'concurrency_limit_exceeded', 5)]);

	$job = runSubmission($generation->id);

	$job->assertReleased(delay: 5);
});

it('backs off further on each retry', function () {
	$generation = submittingGeneration();
	$generation->update(['submission_attempts' => 3]);
	Http::fake([CREATE_URL => pixelforgeError(503, 'api_error', 'overloaded', 2)]);

	$job = runSubmission($generation->id);

	// This is the 4th attempt; the 4th backoff step is 20 s, longer than Pixelforge's 2 s.
	$job->assertReleased(delay: 20);
});

it('gives up after the last attempt and fails the generation for free', function () {
	$generation = submittingGeneration();
	$attemptsBeforeLast = SubmitGeneration::MAXIMUM_ATTEMPTS - 1;
	$generation->update(['submission_attempts' => $attemptsBeforeLast]);
	Http::fake([CREATE_URL => pixelforgeError(503, 'api_error', 'overloaded', 2)]);

	$job = runSubmission($generation->id);

	$job->assertNotReleased();
	$generation->refresh();

	expect($generation->status)->toBe(GenerationStatus::Failed)
		->and($generation->error_code)->toBe('overloaded')
		->and($generation->user_price_nanodollars)->toBe(0);
});

it('fails a blocked prompt immediately without retrying', function () {
	$generation = submittingGeneration();
	Http::fake([CREATE_URL => pixelforgeError(400, 'invalid_request_error', 'content_policy_violation')]);

	$job = runSubmission($generation->id);

	$job->assertNotReleased();
	$generation->refresh();

	expect($generation->status)->toBe(GenerationStatus::Failed)
		->and($generation->error_code)->toBe('content_policy_violation')
		->and($generation->user_price_nanodollars)->toBe(0);
});

it('treats the daily quota as final, since waiting seconds will not clear it', function () {
	$generation = submittingGeneration();
	Http::fake([CREATE_URL => pixelforgeError(429, 'rate_limit_error', 'daily_limit_exceeded')]);

	$job = runSubmission($generation->id);

	$job->assertNotReleased();

	expect($generation->refresh()->status)->toBe(GenerationStatus::Failed);
});

it('retries when the connection fails, since the idempotency key makes it safe', function () {
	$generation = submittingGeneration();
	Http::fake([CREATE_URL => Http::failedConnection()]);

	$job = runSubmission($generation->id);

	$job->assertReleased(delay: 5);
});

it('sends nothing when a webhook already reported the generation', function () {
	$generation = submittingGeneration();
	$generation->update(['status' => GenerationStatus::Processing, 'provider_generation_id' => PROVIDER_ID]);
	Http::fake();

	runSubmission($generation->id);

	Http::assertNothingSent();
});

it('keeps the newer status when the create response is older than a webhook', function () {
	// The processing webhook landed first; the create response still says "queued".
	$generation = submittingGeneration();
	$queuedObject = pixelforgeGeneration($generation, 'queued');
	Http::fake([CREATE_URL => function () use ($generation, $queuedObject) {
		$generation->update(['status' => GenerationStatus::Processing, 'provider_generation_id' => PROVIDER_ID]);

		return Http::response($queuedObject, 202);
	}]);

	runSubmission($generation->id);

	expect($generation->refresh()->status)->toBe(GenerationStatus::Processing);
});

/**
 * A generation one attempt short of the quick-retry limit.
 */
function generationOnItsLastAttempt(?CarbonImmutable $unconfirmedSince = null): Generation
{
	$generation = submittingGeneration();
	$generation->update([
		'submission_attempts' => SubmitGeneration::MAXIMUM_ATTEMPTS - 1,
		'unconfirmed_since' => $unconfirmedSince,
	]);

	return $generation;
}

it('never fails a generation whose last response was lost, and charges a later success once', function () {
	$generation = generationOnItsLastAttempt();
	Http::fake([CREATE_URL => Http::failedConnection()]);

	$job = runSubmission($generation->id);

	$job->assertNotReleased();
	$generation->refresh();

	expect($generation->status)->toBe(GenerationStatus::Submitting)
		->and($generation->unconfirmed_since)->not->toBeNull()
		->and($generation->user_price_nanodollars)->toBeNull();

	$succeededObject = pixelforgeGeneration($generation, 'succeeded');
	$snapshot = ProviderSnapshot::fromPixelforge($succeededObject);
	app(GenerationStateMachine::class)->apply($snapshot);
	app(GenerationStateMachine::class)->apply($snapshot);

	$generation->refresh();

	expect($generation->status)->toBe(GenerationStatus::Succeeded)
		->and($generation->unconfirmed_since)->toBeNull()
		->and($generation->user_price_nanodollars)->toBe(381_887_500)
		->and(LedgerEntry::count())->toBe(1);
});

it('keeps an unconfirmed generation open when a later error does not settle it', function (int $httpStatus, string $code) {
	$unconfirmedSince = CarbonImmutable::now()->subMinutes(10);
	$generation = generationOnItsLastAttempt($unconfirmedSince);
	Http::fake([CREATE_URL => pixelforgeError($httpStatus, 'api_error', $code, 2)]);

	$job = runSubmission($generation->id);

	$job->assertNotReleased();
	$generation->refresh();

	expect($generation->status)->toBe(GenerationStatus::Submitting)
		->and($generation->unconfirmed_since)->not->toBeNull();
})->with([
	'overloaded' => [503, 'overloaded'],
	'bad API key' => [401, 'invalid_api_key'],
	'daily quota' => [429, 'daily_limit_exceeded'],
	'server error' => [502, 'http_502'],
]);

it('fails an unconfirmed generation when the prompt or parameters are rejected', function (int $httpStatus, string $code) {
	$unconfirmedSince = CarbonImmutable::now()->subMinutes(10);
	$generation = generationOnItsLastAttempt($unconfirmedSince);
	Http::fake([CREATE_URL => pixelforgeError($httpStatus, 'invalid_request_error', $code)]);

	runSubmission($generation->id);

	expect($generation->refresh()->status)->toBe(GenerationStatus::Failed)
		->and($generation->unconfirmed_since)->toBeNull();
})->with([
	'blocked prompt' => [400, 'content_policy_violation'],
	'invalid parameter' => [422, 'validation_failed'],
]);

it('leaves no doubt behind when the request provably created nothing', function () {
	$generation = submittingGeneration();
	Http::fake([CREATE_URL => pixelforgeError(503, 'api_error', 'overloaded', 2)]);

	runSubmission($generation->id);

	expect($generation->refresh()->unconfirmed_since)->toBeNull();
});

it('does not spend an attempt while waiting for a concurrency slot', function () {
	$generation = generationOnItsLastAttempt();
	Http::fake([CREATE_URL => pixelforgeError(429, 'rate_limit_error', 'concurrency_limit_exceeded', 5)]);

	$job = runSubmission($generation->id);

	$job->assertReleased();
	$generation->refresh();

	expect($generation->submission_attempts)->toBe(SubmitGeneration::MAXIMUM_ATTEMPTS - 1)
		->and($generation->limit_waits)->toBe(1);
});

it('gives up on a limit that never clears, and fails the generation for free', function () {
	$generation = submittingGeneration();
	$generation->update(['limit_waits' => SubmitGeneration::MAXIMUM_LIMIT_WAITS - 1]);
	Http::fake([CREATE_URL => pixelforgeError(429, 'rate_limit_error', 'concurrency_limit_exceeded', 5)]);

	$job = runSubmission($generation->id);

	$job->assertNotReleased();

	expect($generation->refresh()->status)->toBe(GenerationStatus::Failed)
		->and($generation->user_price_nanodollars)->toBe(0);
});

it('retries a response it cannot use after a delay, then stops without failing', function (mixed $responseBody) {
	$generation = submittingGeneration();
	Http::fake([CREATE_URL => Http::response($responseBody, 202)]);

	$firstJob = runSubmission($generation->id);
	$firstJob->assertReleased(delay: ($responseBody === 'not json') ? 5 : 2);

	$generation->update(['submission_attempts' => SubmitGeneration::MAXIMUM_ATTEMPTS - 1]);
	$lastJob = runSubmission($generation->id);
	$lastJob->assertNotReleased();

	expect($generation->refresh()->status)->toBe(GenerationStatus::Submitting)
		->and($generation->unconfirmed_since)->not->toBeNull();
})->with([
	'not json' => ['not json'],
	'unknown status' => [['id' => PROVIDER_ID, 'status' => 'paused']],
]);

it('does not show the transport error, with its internal URL, to the user', function () {
	Http::fake([CREATE_URL => Http::failedConnection('cURL error 28 for https://internal.example.test')]);

	expect(fn () => app(PixelforgeClient::class)->createGeneration('key', []))
		->toThrow(PixelforgeTemporarilyUnavailable::class, 'Could not reach Pixelforge.');
});

it('allows only one submission job per generation', function () {
	Queue::fake();
	$generation = submittingGeneration();

	SubmitGeneration::dispatch($generation->id);
	SubmitGeneration::dispatch($generation->id);

	Queue::assertPushed(SubmitGeneration::class, 1);
});

it('records the doubt before the request leaves, so a killed worker keeps it', function () {
	$generation = submittingGeneration();
	$queuedObject = pixelforgeGeneration($generation, 'queued');
	$storedDuringRequest = null;
	Http::fake([CREATE_URL => function () use ($generation, $queuedObject, &$storedDuringRequest) {
		$storedDuringRequest = Generation::find($generation->id)->unconfirmed_since;

		return Http::response($queuedObject, 202);
	}]);

	runSubmission($generation->id);

	expect($storedDuringRequest)->not->toBeNull()
		->and($generation->refresh()->unconfirmed_since)->toBeNull();
});

it('keeps an unconfirmed generation open when its limit waits run out', function () {
	$generation = submittingGeneration();
	$generation->update(['limit_waits' => SubmitGeneration::MAXIMUM_LIMIT_WAITS - 1, 'unconfirmed_since' => now()]);
	Http::fake([CREATE_URL => pixelforgeError(429, 'rate_limit_error', 'concurrency_limit_exceeded', 5)]);

	$job = runSubmission($generation->id);

	$job->assertNotReleased();

	expect($generation->refresh()->status)->toBe(GenerationStatus::Submitting);
});

it('does not fail a new generation when the answer leaves it possibly created', function (int $httpStatus, string $code) {
	$generation = generationOnItsLastAttempt();
	Http::fake([CREATE_URL => pixelforgeError($httpStatus, 'api_error', $code)]);

	$job = runSubmission($generation->id);

	$job->assertNotReleased();

	expect($generation->refresh()->status)->toBe(GenerationStatus::Submitting)
		->and($generation->unconfirmed_since)->not->toBeNull();
})->with([
	'server error' => [500, 'http_500'],
	'key conflict' => [409, 'idempotency_key_reused'],
	'request timeout' => [408, 'http_408'],
]);

it('does not send once the sending window has passed, unless an operator resends', function () {
	$generation = submittingGeneration();
	$this->travel(Generation::SEND_FOR_SECONDS + 1)->seconds();
	$queuedObject = pixelforgeGeneration($generation, 'queued');
	Http::fake([CREATE_URL => Http::response($queuedObject, 202)]);

	runSubmission($generation->id);
	Http::assertNothingSent();

	$operatorJob = (new SubmitGeneration($generation->id, true))->withFakeQueueInteractions();
	app()->call([$operatorJob, 'handle']);

	Http::assertSentCount(1);
	expect($generation->refresh()->status)->toBe(GenerationStatus::Queued);
});

it('resends by command only after the operator confirms the charge warning', function () {
	Queue::fake();
	$generation = submittingGeneration();

	$this->artisan('generations:resend', ['id' => $generation->id])
		->expectsConfirmation('Resend it?', 'no')
		->assertFailed();
	Queue::assertNothingPushed();

	$this->artisan('generations:resend', ['id' => $generation->id])
		->expectsConfirmation('Resend it?', 'yes')
		->assertSuccessful();
	Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->isOperatorResend);
});

it('refuses to resend a generation Pixelforge already accepted', function () {
	Queue::fake();
	$generation = submittingGeneration();
	$generation->update(['status' => GenerationStatus::Queued]);

	$this->artisan('generations:resend', ['id' => $generation->id])->assertFailed();

	Queue::assertNothingPushed();
});

it('does not release or fail a new generation on a key conflict with attempts left', function () {
	$generation = submittingGeneration();
	Http::fake([CREATE_URL => pixelforgeError(409, 'idempotency_error', 'idempotency_key_reused')]);

	$job = runSubmission($generation->id);

	$job->assertNotReleased();
	expect($generation->refresh()->status)->toBe(GenerationStatus::Submitting);
});

it('gives an operator resend fresh retries and keeps the recorded doubt', function () {
	Queue::fake();
	$generation = submittingGeneration();
	$generation->update([
		'submission_attempts' => SubmitGeneration::MAXIMUM_ATTEMPTS + 4,
		'limit_waits' => SubmitGeneration::MAXIMUM_LIMIT_WAITS,
		'unconfirmed_since' => now(),
		'review_logged_at' => now(),
	]);

	$this->artisan('generations:resend', ['id' => (string) $generation->id])
		->expectsOutputToContain("User ID: {$generation->user_id}")
		->expectsOutputToContain('A lighthouse on a cliff')
		->expectsOutputToContain('Outcome: unconfirmed')
		->expectsConfirmation('Resend it?', 'yes')
		->assertSuccessful();

	$generation->refresh();

	expect($generation->submission_attempts)->toBe(0)
		->and($generation->limit_waits)->toBe(0)
		->and($generation->review_logged_at)->toBeNull()
		->and($generation->unconfirmed_since)->not->toBeNull();
});

it('refuses an id that is not a whole number', function () {
	Queue::fake();
	$generation = submittingGeneration();

	$this->artisan('generations:resend', ['id' => $generation->id.'abc'])->assertFailed();

	Queue::assertNothingPushed();
});

it('keeps the operator flag when the job is serialised for the queue', function () {
	$job = unserialize(serialize(new SubmitGeneration(7, true)));

	expect($job->isOperatorResend)->toBeTrue();
});

it('refuses to delete a generation that has a charge', function () {
	$generation = submittingGeneration();
	$succeededObject = pixelforgeGeneration($generation, 'succeeded');
	app(GenerationStateMachine::class)->apply(ProviderSnapshot::fromPixelforge($succeededObject));

	expect(fn () => $generation->refresh()->delete())->toThrow(\Illuminate\Database\QueryException::class);
});
