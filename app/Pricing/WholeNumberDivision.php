<?php

namespace App\Pricing;

use InvalidArgumentException;

/**
 * Integer division for money, where a remainder must never be dropped silently.
 */
final class WholeNumberDivision
{
	/**
	 * Divides a non-negative numerator and rounds any remainder up to the next whole number.
	 */
	public static function roundingUp(int $numerator, int $denominator): int
	{
		if ($numerator < 0 || $denominator <= 0) {
			throw new InvalidArgumentException('Rounding-up division needs a non-negative numerator and a positive denominator.');
		}

		$quotient = intdiv($numerator, $denominator);
		$hasRemainder = ($numerator % $denominator !== 0) ? true : false;

		if ($hasRemainder) {
			return $quotient + 1;
		}

		return $quotient;
	}
}
