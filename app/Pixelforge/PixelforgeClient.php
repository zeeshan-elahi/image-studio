<?php

namespace App\Pixelforge;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The calls we make to Pixelforge. Every failure is turned into one of two exceptions: a
 * temporary one (retry after Retry-After) or a rejection (don't retry).
 */
class PixelforgeClient
{
	private const PRICING_CACHE_KEY = 'pixelforge.pricing';

	private const PRICING_CACHE_SECONDS = 60;

	/**
	 * Used when Pixelforge sends no Retry-After header with a temporary error.
	 */
	private const DEFAULT_RETRY_AFTER_SECONDS = 5;

	/**
	 * Error codes that come with a 429 or 503 but won't clear by waiting a few seconds.
	 */
	private const NON_RETRYABLE_LIMIT_CODES = ['daily_limit_exceeded'];

	public function __construct(
		private string $baseUrl,
		private ?string $apiKey,
	) {}

	/**
	 * Asks Pixelforge to create a generation. The idempotency key makes a retry of the same
	 * request return the same generation instead of creating (and billing) a second one.
	 *
	 * @param  array<string, mixed>  $parameters
	 * @return array<string, mixed> The generation object Pixelforge returned.
	 */
	public function createGeneration(string $idempotencyKey, array $parameters): array
	{
		$request = $this->authenticatedRequest()->withHeaders(['Idempotency-Key' => $idempotencyKey]);
		$response = $this->send(fn () => $request->post('/generations', $parameters));

		return $this->jsonObjectFrom($response);
	}

	/**
	 * @return array<string, mixed> The generation object as it is now.
	 */
	public function getGeneration(string $providerGenerationId): array
	{
		$request = $this->authenticatedRequest();
		$path = '/generations/'.rawurlencode($providerGenerationId);
		$response = $this->send(fn () => $request->get($path));

		return $this->jsonObjectFrom($response);
	}

	/**
	 * Current rates and token tables. Public and unauthenticated; cached briefly because every
	 * estimate on the generate page needs it.
	 *
	 * @return array<string, mixed>
	 */
	public function pricing(): array
	{
		return Cache::remember(self::PRICING_CACHE_KEY, self::PRICING_CACHE_SECONDS, function () {
			$request = $this->baseRequest();
			$response = $this->send(fn () => $request->get('/pricing'));

			return $this->jsonObjectFrom($response);
		});
	}

	private function baseRequest(): PendingRequest
	{
		return Http::baseUrl($this->baseUrl)
			->acceptJson()
			->asJson()
			->connectTimeout(5)
			->timeout(15);
	}

	private function authenticatedRequest(): PendingRequest
	{
		$apiKey = (string) $this->apiKey;

		return $this->baseRequest()->withToken($apiKey);
	}

	/**
	 * Runs a request and turns any failure into one of our two exceptions.
	 *
	 * @param  callable(): Response  $sendRequest
	 */
	private function send(callable $sendRequest): Response
	{
		try {
			$response = $sendRequest();
		} catch (ConnectionException $exception) {
			// The transport's own message names internal URLs, so it is logged and not shown.
			Log::warning('Could not reach Pixelforge.', ['error' => $exception->getMessage()]);

			throw new PixelforgeTemporarilyUnavailable('connection_failed', 'Could not reach Pixelforge.', self::DEFAULT_RETRY_AFTER_SECONDS);
		}

		if ($response->successful()) {
			return $response;
		}

		$this->throwFor($response);
	}

	private function throwFor(Response $response): never
	{
		$httpStatus = $response->status();
		$errorCode = (string) $response->json('error.code', 'http_'.$httpStatus);
		$message = (string) $response->json('error.message', 'Pixelforge returned HTTP '.$httpStatus.'.');

		$isLimitOrOverload = ($httpStatus === 429 || $httpStatus === 503) ? true : false;
		$isServerError = ($httpStatus >= 500) ? true : false;
		$isNonRetryableLimit = (in_array($errorCode, self::NON_RETRYABLE_LIMIT_CODES, true)) ? true : false;
		$isTemporary = (($isLimitOrOverload || $isServerError) && ! $isNonRetryableLimit) ? true : false;

		if ($isTemporary) {
			$retryAfterHeader = $response->header('Retry-After');
			$retryAfterSeconds = (ctype_digit($retryAfterHeader)) ? (int) $retryAfterHeader : self::DEFAULT_RETRY_AFTER_SECONDS;

			throw new PixelforgeTemporarilyUnavailable($errorCode, $message, $retryAfterSeconds, $httpStatus);
		}

		throw new PixelforgeRejectedRequest($errorCode, $message, $httpStatus);
	}

	/**
	 * A successful response we can't read is no answer at all: it may still have created something.
	 *
	 * @return array<string, mixed>
	 */
	private function jsonObjectFrom(Response $response): array
	{
		$body = $response->json();

		if (! is_array($body)) {
			$httpStatus = $response->status();

			throw new PixelforgeTemporarilyUnavailable('invalid_response', 'Pixelforge sent a response we could not read.', self::DEFAULT_RETRY_AFTER_SECONDS, $httpStatus);
		}

		return $body;
	}
}
