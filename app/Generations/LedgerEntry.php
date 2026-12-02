<?php

namespace App\Generations;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money moving in or out of a user's credit, in whole nanodollars. A generation charge is a
 * negative amount and records the provider cost behind it.
 */
class LedgerEntry extends Model
{
	public const TYPE_GENERATION_CHARGE = 'generation_charge';

	protected $fillable = [
		'user_id',
		'generation_id',
		'type',
		'amount_nanodollars',
		'provider_cost_nanodollars',
		'occurred_at',
	];

	/**
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'amount_nanodollars' => 'integer',
			'provider_cost_nanodollars' => 'integer',
			'occurred_at' => 'datetime',
		];
	}

	/**
	 * @return BelongsTo<User, $this>
	 */
	public function user(): BelongsTo
	{
		return $this->belongsTo(User::class);
	}

	/**
	 * @return BelongsTo<Generation, $this>
	 */
	public function generation(): BelongsTo
	{
		return $this->belongsTo(Generation::class);
	}
}
