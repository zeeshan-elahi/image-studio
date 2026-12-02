<?php

namespace App\Pricing;

/**
 * Estimates a generation's cost from its request, using Pixelforge's token tables.
 *
 * Known before the run: image tokens (765 per reference URL) and output tokens (fixed by quality
 * and size). Estimated: text tokens (characters / 4, within 15% either way) and reasoning tokens
 * (a range set by quality). The expected figure uses the text estimate and the middle of the
 * reasoning range; the maximum uses the top of both.
 */
final class CostEstimator
{
	public function __construct(private CostCalculator $costCalculator) {}

	public function estimate(
		string $prompt,
		string $size,
		string $quality,
		int $referenceImageCount,
		PricingTable $pricingTable,
		TokenRates $rates,
	): CostEstimate {
		// Pixelforge counts Unicode characters, not bytes.
		$promptCharacterCount = mb_strlen($prompt);

		return $this->estimateForCharacterCount($promptCharacterCount, $size, $quality, $referenceImageCount, $pricingTable, $rates);
	}

	/**
	 * The same estimate from the prompt's length alone, which is all the text tokens depend on.
	 * The live estimate on the generate page uses this, so the prompt never goes into a URL.
	 */
	public function estimateForCharacterCount(
		int $promptCharacterCount,
		string $size,
		string $quality,
		int $referenceImageCount,
		PricingTable $pricingTable,
		TokenRates $rates,
	): CostEstimate {
		$estimatedTextTokens = WholeNumberDivision::roundingUp($promptCharacterCount, $pricingTable->charactersPerTextToken);
		$maximumTextTokens = $pricingTable->maximumTextTokensFor($estimatedTextTokens);

		$imageTokens = $referenceImageCount * $pricingTable->tokensPerReferenceImage;
		$outputTokens = $pricingTable->outputTokensFor($quality, $size);

		$minimumReasoningTokens = $pricingTable->minimumReasoningTokensFor($quality);
		$maximumReasoningTokens = $pricingTable->maximumReasoningTokensFor($quality);
		$reasoningRangeTotal = $minimumReasoningTokens + $maximumReasoningTokens;
		$expectedReasoningTokens = intdiv($reasoningRangeTotal, 2);

		$expectedUsage = new TokenUsage($estimatedTextTokens, $imageTokens, $outputTokens, $expectedReasoningTokens);
		$maximumUsage = new TokenUsage($maximumTextTokens, $imageTokens, $outputTokens, $maximumReasoningTokens);

		$expectedProviderCost = $this->costCalculator->providerCost($expectedUsage, $rates);
		$maximumProviderCost = $this->costCalculator->providerCost($maximumUsage, $rates);
		$expectedUserPrice = $this->costCalculator->userPrice($expectedProviderCost);
		$maximumUserPrice = $this->costCalculator->userPrice($maximumProviderCost);

		return new CostEstimate(
			$expectedUsage,
			$maximumUsage,
			$expectedProviderCost,
			$maximumProviderCost,
			$expectedUserPrice,
			$maximumUserPrice,
		);
	}
}
