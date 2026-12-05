<?php

use App\Http\Controllers\AdminReportController;
use App\Http\Controllers\CreditController;
use App\Http\Controllers\GenerationController;
use App\Http\Controllers\PixelforgeWebhookController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/generate');

Route::middleware('auth')->group(function () {
    Route::redirect('/dashboard', '/generate')->name('dashboard');

    Route::get('/generations', [GenerationController::class, 'index'])->name('generations.index');
    Route::get('/generate', [GenerationController::class, 'create'])->name('generations.create');
    Route::get('/generations/estimate', [GenerationController::class, 'estimate'])->name('generations.estimate');
    Route::post('/generations', [GenerationController::class, 'store'])->name('generations.store');

    Route::post('/credits', [CreditController::class, 'store'])->name('credits.store');

    Route::get('/admin/report', AdminReportController::class)->middleware('can:viewAdminReport')->name('admin.report');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::post('/webhooks/pixelforge', PixelforgeWebhookController::class)->name('webhooks.pixelforge');

require __DIR__.'/auth.php';
