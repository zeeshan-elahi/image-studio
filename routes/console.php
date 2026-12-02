<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
	$this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The polling fallback for missed webhooks and lost submission jobs. withoutOverlapping stops a slow
// run (Pixelforge rate limiting us) from starting a second one on top of it. The lock expires after
// 10 minutes, so a run that is killed can't block the fallback for Laravel's default of 24 hours.
//
// Scheduled as a callback, not with Schedule::command: that starts a process whose output is thrown
// away, and the container logs to stderr, so the sync's warnings would be lost. The name must be
// set before withoutOverlapping, which builds the lock from it.
Schedule::call(fn () => Artisan::call('generations:sync'))
	->name('generations:sync')
	->everyMinute()
	->withoutOverlapping(10);
