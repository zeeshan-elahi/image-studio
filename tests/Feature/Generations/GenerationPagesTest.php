<?php

use App\Generations\Generation;
use App\Generations\GenerationStatus;
use App\Generations\SubmitGeneration;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

require_once __DIR__.'/helpers.php';

const PRICING_URL = 'https://pixelforge.promptedit.dev/v1/pricing';

function fakePricing(): void
{
	$fixturePath = __DIR__.'/../../Fixtures/pixelforge/pricing.json';
	$fixtureContents = file_get_contents($fixturePath);
	$pricing = json_decode($fixtureContents, true, flags: JSON_THROW_ON_ERROR);

	Http::fake([PRICING_URL => Http::response($pricing)]);
}

/**
 * @return array<string, mixed>
 */
function validGenerationInput(array $overrides = []): array
{
	$defaults = [
		'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
		'size' => '1536x1024',
		'quality' => 'high',
		'reference_images' => ['https://example.com/style.png', ''],
	];

	return array_merge($defaults, $overrides);
}

it('sends guests to log in', function () {
	$this->get('/generate')->assertRedirect('/login');
});

it('shows the generate page with the options Pixelforge accepts', function () {
	$user = User::factory()->create();

	$this->actingAs($user)->get('/generate')->assertInertia(fn (AssertableInertia $page) => $page
		->component('Generations/Create')
		->where('sizes', ['1024x1024', '1536x1024', '1024x1536'])
		->where('qualities', ['low', 'medium', 'high'])
		->where('maximumReferenceImages', 4));
});

it('estimates the docs worked example, rounded for display and exact on the side', function () {
	fakePricing();
	$user = User::factory()->create();
	$query = ['prompt_characters' => 400, 'size' => '1536x1024', 'quality' => 'high', 'reference_images' => 2];

	$response = $this->actingAs($user)->getJson(route('generations.estimate', $query));

	// Provider maximum $0.373875000 + 25% = $0.467343750; expected $0.330050000 + 25% = $0.412562500.
	$response->assertOk()
		->assertJsonPath('maximum.exact', '$0.467343750')
		->assertJsonPath('maximum.display', '$0.467344')
		->assertJsonPath('expected.exact', '$0.412562500')
		->assertJsonPath('expected.display', '$0.412563')
		->assertJsonPath('tokens.input_text.maximum', 115)
		->assertJsonPath('tokens.reasoning.maximum', 8000);
});

it('says so when prices cannot be fetched', function () {
	Http::fake([PRICING_URL => Http::response(['error' => ['code' => 'overloaded', 'message' => 'Busy']], 503)]);
	$user = User::factory()->create();
	$query = ['prompt_characters' => 10, 'size' => '1024x1024', 'quality' => 'low', 'reference_images' => 0];

	$this->actingAs($user)->getJson(route('generations.estimate', $query))->assertStatus(503);
});

it('stores a generation with its estimate and queues the submission', function () {
	fakePricing();
	Queue::fake();
	$user = User::factory()->create();
	$input = validGenerationInput();

	$this->actingAs($user)->post('/generations', $input)->assertRedirect(route('generations.index'));

	$generation = Generation::sole();

	// The blank reference row was dropped, so the estimate counts one image: 765 tokens, not 1,530.
	expect($generation->status)->toBe(GenerationStatus::Submitting)
		->and($generation->user_id)->toBe($user->id)
		->and($generation->reference_images)->toBe(['https://example.com/style.png'])
		->and($generation->estimate_rates['output_tokens'])->toBe('40.000000000')
		->and($generation->maximum_user_price_nanodollars)->toBeGreaterThan($generation->estimated_user_price_nanodollars);

	Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $generation->id);
});

it('rejects input Pixelforge would refuse, before anything is stored', function (array $overrides, string $errorField) {
	fakePricing();
	Queue::fake();
	$user = User::factory()->create();
	$input = validGenerationInput($overrides);

	$this->actingAs($user)->post('/generations', $input)->assertSessionHasErrors($errorField);

	expect(Generation::count())->toBe(0);
	Queue::assertNothingPushed();
})->with([
	'empty prompt' => [['prompt' => ''], 'prompt'],
	'prompt too long' => [['prompt' => str_repeat('a', 4001)], 'prompt'],
	'unknown size' => [['size' => '512x512'], 'size'],
	'unknown quality' => [['quality' => 'ultra'], 'quality'],
	'not a URL' => [['reference_images' => ['not a url']], 'reference_images.0'],
	'too many images' => [['reference_images' => array_fill(0, 5, 'https://example.com/a.png')], 'reference_images'],
]);

