<?php

namespace App\Pricing;

use InvalidArgumentException;

/**
 * The token tables from Pixelforge's GET /v1/pricing, used to estimate a generation's usage
 * before it runs.
 */
final readonly class PricingTable
{
	private const BASIS_POINTS_PER_WHOLE = 10_000;

	/**
	 * @param  array<string, array<string, int>>  $outputTokensByQualityAndSize
	 * @param  array<string, array{min: int, max: int}>  $reasoningTokenRangeByQuality
	 */
	public function __construct(
		public int $charactersPerTextToken,
		public int $textTokenVarianceBasisPoints,
		public int $tokensPerReferenceImage,
		private array $outputTokensByQualityAndSize,
		private array $reasoningTokenRangeByQuality,
	) {}

	/**
	 * Builds the table from the "tokens" object of GET /v1/pricing.
	 *
	 * @param  array<string, mixed>  $tokens
	 */
	public static function fromPixelforge(array $tokens): self
	{
		$charactersPerTextToken = $tokens['characters_per_text_token'];
		$textTokenVariance = $tokens['text_token_variance'];
		$tokensPerReferenceImage = $tokens['per_reference_image'];
		$outputTokens = $tokens['output'];
		$reasoningRanges = $tokens['reasoning'];

		// The variance arrives as a fraction (0.15); store it as whole basis points (1,500) so the
		// maximum-text-tokens calculation stays in integer arithmetic.
		$varianceInBasisPoints = $textTokenVariance * self::BASIS_POINTS_PER_WHOLE;
		$roundedVarianceInBasisPoints = (int) round($varianceInBasisPoints);

		return new self($charactersPerTextToken, $roundedVarianceInBasisPoints, $tokensPerReferenceImage, $outputTokens, $reasoningRanges);
	}

	public function outputTokensFor(string $quality, string $size): int
	{
		$hasEntry = (isset($this->outputTokensByQualityAndSize[$quality][$size])) ? true : false;

		if (! $hasEntry) {
			throw new InvalidArgumentException("Pixelforge has no output token count for quality \"{$quality}\" and size \"{$size}\".");
		}

		return $this->outputTokensByQualityAndSize[$quality][$size];
	}

	public function minimumReasoningTokensFor(string $quality): int
	{
		$range = $this->reasoningRangeFor($quality);

		return $range['min'];
	}

	public function maximumReasoningTokensFor(string $quality): int
	{
		$range = $this->reasoningRangeFor($quality);

		return $range['max'];
	}

	/**
	 * The most input text tokens Pixelforge may count for a prompt it estimates at the given count.
	 */
	public function maximumTextTokensFor(int $estimatedTextTokens): int
	{
		$upperBoundBasisPoints = self::BASIS_POINTS_PER_WHOLE + $this->textTokenVarianceBasisPoints;
		$scaledUpperBound = $estimatedTextTokens * $upperBoundBasisPoints;

		return WholeNumberDivision::roundingUp($scaledUpperBound, self::BASIS_POINTS_PER_WHOLE);
	}

	/**
	 * @return array{min: int, max: int}
	 */
	private function reasoningRangeFor(string $quality): array
	{
		$hasRange = (isset($this->reasoningTokenRangeByQuality[$quality])) ? true : false;

		if (! $hasRange) {
			throw new InvalidArgumentException("Pixelforge has no reasoning token range for quality \"{$quality}\".");
		}

		return $this->reasoningTokenRangeByQuality[$quality];
	}
}
