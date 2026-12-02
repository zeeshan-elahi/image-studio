<?php

namespace App\Pricing;

use InvalidArgumentException;

/**
 * How many tokens of each kind a generation used (or is estimated to use).
 */
final readonly class TokenUsage
{
	public function __construct(
		public int $inputTextTokens,
		public int $inputImageTokens,
		public int $outputTokens,
		public int $reasoningTokens,
	) {
		$hasNegativeCount = ($inputTextTokens < 0 || $inputImageTokens < 0 || $outputTokens < 0 || $reasoningTokens < 0) ? true : false;

		if ($hasNegativeCount) {
			throw new InvalidArgumentException('Token counts cannot be negative.');
		}
	}

	/**
	 * Builds the usage from Pixelforge's "usage" object on a succeeded generation.
	 *
	 * @param  array<string, int>  $usage
	 */
	public static function fromPixelforge(array $usage): self
	{
		$inputTextTokens = self::requiredCount($usage, 'input_text_tokens');
		$inputImageTokens = self::requiredCount($usage, 'input_image_tokens');
		$outputTokens = self::requiredCount($usage, 'output_tokens');
		$reasoningTokens = self::requiredCount($usage, 'reasoning_tokens');

		return new self($inputTextTokens, $inputImageTokens, $outputTokens, $reasoningTokens);
	}

	/**
	 * @return array<string, int>
	 */
	public function toPixelforge(): array
	{
		return [
			'input_text_tokens' => $this->inputTextTokens,
			'input_image_tokens' => $this->inputImageTokens,
			'output_tokens' => $this->outputTokens,
			'reasoning_tokens' => $this->reasoningTokens,
		];
	}

	/**
	 * @param  array<string, int>  $usage
	 */
	private static function requiredCount(array $usage, string $tokenType): int
	{
		$hasCount = (isset($usage[$tokenType]) && is_int($usage[$tokenType])) ? true : false;

		if (! $hasCount) {
			throw new InvalidArgumentException("Pixelforge usage is missing \"{$tokenType}\".");
		}

		return $usage[$tokenType];
	}
}
