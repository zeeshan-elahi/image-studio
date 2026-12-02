<?php

namespace App\Pixelforge;

use RuntimeException;

/**
 * A request got no usable answer, and can be retried after the given number of seconds. Some of
 * these prove that the request created nothing (a limit, a documented overload); the others (a
 * network failure, any other server error, an unreadable response) leave that unknown.
 */
final class PixelforgeTemporarilyUnavailable extends RuntimeException
{
	/**
	 * @param  int|null  $httpStatus  Null when no response arrived.
	 */
	public function __construct(
		public readonly string $errorCode,
		string $message,
		public readonly int $retryAfterSeconds,
		public readonly ?int $httpStatus = null,
	) {
		parent::__construct($message);
	}

	/**
	 * A rate or concurrency limit. The docs say rejected requests create nothing.
	 */
	public function isLimit(): bool
	{
		return $this->httpStatus === 429;
	}

	/**
	 * True when Pixelforge may have created the generation before the request failed.
	 */
	public function isOutcomeUnknown(): bool
	{
		$isDocumentedOverload = ($this->httpStatus === 503 && $this->errorCode === 'overloaded') ? true : false;

		return ! $this->isLimit() && ! $isDocumentedOverload;
	}
}
