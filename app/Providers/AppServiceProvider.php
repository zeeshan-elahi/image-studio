<?php

namespace App\Providers;

use App\Pixelforge\PixelforgeClient;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
	/**
	 * Register any application services.
	 */
	public function register(): void
	{
		$this->app->singleton(PixelforgeClient::class, function () {
			$baseUrl = config('services.pixelforge.base_url');
			$apiKey = config('services.pixelforge.api_key');

			return new PixelforgeClient($baseUrl, $apiKey);
		});
	}

	/**
	 * Bootstrap any application services.
	 */
	public function boot(): void
	{
		Vite::prefetch(concurrency: 3);
	}
}
