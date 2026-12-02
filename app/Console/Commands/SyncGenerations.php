<?php

namespace App\Console\Commands;

use App\Generations\StaleGenerationSync;
use Illuminate\Console\Command;

/**
 * Runs the polling fallback once. Scheduled every minute in routes/console.php.
 */
class SyncGenerations extends Command
{
	protected $signature = 'generations:sync';

	protected $description = 'Poll Pixelforge for generations we have not heard about, and re-queue lost submissions';

	public function handle(StaleGenerationSync $sync): int
	{
		$result = $sync->run();
		$polledCount = $result['polled'];
		$resubmittedCount = $result['resubmitted'];

		$this->info("Polled {$polledCount} generation(s); re-queued {$resubmittedCount} submission(s).");

		return self::SUCCESS;
	}
}