it('keeps the form and stores nothing when prices are unavailable', function () {
	Http::fake([PRICING_URL => Http::response(['error' => ['code' => 'overloaded', 'message' => 'Busy']], 503)]);
	Queue::fake();
	$user = User::factory()->create();
	$input = validGenerationInput();

	$this->actingAs($user)->post('/generations', $input)->assertSessionHasErrors('prompt');

	expect(Generation::count())->toBe(0);
});

it('shows each user only their own generations, with exact and display prices', function () {
	$generation = submittingGeneration();
	$generation->update([
		'status' => GenerationStatus::Succeeded,
		'provider_cost_nanodollars' => 305_510_000,
		'user_price_nanodollars' => 381_887_500,
	]);
	submittingGeneration();
	$owner = $generation->user;

	$this->actingAs($owner)->get('/generations')->assertInertia(fn (AssertableInertia $page) => $page
		->component('Generations/Index')
		->has('generations', 1)
		->where('generations.0.status', 'succeeded')
		->where('generations.0.is_final', true)
		->where('generations.0.actual_price.exact', '$0.381887500')
		->where('generations.0.actual_price.display', '$0.381888')
		->where('generations.0.estimated_price.exact', '$0.412562500'));
});

it('shows a failed generation as free with its reason', function () {
	$generation = submittingGeneration();
	$generation->update([
		'status' => GenerationStatus::Failed,
		'user_price_nanodollars' => 0,
		'error_code' => 'content_policy_violation',
		'error_message' => 'The prompt was rejected.',
	]);

	$this->actingAs($generation->user)->get('/generations')->assertInertia(fn (AssertableInertia $page) => $page
		->where('generations.0.status', 'failed')
		->where('generations.0.actual_price.display', '$0.000000')
		->where('generations.0.error_message', 'The prompt was rejected.'));
});

it('hides an image whose link has expired', function () {
	$generation = submittingGeneration();
	$yesterday = now()->subDay();
	$generation->update([
		'status' => GenerationStatus::Succeeded,
		'user_price_nanodollars' => 1,
		'image_url' => 'https://pixelforge.promptedit.dev/images/x.png',
		'image_url_expires_at' => $yesterday,
	]);

	$this->actingAs($generation->user)->get('/generations')->assertInertia(fn (AssertableInertia $page) => $page
		->where('generations.0.image_url', null)
		->where('generations.0.image_expired', true));
});

it('shows awaiting confirmation only once the doubt outlasts a normal request', function (int $secondsUnconfirmed, bool $isShown) {
	$generation = submittingGeneration();
	$generation->update(['unconfirmed_since' => now()->subSeconds($secondsUnconfirmed)]);

	$presented = \App\Generations\GenerationPresenter::forHistory($generation->refresh());

	expect($presented['is_awaiting_confirmation'])->toBe($isShown);
})->with([
	'request still in flight' => [5, false],
	'no answer for a minute' => [60, true],
]);

it('shows needs review instead of awaiting confirmation after the sending window', function () {
	$generation = submittingGeneration();
	$generation->update(['unconfirmed_since' => now()]);
	$this->travel(\App\Generations\Generation::SEND_FOR_SECONDS + 1)->seconds();

	$presented = \App\Generations\GenerationPresenter::forHistory($generation->refresh());

	expect($presented['needs_review'])->toBeTrue()
		->and($presented['is_awaiting_confirmation'])->toBeFalse()
		->and($presented['is_final'])->toBeFalse();
});

it('refuses to delete a user who has generations, so charge records survive', function () {
	$generation = submittingGeneration();

	expect(fn () => $generation->user->delete())->toThrow(\Illuminate\Database\QueryException::class);
});

it('shows a retry only once a submission has been turned away', function (array $state, bool $isShown) {
	$generation = submittingGeneration();
	$generation->update($state);

	$presented = \App\Generations\GenerationPresenter::forHistory($generation->refresh());

	expect($presented['is_retrying'])->toBe($isShown);
})->with([
	'not sent yet' => [[], false],
	'first request in flight' => fn () => [['submission_attempts' => 1, 'unconfirmed_since' => now()], false],
	'turned away once' => [['submission_attempts' => 1, 'unconfirmed_since' => null], true],
	'waiting for a slot' => [['limit_waits' => 1], true],
	'trying again after a lost response' => fn () => [['submission_attempts' => 2, 'unconfirmed_since' => now()], true],
	'accepted after retries' => [['submission_attempts' => 3, 'status' => 'queued'], false],
]);

it('explains the estimate limits without internal field names', function () {
	$user = \App\Models\User::factory()->create();
	$url = route('generations.estimate', ['prompt_characters' => 4001, 'size' => '1024x1024', 'quality' => 'medium', 'reference_images' => 5]);

	$this->actingAs($user)->getJson($url)
		->assertUnprocessable()
		->assertJsonPath('errors.prompt_characters.0', 'The prompt can be at most 4000 characters.')
		->assertJsonPath('errors.reference_images.0', 'You can add at most 4 reference images.');
});
