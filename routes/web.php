<?php

use App\Http\Controllers\GenerationController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

// The app is the generate page; guests are sent to log in by the auth middleware.
Route::redirect('/', '/generate');

// Breeze sends people here after logging in or registering.
Route::get('/dashboard', function () {
	return redirect()->route('generations.create');
})->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
	Route::get('/generate', [GenerationController::class, 'create'])->name('generations.create');
	Route::get('/generations/estimate', [GenerationController::class, 'estimate'])->name('generations.estimate');
	Route::post('/generations', [GenerationController::class, 'store'])->name('generations.store');
	Route::get('/generations', [GenerationController::class, 'index'])->name('generations.index');

	Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
	Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
});

require __DIR__.'/auth.php';
