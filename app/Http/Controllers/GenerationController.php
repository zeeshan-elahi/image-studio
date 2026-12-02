<?php

namespace App\Http\Controllers;

use App\Generations\Generation;
use App\Generations\GenerationOptions;
use App\Generations\GenerationPresenter;
use App\Generations\GenerationStatus;
use App\Generations\SubmitGeneration;
use App\Http\Requests\StoreGenerationRequest;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeRejectedRequest;
use App\Pixelforge\PixelforgeTemporarilyUnavailable;
use App\Pricing\CostEstimate;
use App\Pricing\CostEstimator;
use App\Pricing\PricingTable;
use App\Pricing\TokenRates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The generate page, its live estimate, submitting a generation, and the history page.
 */
class GenerationController
{
	private const HISTORY_PAGE_SIZE = 50;

	public function __construct(
		private PixelforgeClient $pixelforge,
		private CostEstimator $costEstimator,
	) {}

	public function create(): Response
	{
		return Inertia::render('Generations/Create', [
			'sizes' => GenerationOptions::SIZES,
			'qualities' => GenerationOptions::QUALITIES,
			'defaultSize' => GenerationOptions::DEFAULT_SIZE,
			'defaultQuality' => GenerationOptions::DEFAULT_QUALITY,
			'maximumPromptCharacters' => GenerationOptions::MAXIMUM_PROMPT_CHARACTERS,
			'maximumReferenceImages' => GenerationOptions::MAXIMUM_REFERENCE_IMAGES,
		]);
	}

	/**
	 * The live estimate shown as the user types. It takes the prompt's length, not the prompt, so
	 * the prompt never ends up in a URL or an access log.
	 */
	public function estimate(Request $request): JsonResponse
	{
		$maximumPromptCharacters = GenerationOptions::MAXIMUM_PROMPT_CHARACTERS;
		$maximumReferenceImages = GenerationOptions::MAXIMUM_REFERENCE_IMAGES;

		$validated = $request->validate([
			'prompt_characters' => ['required', 'integer', 'min:0', 'max:'.$maximumPromptCharacters],
			'size' => ['required', Rule::in(GenerationOptions::SIZES)],
			'quality' => ['required', Rule::in(GenerationOptions::QUALITIES)],
			'reference_images' => ['required', 'integer', 'min:0', 'max:'.$maximumReferenceImages],
		], [
			'prompt_characters.max' => "The prompt can be at most {$maximumPromptCharacters} characters.",
			'reference_images.max' => "You can add at most {$maximumReferenceImages} reference images.",
		]);

		$promptCharacters = (int) $validated['prompt_characters'];
		$size = $validated['size'];
		$quality = $validated['quality'];
		$referenceImageCount = (int) $validated['reference_images'];

		try {
			[$pricingTable, $rates] = $this->currentPricing();
		} catch (PixelforgeTemporarilyUnavailable|PixelforgeRejectedRequest) {
			return response()->json(['message' => 'Prices are unavailable right now. Try again in a moment.'], 503);
		}

		$estimate = $this->costEstimator->estimateForCharacterCount($promptCharacters, $size, $quality, $referenceImageCount, $pricingTable, $rates);
		$estimatePresentation = $this->presentEstimate($estimate);

		return response()->json($estimatePresentation);
	}

	/**
	 * Stores the generation with its estimate, then queues the submission. The row exists before
	 * Pixelforge is called, so a webhook can never arrive for a generation we don't have.
	 */
	public function store(StoreGenerationRequest $request): RedirectResponse
	{
		$validated = $request->validated();
		$prompt = $validated['prompt'];
		$size = $validated['size'];
		$quality = $validated['quality'];
		$referenceImages = $validated['reference_images'] ?? [];
		$referenceImageCount = count($referenceImages);

		try {
			[$pricingTable, $rates] = $this->currentPricing();
		} catch (PixelforgeTemporarilyUnavailable|PixelforgeRejectedRequest) {
			return back()->withInput()->withErrors(['prompt' => 'Prices are unavailable right now, so nothing was submitted. Try again in a moment.']);
		}

		$estimate = $this->costEstimator->estimate($prompt, $size, $quality, $referenceImageCount, $pricingTable, $rates);
		$userId = $request->user()->id;
		$uuid = (string) Str::uuid();
		$estimateRates = $rates->toPixelforge();

		$generation = Generation::create([
			'uuid' => $uuid,
			'user_id' => $userId,
			'status' => GenerationStatus::Submitting,
			'prompt' => $prompt,
			'size' => $size,
			'quality' => $quality,
			'reference_images' => $referenceImages,
			'estimated_user_price_nanodollars' => $estimate->expectedUserPrice->amount,
			'maximum_user_price_nanodollars' => $estimate->maximumUserPrice->amount,
			'estimate_rates' => $estimateRates,
		]);

		$generationId = $generation->id;
		SubmitGeneration::dispatch($generationId);

		return redirect()->route('generations.index');
	}

	public function index(Request $request): Response
	{
		$user = $request->user();

		$generations = Generation::query()
			->where('user_id', $user->id)
			->latest('id')
			->limit(self::HISTORY_PAGE_SIZE)
			->get();

		$generationsForHistory = $generations->map(fn (Generation $generation) => GenerationPresenter::forHistory($generation));

		return Inertia::render('Generations/Index', [
			'generations' => $generationsForHistory,
		]);
	}

	/**
	 * @return array{0: PricingTable, 1: TokenRates}
	 */
	private function currentPricing(): array
	{
		$pricing = $this->pixelforge->pricing();
		$tokens = $pricing['tokens'];
		$rates = $pricing['rates'];

		return [PricingTable::fromPixelforge($tokens), TokenRates::fromPixelforge($rates)];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function presentEstimate(CostEstimate $estimate): array
	{
		$expectedUsage = $estimate->expectedUsage;
		$maximumUsage = $estimate->maximumUsage;

		return [
			'expected' => GenerationPresenter::money($estimate->expectedUserPrice),
			'maximum' => GenerationPresenter::money($estimate->maximumUserPrice),
			'tokens' => [
				'input_text' => ['expected' => $expectedUsage->inputTextTokens, 'maximum' => $maximumUsage->inputTextTokens],
				'input_image' => $expectedUsage->inputImageTokens,
				'output' => $expectedUsage->outputTokens,
				'reasoning' => ['expected' => $expectedUsage->reasoningTokens, 'maximum' => $maximumUsage->reasoningTokens],
			],
		];
	}
}
