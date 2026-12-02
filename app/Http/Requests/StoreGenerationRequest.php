<?php

namespace App\Http\Requests;

use App\Generations\GenerationOptions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Checks a new generation against Pixelforge's own limits before anything is stored or sent,
 * so the user sees the problem on the form instead of as a failed generation.
 */
class StoreGenerationRequest extends FormRequest
{
	/**
	 * Blank reference URL rows from the form are dropped before validating.
	 */
	protected function prepareForValidation(): void
	{
		$referenceImages = $this->input('reference_images', []);
		$isList = (is_array($referenceImages)) ? true : false;
		$filledReferenceImages = ($isList) ? array_values(array_filter($referenceImages, fn ($url) => is_string($url) && trim($url) !== '')) : $referenceImages;

		$this->merge(['reference_images' => $filledReferenceImages]);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function rules(): array
	{
		$maximumPromptCharacters = GenerationOptions::MAXIMUM_PROMPT_CHARACTERS;
		$maximumReferenceImages = GenerationOptions::MAXIMUM_REFERENCE_IMAGES;

		return [
			'prompt' => ['required', 'string', 'max:'.$maximumPromptCharacters],
			'size' => ['required', Rule::in(GenerationOptions::SIZES)],
			'quality' => ['required', Rule::in(GenerationOptions::QUALITIES)],
			'reference_images' => ['array', 'max:'.$maximumReferenceImages],
			'reference_images.*' => ['url:http,https', 'max:2048'],
		];
	}

	/**
	 * @return array<string, string>
	 */
	public function messages(): array
	{
		return [
			'reference_images.max' => 'At most :max reference images.',
			'reference_images.*.url' => 'Each reference image must be an http or https URL.',
		];
	}
}
