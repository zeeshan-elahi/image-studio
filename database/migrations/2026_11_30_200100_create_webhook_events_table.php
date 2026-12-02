<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
	/**
	 * Every Pixelforge webhook event we accepted. Pixelforge delivers at least once, so the unique
	 * event_id is what stops a repeated delivery from being acted on twice.
	 */
	public function up(): void
	{
		Schema::create('webhook_events', function (Blueprint $table) {
			$table->id();
			$table->string('event_id')->unique();
			$table->string('event_type');
			$table->string('provider_generation_id')->nullable()->index();
			$table->unsignedInteger('delivery_attempt')->nullable();
			$table->json('payload');
			$table->timestamp('processed_at')->nullable();
			$table->timestamps();
		});
	}

	public function down(): void
	{
		Schema::dropIfExists('webhook_events');
	}
};
