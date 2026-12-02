<?php

namespace App\Generations;

use Illuminate\Database\Eloquent\Model;

/**
 * A Pixelforge webhook event we have accepted, kept so a repeated delivery is recognised.
 */
class WebhookEvent extends Model
{
	protected $fillable = [
		'event_id',
		'event_type',
		'provider_generation_id',
		'delivery_attempt',
		'payload',
		'processed_at',
	];

	/**
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'payload' => 'array',
			'delivery_attempt' => 'integer',
			'processed_at' => 'datetime',
		];
	}
}
