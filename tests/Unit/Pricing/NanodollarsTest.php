<?php

use App\Pricing\Nanodollars;
use App\Pricing\WholeNumberDivision;

it('parses Pixelforge dollar strings exactly', function (string $dollars, int $expectedNanodollars) {
	$amount = Nanodollars::fromDecimalString($dollars);

	expect($amount->amount)->toBe($expectedNanodollars);
})->with([
	'nine decimals' => ['0.046125000', 46_125_000],
	'two decimals (a rate)' => ['12.50', 12_500_000_000],
	'whole dollars' => ['3', 3_000_000_000],
	'one nanodollar' => ['0.000000001', 1],
	'zero' => ['0.000000000', 0],
]);

it('formats amounts with nine decimal places', function () {
	$amount = new Nanodollars(373_875_000);

	expect($amount->toDecimalString())->toBe('0.373875000');
});

it('round-trips through the Pixelforge format', function () {
	$amount = Nanodollars::fromDecimalString('1.169080001');

	expect($amount->toDecimalString())->toBe('1.169080001');
});

it('rejects amounts it cannot hold exactly', function (string $dollars) {
	Nanodollars::fromDecimalString($dollars);
})->with([
	'ten decimals' => ['0.0000000001'],
	'negative' => ['-1.00'],
	'exponent' => ['1e3'],
	'empty' => [''],
	'comma' => ['1,50'],
])->throws(InvalidArgumentException::class);

it('rounds half up for display only', function (int $nanodollars, string $expectedDisplay) {
	$amount = new Nanodollars($nanodollars);

	expect($amount->toDisplayString())->toBe($expectedDisplay);
})->with([
	'exact at six decimals' => [412_562_000, '$0.412562'],
	'half rounds up' => [412_562_500, '$0.412563'],
	'below half rounds down' => [412_562_499, '$0.412562'],
	'carries into dollars' => [999_999_500, '$1.000000'],
	'zero' => [0, '$0.000000'],
]);

it('adds amounts', function () {
	$sum = (new Nanodollars(1))->plus(new Nanodollars(2));

	expect($sum->amount)->toBe(3);
});

it('rounds a remainder up, never down', function () {
	expect(WholeNumberDivision::roundingUp(10, 5))->toBe(2)
		->and(WholeNumberDivision::roundingUp(11, 5))->toBe(3)
		->and(WholeNumberDivision::roundingUp(0, 5))->toBe(0);
});
