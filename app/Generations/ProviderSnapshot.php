<?php

namespace App\Generations;

use App\Pricing\TokenRates;
use App\Pricing\TokenUsage;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A Pixelforge generation object as it was at one moment: from a webhook event, a poll, or the
 * response to the create request. Every source is turned into one of these and applied the same way.
 */
final readonly class ProviderSnapshot
{
	public function __construct(
		public string $providerGenerationId,
		public GenerationStatus $status,
		public ?string $generationUuid,
		public ?TokenRates $rates,
		public ?TokenUsage $usage,
		public ?string $imageUrl,
		public ?CarbonImmutable $imageUrlExpiresAt,
		public ?string $errorCode,
		public ?string $errorMessage,
		public ?CarbonImmutable $createdAt,
		public ?CarbonImmutable $startedAt,
		public ?CarbonImmutable $completedAt,
	) {}

	/**
	 * @param  array<string, mixed>  $generation  The generation object, as Pixelforge sends it.
	 */
	public static function fromPixelforge(array $generation): self
	{
		$providerGenerationId = $generation['id'] ?? null;
		$statusValue = $generation['status'] ?? null;
		$hasIdentity = (is_string($providerGenerationId) && is_string($statusValue)) ? true : false;

		if (! $hasIdentity) {
			throw new InvalidArgumentException('A Pixelforge generation needs an id and a status.');
		}

		$status = GenerationStatus::from($statusValue);
		$metadata = $generation['metadata'] ?? [];
		$generationUuid = $metadata['generation_uuid'] ?? null;

		$ratesData = $generation['rates'] ?? null;
		$rates = (is_array($ratesData)) ? TokenRates::fromPixelforge($ratesData) : null;

		$usageData = $generation['usage'] ?? null;
		$usage = (is_array($usageData)) ? TokenUsage::fromPixelforge($usageData) : null;

		$error = $generation['error'] ?? null;
		$errorCode = (is_array($error)) ? ($error['code'] ?? null) : null;
		$errorMessage = (is_array($error)) ? ($error['message'] ?? null) : null;

		$imageUrl = $generation['image_url'] ?? null;
		$imageUrlExpiresAtValue = $generation['image_url_expires_at'] ?? null;
		$createdAtValue = $generation['created_at'] ?? null;
		$startedAtValue = $generation['started_at'] ?? null;
		$completedAtValue = $generation['completed_at'] ?? null;

		$imageUrlExpiresAt = self::parseTimestamp($imageUrlExpiresAtValue);
		$createdAt = self::parseTimestamp($createdAtValue);
		$startedAt = self::parseTimestamp($startedAtValue);
		$completedAt = self::parseTimestamp($completedAtValue);

		return new self(
			$providerGenerationId,
			$status,
			$generationUuid,
			$rates,
			$usage,
			$imageUrl,
			$imageUrlExpiresAt,
			$errorCode,
			$errorMessage,
			$createdAt,
			$startedAt,
			$completedAt,
		);
	}

	private static function parseTimestamp(?string $timestamp): ?CarbonImmutable
	{
		if ($timestamp === null) {
			return null;
		}

		return CarbonImmutable::parse($timestamp)->utc();
	}
}
