<?php

namespace App\Pricing;

/**
 * What a generation is expected to cost before it runs, and an estimated maximum.
 * Part of the usage is only known once the generation finishes, so both figures are kept
 * and shown to the user.
 */
final readonly class CostEstimate
{
	public function __construct(
		public TokenUsage $expectedUsage,
		public TokenUsage $maximumUsage,
		public Nanodollars $expectedProviderCost,
		public Nanodollars $maximumProviderCost,
		public Nanodollars $expectedUserPrice,
		public Nanodollars $maximumUserPrice,
	) {}
}
