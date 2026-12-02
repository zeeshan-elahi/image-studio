<?php

namespace App\Generations;

use App\Pricing\Nanodollars;
use Carbon\CarbonImmutable;

/**
 * Shapes a generation for the history page. Money is sent both rounded for display and exact, so
 * the page can show the short figure and the full nine-decimal amount on hover.
 */
final class GenerationPresenter
{
	/**
	 * unconfirmed_since is also set while a normal request is in flight, which takes at most 20
	 * seconds (5 to connect, 15 for the response). Only older doubt is worth showing.
	 */
	public const SHOW_UNCONFIRMED_AFTER_SECONDS = 30;

	/**
	 * @return array<string, mixed>
	 */
	public static function forHistory(Generation $generation): array
	{
		$status = $generation->status;
		$estimatedPrice = new Nanodollars($generation->estimated_user_price_nanodollars);
		$maximumPrice = new Nanodollars($generation->maximum_user_price_nanodollars);
		$hasActualPrice = ($generation->user_price_nanodollars !== null) ? true : false;
		$actualPrice = ($hasActualPrice) ? new Nanodollars($generation->user_price_nanodollars) : null;

		$expiresAt = $generation->image_url_expires_at;
		$isImageAvailable = ($generation->image_url !== null && $expiresAt !== null && $expiresAt->isFuture()) ? true : false;
		$createdAt = CarbonImmutable::parse($generation->created_at);
		$showUnconfirmedFrom = CarbonImmutable::now()->subSeconds(self::SHOW_UNCONFIRMED_AFTER_SECONDS);
		$needsReview = $generation->needsReview();
		$isAwaitingConfirmation = (
			! $needsReview &&
			$status === GenerationStatus::Submitting &&
			$generation->unconfirmed_since !== null &&
			$generation->unconfirmed_since->lte($showUnconfirmedFrom)
		);

		// With nothing in doubt, even one counted attempt means that request was turned away. A
		// request in flight has unconfirmed_since set, so a first try doesn't count as retrying.
		$hasBeenTurnedAway = (
			$generation->limit_waits > 0 ||
			$generation->submission_attempts > 1 ||
			($generation->submission_attempts === 1 && $generation->unconfirmed_since === null)
		);
		$isRetrying = ($status === GenerationStatus::Submitting && ! $needsReview && ! $isAwaitingConfirmation && $hasBeenTurnedAway);

		return [
			'id' => $generation->id,
			'status' => $status->value,
			'is_final' => $status->isFinal(),
			'is_awaiting_confirmation' => $isAwaitingConfirmation,
			'needs_review' => $needsReview,
			'is_retrying' => $isRetrying,
			'prompt' => $generation->prompt,
			'size' => $generation->size,
			'quality' => $generation->quality,
			'reference_image_count' => count($generation->reference_images ?? []),
			'estimated_price' => self::money($estimatedPrice),
			'maximum_price' => self::money($maximumPrice),
			'actual_price' => ($actualPrice !== null) ? self::money($actualPrice) : null,
			'image_url' => ($isImageAvailable) ? $generation->image_url : null,
			'image_expired' => ($generation->image_url !== null && ! $isImageAvailable) ? true : false,
			'error_code' => $generation->error_code,
			'error_message' => $generation->error_message,
			'created_at' => $createdAt->toIso8601String(),
		];
	}

	/**
	 * @return array{display: string, exact: string}
	 */
	public static function money(Nanodollars $amount): array
	{
		$displayAmount = $amount->toDisplayString();
		$exactAmount = '$'.$amount->toDecimalString();

		return ['display' => $displayAmount, 'exact' => $exactAmount];
	}
}
