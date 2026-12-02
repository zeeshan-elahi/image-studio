<?php

namespace App\Pixelforge;

/**
 * Checks the Pixelforge-Signature header on a webhook request.
 *
 * The header is "t=<unix timestamp>,v1=<signature>", where the signature is the hex HMAC-SHA256
 * of "<timestamp>.<raw request body>" keyed with the API key's signing secret. The timestamp is
 * part of what is signed, so rejecting old timestamps stops a captured request being replayed.
 */
final class WebhookSignature
{
	/**
	 * How far the signed timestamp may be from our clock, in seconds, in either direction.
	 */
	public const TOLERANCE_SECONDS = 300;

	public function __construct(private string $signingSecret) {}

	public function isValid(string $rawBody, ?string $signatureHeader, int $currentUnixTime): bool
	{
		$parts = $this->headerParts($signatureHeader);
		$timestampValue = $parts['t'][0] ?? '';
		$signatures = $parts['v1'] ?? [];
		$hasRequiredParts = (ctype_digit($timestampValue) && count($signatures) > 0) ? true : false;

		if (! $hasRequiredParts) {
			return false;
		}

		$timestamp = (int) $timestampValue;
		$secondsApart = abs($currentUnixTime - $timestamp);
		$isFresh = ($secondsApart <= self::TOLERANCE_SECONDS) ? true : false;

		if (! $isFresh) {
			return false;
		}

		$signedContent = $timestamp.'.'.$rawBody;
		$expectedSignature = hash_hmac('sha256', $signedContent, $this->signingSecret);

		// Compare against every v1 value in constant time, so a secret rotation that sends two
		// signatures still verifies and the comparison leaks nothing through timing.
		foreach ($signatures as $signature) {
			$isMatch = hash_equals($expectedSignature, $signature);

			if ($isMatch) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Splits "t=123,v1=abc" into ['t' => ['123'], 'v1' => ['abc']].
	 *
	 * @return array<string, array<int, string>>
	 */
	private function headerParts(?string $signatureHeader): array
	{
		$parts = [];
		$pairs = explode(',', (string) $signatureHeader);

		foreach ($pairs as $pair) {
			$keyAndValue = explode('=', $pair, 2);
			$hasValue = (count($keyAndValue) === 2) ? true : false;

			if (! $hasValue) {
				continue;
			}

			$key = trim($keyAndValue[0]);
			$value = trim($keyAndValue[1]);
			$parts[$key][] = $value;
		}

		return $parts;
	}
}
