<?php

namespace App\Generations;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An image a user asked for, and everything we know about it from Pixelforge.
 * Money columns are whole nanodollars; see App\Pricing\Nanodollars.
 */
class Generation extends Model
{
	/**
	 * How long after it was asked for we keep sending an unaccepted generation by ourselves. A
	 * later send could create it, and charge for it, long after the user expected.
	 */
	public const SEND_FOR_SECONDS = 3600;

	/**
	 * How long after we learned it was accepted we keep polling a generation that hasn't finished.
	 */
	public const POLL_FOR_SECONDS = 86400;

	protected $fillable = [
		'uuid',
		'user_id',
		'provider_generation_id',
		'status',
		'prompt',
		'size',
		'quality',
		'reference_images',
		'estimated_user_price_nanodollars',
		'maximum_user_price_nanodollars',
		'estimate_rates',
		'billing_rates',
		'usage',
		'provider_cost_nanodollars',
		'user_price_nanodollars',
		'image_url',
		'image_url_expires_at',
		'error_code',
		'error_message',
		'submission_attempts',
		'limit_waits',
		'unconfirmed_since',
		'accepted_at',
		'review_logged_at',
		'provider_created_at',
		'started_at',
		'completed_at',
		'last_synced_at',
	];

	/**
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'status' => GenerationStatus::class,
			'reference_images' => 'array',
			'estimate_rates' => 'array',
			'billing_rates' => 'array',
			'usage' => 'array',
			'estimated_user_price_nanodollars' => 'integer',
			'maximum_user_price_nanodollars' => 'integer',
			'provider_cost_nanodollars' => 'integer',
			'user_price_nanodollars' => 'integer',
			'submission_attempts' => 'integer',
			'limit_waits' => 'integer',
			'unconfirmed_since' => 'datetime',
			'accepted_at' => 'datetime',
			'review_logged_at' => 'datetime',
			'image_url_expires_at' => 'datetime',
			'provider_created_at' => 'datetime',
			'started_at' => 'datetime',
			'completed_at' => 'datetime',
			'last_synced_at' => 'datetime',
		];
	}

	/**
	 * Unfinished for so long that we have stopped chasing it. It is not failed: we don't know
	 * that it did, and a webhook can still finish and charge it.
	 */
	public function needsReview(): bool
	{
		if ($this->status->isFinal()) {
			return false;
		}

		$isUnaccepted = ($this->status === GenerationStatus::Submitting) ? true : false;
		$automaticSeconds = ($isUnaccepted) ? self::SEND_FOR_SECONDS : self::POLL_FOR_SECONDS;
		// Two clocks: sending is limited from when the user asked, polling from when we learned
		// Pixelforge had it, which after an operator resend can be much later.
		$countedFrom = ($isUnaccepted) ? $this->created_at : ($this->accepted_at ?? $this->created_at);

		return $countedFrom->lte(now()->subSeconds($automaticSeconds));
	}

	/**
	 * @return BelongsTo<User, $this>
	 */
	public function user(): BelongsTo
	{
		return $this->belongsTo(User::class);
	}

	/**
	 * @return HasOne<LedgerEntry, $this>
	 */
	public function charge(): HasOne
	{
		return $this->hasOne(LedgerEntry::class);
	}
}
