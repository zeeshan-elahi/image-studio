<?php

use App\Generations\Generation;
use App\Generations\GenerationStateMachine;
use App\Generations\GenerationStatus;
use App\Generations\LedgerEntry;
use App\Generations\ProviderSnapshot;

require_once __DIR__.'/helpers.php';

function applyStatus(Generation $generation, string $status): ?Generation
{
	$generationObject = pixelforgeGeneration($generation, $status);
	$snapshot = ProviderSnapshot::fromPixelforge($generationObject);

	return app(GenerationStateMachine::class)->apply($snapshot);
}

it('moves through queued and processing to succeeded and charges the exact cost plus 25%', function () {
	$generation = submittingGeneration();

	applyStatus($generation, 'queued');
	applyStatus($generation, 'processing');
	applyStatus($generation, 'succeeded');

	$generation->refresh();
	$charge = $generation->charge;

	// The docs' succeeded example costs $0.305510000; plus 25% is $0.381887500.
	expect($generation->status)->toBe(GenerationStatus::Succeeded)
		->and($generation->provider_generation_id)->toBe(PROVIDER_ID)
		->and($generation->provider_cost_nanodollars)->toBe(305_510_000)
		->and($generation->user_price_nanodollars)->toBe(381_887_500)
		->and($generation->image_url)->not->toBeNull()
		->and($charge->amount_nanodollars)->toBe(-381_887_500)
		->and($charge->provider_cost_nanodollars)->toBe(305_510_000);
});

it('charges once when the succeeded event arrives twice', function () {
	$generation = submittingGeneration();

	applyStatus($generation, 'succeeded');
	applyStatus($generation, 'succeeded');

	expect(LedgerEntry::count())->toBe(1);
});

it('ignores a late processing event that arrives after succeeded', function () {
	$generation = submittingGeneration();

	applyStatus($generation, 'succeeded');
	applyStatus($generation, 'processing');

	$generation->refresh();

	expect($generation->status)->toBe(GenerationStatus::Succeeded)
		->and(LedgerEntry::count())->toBe(1);
});

it('records a failure without charging, and never leaves failed', function () {
	$generation = submittingGeneration();

	applyStatus($generation, 'failed');
	applyStatus($generation, 'succeeded');

	$generation->refresh();

	expect($generation->status)->toBe(GenerationStatus::Failed)
		->and($generation->error_code)->toBe('internal_error')
		->and($generation->user_price_nanodollars)->toBe(0)
		->and(LedgerEntry::count())->toBe(0);
});

it('matches a webhook that arrives before the create request returned, by our uuid', function () {
	// The row is still "submitting" with no Pixelforge id when the first event lands.
	$generation = submittingGeneration();

	$updated = applyStatus($generation, 'processing');

	expect($updated->id)->toBe($generation->id)
		->and($updated->provider_generation_id)->toBe(PROVIDER_ID)
		->and($updated->status)->toBe(GenerationStatus::Processing);
});

it('refuses a uuid match that carries a different Pixelforge id, so nothing is charged for it', function () {
	$generation = submittingGeneration();
	applyStatus($generation, 'queued');

	$generationObject = pixelforgeGeneration($generation, 'succeeded');
	$generationObject['id'] = 'gen_a_different_one';
	$snapshot = ProviderSnapshot::fromPixelforge($generationObject);

	$result = app(GenerationStateMachine::class)->apply($snapshot);

	$generation->refresh();

	expect($result)->toBeNull()
		->and($generation->status)->toBe(GenerationStatus::Queued)
		->and($generation->provider_generation_id)->toBe(PROVIDER_ID)
		->and(LedgerEntry::count())->toBe(0);
});

it('returns null for a generation that is not ours', function () {
	$snapshot = ProviderSnapshot::fromPixelforge([
		'id' => 'gen_someone_else',
		'status' => 'succeeded',
		'metadata' => [],
	]);

	$result = app(GenerationStateMachine::class)->apply($snapshot);

	expect($result)->toBeNull();
});

it('refuses to complete a success that has no usage, so nothing is charged blind', function () {
	$generation = submittingGeneration();
	$generationObject = pixelforgeGeneration($generation, 'succeeded');
	$generationObject['usage'] = null;
	$snapshot = ProviderSnapshot::fromPixelforge($generationObject);

	expect(fn () => app(GenerationStateMachine::class)->apply($snapshot))->toThrow(RuntimeException::class);

	$generation->refresh();

	expect($generation->status)->toBe(GenerationStatus::Submitting)
		->and(LedgerEntry::count())->toBe(0);
});
