<?php

use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeRejectedRequest;
use Illuminate\Support\Facades\Http;

it('caches pricing so every estimate does not call Pixelforge', function () {
	$fixturePath = __DIR__.'/../../Fixtures/pixelforge/pricing.json';
	$fixtureContents = file_get_contents($fixturePath);
	$pricing = json_decode($fixtureContents, true, flags: JSON_THROW_ON_ERROR);
	Http::fake(['https://pixelforge.promptedit.dev/v1/pricing' => Http::response($pricing)]);

	$client = app(PixelforgeClient::class);
	$client->pricing();
	$secondRead = $client->pricing();

	Http::assertSentCount(1);
	expect($secondRead['rates']['output_tokens'])->toBe('40.00');
});

it('turns an invalid API key into a rejection, not a retry', function () {
	$errorBody = ['error' => ['type' => 'authentication_error', 'code' => 'invalid_api_key', 'message' => 'Invalid API key.']];
	Http::fake(['https://pixelforge.promptedit.dev/v1/generations/*' => Http::response($errorBody, 401)]);

	app(PixelforgeClient::class)->getGeneration('gen_123');
})->throws(PixelforgeRejectedRequest::class, 'Invalid API key.');
