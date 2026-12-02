<?php

use App\Generations\Generation;
use App\Generations\GenerationStatus;
use App\Models\User;
use Illuminate\Support\Str;

// Shared by the generation feature tests.

const PROVIDER_ID = 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K';

/**
 * @param  array<int, string>  $referenceImages
 */
function submittingGeneration(array $referenceImages = ['https://example.com/style.png']): Generation
{
	$user = User::factory()->create();
	$uuid = (string) Str::uuid();

	return Generation::create([
		'uuid' => $uuid,
		'user_id' => $user->id,
		'status' => GenerationStatus::Submitting,
		'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
		'size' => '1536x1024',
		'quality' => 'high',
		'reference_images' => $referenceImages,
		'estimated_user_price_nanodollars' => 412_562_500,
		'maximum_user_price_nanodollars' => 467_343_750,
		'estimate_rates' => ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50'],
	]);
}

/**
 * A Pixelforge generation object shaped like the docs' examples, at the given status.
 *
 * @return array<string, mixed>
 */
function pixelforgeGeneration(Generation $generation, string $status): array
{
	$isSucceeded = ($status === 'succeeded') ? true : false;
	$isFailed = ($status === 'failed') ? true : false;
	$hasStarted = ($status !== 'queued') ? true : false;

	return [
		'id' => PROVIDER_ID,
		'object' => 'generation',
		'status' => $status,
		'metadata' => ['generation_uuid' => $generation->uuid],
		'image_url' => $isSucceeded ? 'https://pixelforge.promptedit.dev/images/'.PROVIDER_ID.'.png' : null,
		'image_url_expires_at' => $isSucceeded ? '2026-11-05T14:03:29Z' : null,
		'usage' => $isSucceeded ? ['input_text_tokens' => 12, 'input_image_tokens' => 765, 'output_tokens' => 6450, 'reasoning_tokens' => 3184, 'total_tokens' => 10411] : null,
		'rates' => ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50'],
		'error' => $isFailed ? ['code' => 'internal_error', 'message' => 'Something went wrong on our side while generating.'] : null,
		'created_at' => '2026-11-04T14:03:11Z',
		'started_at' => $hasStarted ? '2026-11-04T14:03:13Z' : null,
		'completed_at' => ($isSucceeded || $isFailed) ? '2026-11-04T14:03:29Z' : null,
	];
}
