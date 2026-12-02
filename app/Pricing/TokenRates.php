<?php

namespace App\Pricing;

use InvalidArgumentException;

/**
 * Pixelforge's price for each kind of token, in US dollars per 1,000,000 tokens.
 * A generation carries the rates it was created at, and those are the rates it is billed at.
 */
final readonly class TokenRates
{
	public const TOKENS_PER_RATE_UNIT = 1_000_000;

	public function __construct(
		public Nanodollars $inputTextPerMillionTokens,
		public Nanodollars $inputImagePerMillionTokens,
		public Nanodollars $outputPerMillionTokens,
		public Nanodollars $reasoningPerMillionTokens,
	) {}

	/**
	 * Builds the rates from Pixelforge's "rates" object, e.g. {"input_text_tokens": "5.00", ...}.
	 *
	 * @param  array<string, string>  $rates
	 */
	public static function fromPixelforge(array $rates): self
	{
		$inputTextRate = self::requiredRate($rates, 'input_text_tokens');
		$inputImageRate = self::requiredRate($rates, 'input_image_tokens');
		$outputRate = self::requiredRate($rates, 'output_tokens');
		$reasoningRate = self::requiredRate($rates, 'reasoning_tokens');

		return new self($inputTextRate, $inputImageRate, $outputRate, $reasoningRate);
	}

	/**
	 * The rates in Pixelforge's format, for storing alongside a generation.
	 *
	 * @return array<string, string>
	 */
	public function toPixelforge(): array
	{
		return [
			'input_text_tokens' => $this->inputTextPerMillionTokens->toDecimalString(),
			'input_image_tokens' => $this->inputImagePerMillionTokens->toDecimalString(),
			'output_tokens' => $this->outputPerMillionTokens->toDecimalString(),
			'reasoning_tokens' => $this->reasoningPerMillionTokens->toDecimalString(),
		];
	}

	/**
	 * @param  array<string, string>  $rates
	 */
	private static function requiredRate(array $rates, string $tokenType): Nanodollars
	{
		$hasRate = (isset($rates[$tokenType]) && is_string($rates[$tokenType])) ? true : false;

		if (! $hasRate) {
			throw new InvalidArgumentException("Pixelforge rates are missing \"{$tokenType}\".");
		}

		$rate = $rates[$tokenType];

		return Nanodollars::fromDecimalString($rate);
	}
}
