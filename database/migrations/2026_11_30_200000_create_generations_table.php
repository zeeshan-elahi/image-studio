<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
	/**
	 * One row per image a user asks for. The row is created before Pixelforge is called, so a
	 * webhook that arrives before the create request returns can still be matched by uuid.
	 * All money is stored as whole nanodollars ($1 = 1,000,000,000).
	 */
	public function up(): void
	{
		Schema::create('generations', function (Blueprint $table) {
			$table->id();
			$table->uuid('uuid')->unique();
			$table->foreignId('user_id')->constrained()->restrictOnDelete();
			$table->string('provider_generation_id')->nullable()->unique();
			$table->string('status')->index();

			$table->text('prompt');
			$table->string('size');
			$table->string('quality');
			$table->json('reference_images');

			$table->unsignedBigInteger('estimated_user_price_nanodollars');
			$table->unsignedBigInteger('maximum_user_price_nanodollars');
			$table->json('estimate_rates');

			$table->json('billing_rates')->nullable();
			$table->json('usage')->nullable();
			$table->unsignedBigInteger('provider_cost_nanodollars')->nullable();
			$table->unsignedBigInteger('user_price_nanodollars')->nullable();

			$table->text('image_url')->nullable();
			$table->timestamp('image_url_expires_at')->nullable();
			$table->string('error_code')->nullable();
			$table->text('error_message')->nullable();

			$table->unsignedInteger('submission_attempts')->default(0);
			$table->timestamp('provider_created_at')->nullable();
			$table->timestamp('started_at')->nullable();
			$table->timestamp('completed_at')->nullable()->index();
			$table->timestamp('last_synced_at')->nullable();
			$table->timestamps();
		});
	}

	public function down(): void
	{
		Schema::dropIfExists('generations');
	}
};
