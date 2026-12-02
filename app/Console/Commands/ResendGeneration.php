<?php

namespace App\Console\Commands;

use App\Generations\Generation;
use App\Generations\GenerationStatus;
use App\Generations\SubmitGeneration;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Lets an operator send an unaccepted generation again after automatic sending has stopped.
 */
class ResendGeneration extends Command
{
	protected $signature = 'generations:resend {id : The id of a generation still being submitted}';

	protected $description = 'Send an unconfirmed generation to Pixelforge again, with the same idempotency key';

	public function handle(): int
	{
		$idArgument = (string) $this->argument('id');

		// A cast would read "12abc" as 12 and offer to resend a different row.
		if (! ctype_digit($idArgument)) {
			$this->error('The id must be a whole number.');

			return self::FAILURE;
		}

		$generationId = (int) $idArgument;
		$generation = Generation::find($generationId);
		$isResendable = ($generation !== null && $generation->status === GenerationStatus::Submitting) ? true : false;

		if (! $isResendable) {
			$this->error('Only a generation that is still being submitted can be resent.');

			return self::FAILURE;
		}

		$this->describe($generation);
		$this->warn('If Pixelforge never received this request, resending creates it now, and the user is charged at current rates, which may be more than the estimate they saw.');

		if (! $this->confirm('Resend it?')) {
			return self::FAILURE;
		}

		// A fresh set of retries, and a new log entry if it stays stuck. unconfirmed_since is kept:
		// the earlier doubt still stands.
		$generation->update(['submission_attempts' => 0, 'limit_waits' => 0, 'review_logged_at' => null]);

		SubmitGeneration::dispatch($generationId, true);
		$this->info('Resend requested.');
		$this->line('Nothing new is queued while another job for this generation holds its lock (for up to an hour), and an automatic job will not send a request this old. If the generation does not change, run this again later.');

		return self::SUCCESS;
	}

	/**
	 * Shows which row is about to be resent, since resending can charge its user.
	 */
	private function describe(Generation $generation): void
	{
		// The prompt is user input: strip control characters and console formatting tags.
		$singleLinePrompt = (string) preg_replace('/[[:cntrl:]]+/', ' ', $generation->prompt);
		$promptPreview = OutputFormatter::escape(Str::limit($singleLinePrompt, 60));
		$outcome = ($generation->unconfirmed_since !== null) ? 'unconfirmed (Pixelforge may already have it)' : 'no unconfirmed request recorded';

		$this->line("User ID: {$generation->user_id}");
		$this->line("Asked for: {$generation->created_at->diffForHumans()}");
		$this->line("Prompt: {$promptPreview}");
		$this->line("Outcome: {$outcome}");
	}
}
