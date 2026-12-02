<?php

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;

test('an unfaked HTTP request is blocked', function () {
	Http::get('https://unfaked.example.test');
})->throws(StrayRequestException::class);

test('tests use test-only Pixelforge settings', function () {
	expect(config('services.pixelforge.base_url'))->toBe('https://pixelforge.promptedit.dev/v1')
		->and(config('services.pixelforge.api_key'))->toBe('pf_test_key')
		->and(config('services.pixelforge.webhook_secret'))->toBe('whsec_test_only');
});

test('tests run against an in-memory database', function () {
	expect(config('database.default'))->toBe('sqlite')
		->and(config('database.connections.sqlite.database'))->toBe(':memory:');
});
