<?php

namespace App\Pricing;

/**
 * Turns token usage into money: what Pixelforge charges us, and what we charge the user.
 */
final class CostCalculator
{
	/**
	 * Users pay Pixelforge's cost plus this markup.
	 */
	public const MARKUP_PERCENT = 25;

	/**
	 * Pixelforge's exact cost for the given usage at the given rates.
	 *
	 * Each count is multiplied by its rate per 1M tokens and the products are summed before the
	 * single division by 1M, so no intermediate amount is ever truncated. With Pixelforge's rates
	 * the division is always exact; if a rate ever made it inexact, the cost rounds up rather than
	 * under-recording what the provider will bill.
	 */
	public function providerCost(TokenUsage $usage, TokenRates $rates): Nanodollars
	{
		$inputTextTotal = $usage->inputTextTokens * $rates->inputTextPerMillionTokens->amount;
		$inputImageTotal = $usage->inputImageTokens * $rates->inputImagePerMillionTokens->amount;
		$outputTotal = $usage->outputTokens * $rates->outputPerMillionTokens->amount;
		$reasoningTotal = $usage->reasoningTokens * $rates->reasoningPerMillionTokens->amount;

		$totalAtMillionTokenScale = $inputTextTotal + $inputImageTotal + $outputTotal + $reasoningTotal;
		$costInNanodollars = WholeNumberDivision::roundingUp($totalAtMillionTokenScale, TokenRates::TOKENS_PER_RATE_UNIT);

		return new Nanodollars($costInNanodollars);
	}

	/**
	 * What the user pays for a given provider cost: the cost plus the markup, rounded up to the
	 * next whole nanodollar when the markup leaves a fraction (at most $0.000000001, in our favour).
	 */
	public function userPrice(Nanodollars $providerCost): Nanodollars
	{
		$markedUpPercentOfCost = 100 + self::MARKUP_PERCENT;
		$markedUpTimesHundred = $providerCost->amount * $markedUpPercentOfCost;
		$priceInNanodollars = WholeNumberDivision::roundingUp($markedUpTimesHundred, 100);

		return new Nanodollars($priceInNanodollars);
	}
}
