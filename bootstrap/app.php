<?php

use App\Http\Controllers\PixelforgeWebhookController;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
	->withRouting(
		web: __DIR__.'/../routes/web.php',
		commands: __DIR__.'/../routes/console.php',
		health: '/up',
		then: function () {
			// Outside the web group: Pixelforge has no session or CSRF token, and signs each request instead.
			Route::post('/webhooks/pixelforge', PixelforgeWebhookController::class)->name('webhooks.pixelforge');
		},
	)
	->withMiddleware(function (Middleware $middleware): void {
		$middleware->web(append: [
			\App\Http\Middleware\HandleInertiaRequests::class,
			\Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
		]);

		// The deployed app sits behind the host's proxy, which ends HTTPS, so its forwarded scheme,
		// port and client address are trusted. The forwarded host is left out on purpose: password
		// reset links are built from the host, and a client could send its own.
		$middleware->trustProxies(
			at: '*',
			headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
		);
	})
	->withExceptions(function (Exceptions $exceptions): void {
		$exceptions->shouldRenderJsonWhen(
			fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
		);
	})->create();
