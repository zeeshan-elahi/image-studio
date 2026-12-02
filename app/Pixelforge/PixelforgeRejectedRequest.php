<?php

namespace App\Pixelforge;

use RuntimeException;

/**
 * Pixelforge refused a request in a way that retrying won't change (an invalid parameter, a
 * blocked prompt, a bad API key, the daily quota). This request created nothing; it does not
 * always say what an earlier attempt did.
 */
final class PixelforgeRejectedRequest extends RuntimeException
{
	public function __construct(
		public readonly string $errorCode,
		string $message,
		public readonly int $httpStatus,
	) {
		parent::__construct($message);
	}
}
