<?php

use App\Pricing\CostCalculator;
use App\Pricing\CostEstimator;
use App\Pricing\PricingTable;
use App\Pricing\TokenRates;

/**
 * @return array{0: PricingTable, 1: TokenRates}
 */
function documentedPricing(): array
{
	$fixturePath = __DIR__.'/../../Fixtures/pixelforge/pricing.json';
	$fixtureContents = file_get_contents($fixturePath);
	$pricing = json_decode($fixtureContents, true, flags: JSON_THROW_ON_ERROR);

	$tokens = $pricing['tokens'];
	$rates = $pricing['rates'];

	return [PricingTable::fromPixelforge($tokens), TokenRates::fromPixelforge($rates)];
}

function estimator(): CostEstimator
{
	return new CostEstimator(new CostCalculator);
}

it('reproduces the docs worked example for the most a generation can cost', function () {
	// Docs: high quality, 1536x1024, a 400-character prompt and 2 reference images cost at most
	// 115 text + 1,530 image + 6,450 output + 8,000 reasoning tokens = $0.373875000.
	[$pricingTable, $rates] = documentedPricing();
	$prompt = str_repeat('a', 400);

	$estimate = estimator()->estimate($prompt, '1536x1024', 'high', 2, $pricingTable, $rates);

	expect($estimate->maximumUsage->inputTextTokens)->toBe(115)
		->and($estimate->maximumUsage->inputImageTokens)->toBe(1530)
		->and($estimate->maximumUsage->outputTokens)->toBe(6450)
		->and($estimate->maximumUsage->reasoningTokens)->toBe(8000)
		->and($estimate->maximumProviderCost->toDecimalString())->toBe('0.373875000');
});

it('uses the text estimate and the middle of the reasoning range for the expected cost', function () {
	// 100 text × 5 + 1,530 image × 10 + 6,450 output × 40 + 4,500 reasoning × 12.50, per 1M tokens.
	[$pricingTable, $rates] = documentedPricing();
	$prompt = str_repeat('a', 400);

	$estimate = estimator()->estimate($prompt, '1536x1024', 'high', 2, $pricingTable, $rates);

	expect($estimate->expectedUsage->inputTextTokens)->toBe(100)
		->and($estimate->expectedUsage->reasoningTokens)->toBe(4500)
		->and($estimate->expectedProviderCost->toDecimalString())->toBe('0.330050000');
});

it('adds the markup to both estimated figures', function () {
	[$pricingTable, $rates] = documentedPricing();
	$prompt = str_repeat('a', 400);

	$estimate = estimator()->estimate($prompt, '1536x1024', 'high', 2, $pricingTable, $rates);

	expect($estimate->maximumUserPrice->toDecimalString())->toBe('0.467343750')
		->and($estimate->expectedUserPrice->toDecimalString())->toBe('0.412562500');
});

it('counts characters, not bytes', function () {
	// Eight two-byte characters are 8 characters, so ceil(8 / 4) = 2 text tokens, not 4.
	[$pricingTable, $rates] = documentedPricing();
	$prompt = str_repeat('é', 8);

	$estimate = estimator()->estimate($prompt, '1024x1024', 'low', 0, $pricingTable, $rates);

	expect($estimate->expectedUsage->inputTextTokens)->toBe(2);
});

it('rounds a partial text token up', function () {
	// 5 characters is 1.25 tokens, estimated as 2; the 15% ceiling on 2 is 2.3, so at most 3.
	[$pricingTable, $rates] = documentedPricing();

	$estimate = estimator()->estimate('abcde', '1024x1024', 'medium', 0, $pricingTable, $rates);

	expect($estimate->expectedUsage->inputTextTokens)->toBe(2)
		->and($estimate->maximumUsage->inputTextTokens)->toBe(3);
});

it('rejects a size or quality Pixelforge does not offer', function () {
	[$pricingTable, $rates] = documentedPricing();

	estimator()->estimate('a prompt', '512x512', 'medium', 0, $pricingTable, $rates);
})->throws(InvalidArgumentException::class);
