<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
	/**
	 * unconfirmed_since: set while a create request may have reached Pixelforge without us learning
	 * the result. limit_waits counts waits on a rate or concurrency limit, which are kept apart from
	 * submission_attempts. accepted_at is when we first learned Pixelforge has the generation.
	 * review_logged_at stops a stuck generation being logged every minute. The user_id indexes are
	 * needed because Postgres does not index foreign keys by itself.
	 */
	public function up(): void
	{
		Schema::table('generations', function (Blueprint $table) {
			$table->timestamp('unconfirmed_since')->nullable();
			$table->unsignedInteger('limit_waits')->default(0);
			$table->timestamp('accepted_at')->nullable();
			$table->timestamp('review_logged_at')->nullable();
			$table->index(['user_id', 'id']);
		});

		Schema::table('ledger_entries', function (Blueprint $table) {
			$table->index('user_id');
		});
	}

	public function down(): void
	{
		Schema::table('generations', function (Blueprint $table) {
			$table->dropIndex(['user_id', 'id']);
			$table->dropColumn(['unconfirmed_since', 'limit_waits', 'accepted_at', 'review_logged_at']);
		});

		Schema::table('ledger_entries', function (Blueprint $table) {
			$table->dropIndex(['user_id']);
		});
	}
};
