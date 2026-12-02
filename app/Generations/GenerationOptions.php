<?php

namespace App\Generations;

/**
 * The request options Pixelforge accepts, from its API reference.
 */
final class GenerationOptions
{
	public const SIZES = ['1024x1024', '1536x1024', '1024x1536'];

	public const QUALITIES = ['low', 'medium', 'high'];

	public const DEFAULT_SIZE = '1024x1024';

	public const DEFAULT_QUALITY = 'medium';

	public const MAXIMUM_PROMPT_CHARACTERS = 4000;

	public const MAXIMUM_REFERENCE_IMAGES = 4;
}
