<?php

use App\Pricing\CostCalculator;
use App\Pricing\Nanodollars;
use App\Pricing\TokenRates;
use App\Pricing\TokenUsage;

function documentedRates(): TokenRates
{
	return TokenRates::fromPixelforge([
		'input_text_tokens' => '5.00',
		'input_image_tokens' => '10.00',
		'output_tokens' => '40.00',
		'reasoning_tokens' => '12.50',
	]);
}

it('matches the cost Pixelforge reports in its usage example', function () {
	// From the GET /v1/usage example in the API docs: these token totals were billed "0.169080000".
	$usage = TokenUsage::fromPixelforge([
		'input_text_tokens' => 41,
		'input_image_tokens' => 0,
		'output_tokens' => 3300,
		'reasoning_tokens' => 2950,
	]);

	$cost = (new CostCalculator)->providerCost($usage, documentedRates());

	expect($cost->toDecimalString())->toBe('0.169080000');
});

it('prices the documented succeeded generation', function () {
	// Usage of the succeeded example in the docs: 12×5 + 765×10 + 6450×40 + 3184×12.50 per 1M tokens.
	$usage = new TokenUsage(12, 765, 6450, 3184);

	$cost = (new CostCalculator)->providerCost($usage, documentedRates());

	expect($cost->toDecimalString())->toBe('0.305510000');
});

it('costs nothing for no usage', function () {
	$usage = new TokenUsage(0, 0, 0, 0);

	$cost = (new CostCalculator)->providerCost($usage, documentedRates());

	expect($cost->amount)->toBe(0);
});

it('charges the user cost plus 25%', function () {
	$providerCost = Nanodollars::fromDecimalString('0.169080000');

	$price = (new CostCalculator)->userPrice($providerCost);

	expect($price->toDecimalString())->toBe('0.211350000');
});

it('rounds a fractional markup up to the next nanodollar', function () {
	// 1 nanodollar × 1.25 = 1.25 nanodollars, which cannot be stored; the user is charged 2.
	$price = (new CostCalculator)->userPrice(new Nanodollars(1));

	expect($price->amount)->toBe(2);
});

it('keeps the rates exactly when stored and read back', function () {
	$stored = documentedRates()->toPixelforge();
	$readBack = TokenRates::fromPixelforge($stored);

	expect($readBack->reasoningPerMillionTokens->toDecimalString())->toBe('12.500000000');
});

it('rejects rates with a missing token type', function () {
	TokenRates::fromPixelforge(['input_text_tokens' => '5.00']);
})->throws(InvalidArgumentException::class);
