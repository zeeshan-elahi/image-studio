<?php

namespace App\Generations;

/**
 * Where a generation is in its life. "submitting" is ours (the row exists, Pixelforge has not
 * accepted it yet); the rest mirror Pixelforge. Status only ever moves to a higher rank, and
 * succeeded and failed are final.
 */
enum GenerationStatus: string
{
	case Submitting = 'submitting';
	case Queued = 'queued';
	case Processing = 'processing';
	case Succeeded = 'succeeded';
	case Failed = 'failed';

	public function rank(): int
	{
		return match ($this) {
			self::Submitting => 0,
			self::Queued => 1,
			self::Processing => 2,
			self::Succeeded, self::Failed => 3,
		};
	}

	public function isFinal(): bool
	{
		return $this->rank() === 3;
	}

	/**
	 * Whether moving from this status to the given one is a step forward.
	 */
	public function canMoveTo(self $next): bool
	{
		if ($this->isFinal()) {
			return false;
		}

		return $next->rank() > $this->rank();
	}
}
