<?php

namespace App\Pricing;

use InvalidArgumentException;

/**
 * An exact, non-negative amount of US dollars stored as a whole number of nanodollars
 * ($1 = 1,000,000,000 nanodollars). Pixelforge reports money as decimal strings with nine
 * decimal places, so one nanodollar is its smallest unit and no amount ever goes through a float.
 */
final readonly class Nanodollars
{
	public const PER_DOLLAR = 1_000_000_000;

	private const DECIMAL_PLACES = 9;

	public function __construct(public int $amount)
	{
		if ($amount < 0) {
			throw new InvalidArgumentException('A money amount cannot be negative.');
		}
	}

	public static function zero(): self
	{
		return new self(0);
	}

	/**
	 * Parses an exact decimal dollar string such as "0.046125000" or "12.50".
	 * More than nine decimal places would lose precision, so they are rejected rather than rounded.
	 */
	public static function fromDecimalString(string $dollars): self
	{
		$isValidAmount = (preg_match('/^(\d+)(?:\.(\d{1,9}))?$/', $dollars, $matches) === 1) ? true : false;

		if (! $isValidAmount) {
			throw new InvalidArgumentException("Not an exact dollar amount with at most nine decimals: \"{$dollars}\".");
		}

		$wholeDollarDigits = $matches[1];
		$fractionDigits = $matches[2] ?? '';
		$paddedFractionDigits = str_pad($fractionDigits, self::DECIMAL_PLACES, '0');

		$wholeDollars = (int) $wholeDollarDigits;
		$wholeDollarsInNanodollars = $wholeDollars * self::PER_DOLLAR;
		$fractionInNanodollars = (int) $paddedFractionDigits;

		return new self($wholeDollarsInNanodollars + $fractionInNanodollars);
	}

	/**
	 * The amount in Pixelforge's format: whole dollars and exactly nine decimal places.
	 */
	public function toDecimalString(): string
	{
		$wholeDollars = intdiv($this->amount, self::PER_DOLLAR);
		$remainingNanodollars = $this->amount % self::PER_DOLLAR;

		return sprintf('%d.%09d', $wholeDollars, $remainingNanodollars);
	}

	/**
	 * The amount rounded half up to the given number of decimal places, for showing to people.
	 * Display only: stored and compared amounts always use the exact nanodollar value.
	 */
	public function toDisplayString(int $decimalPlaces = 6): string
	{
		$droppedDigits = self::DECIMAL_PLACES - $decimalPlaces;
		$displayUnit = 10 ** $droppedDigits;
		$halfDisplayUnit = intdiv($displayUnit, 2);
		$roundedAmount = $this->amount + $halfDisplayUnit;
		$displayUnits = intdiv($roundedAmount, $displayUnit);
		$unitsPerDollar = 10 ** $decimalPlaces;
		$wholeDollars = intdiv($displayUnits, $unitsPerDollar);
		$fraction = $displayUnits % $unitsPerDollar;
		$fractionDigits = str_pad((string) $fraction, $decimalPlaces, '0', STR_PAD_LEFT);

		return '$'.$wholeDollars.'.'.$fractionDigits;
	}

	public function plus(self $other): self
	{
		return new self($this->amount + $other->amount);
	}

	public function equals(self $other): bool
	{
		return $this->amount === $other->amount;
	}
}
