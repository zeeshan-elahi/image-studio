<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
	/**
	 * Money moving in or out of a user's credit. A generation charge is negative and carries the
	 * provider cost behind it; the unique generation_id means a generation can be charged once only.
	 * Credit purchases (a stretch goal) are positive rows with no generation.
	 */
	public function up(): void
	{
		Schema::create('ledger_entries', function (Blueprint $table) {
			$table->id();
			$table->foreignId('user_id')->constrained()->restrictOnDelete();
			$table->foreignId('generation_id')->nullable()->unique()->constrained()->restrictOnDelete();
			$table->string('type');
			$table->bigInteger('amount_nanodollars');
			$table->unsignedBigInteger('provider_cost_nanodollars')->nullable();
			$table->timestamp('occurred_at')->index();
			$table->timestamps();
		});
	}

	public function down(): void
	{
		Schema::dropIfExists('ledger_entries');
	}
};
