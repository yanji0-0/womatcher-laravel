<?php

use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'work-order-matcher')->name('work-order-matcher');
Route::get('/health', HealthController::class)->name('health');
