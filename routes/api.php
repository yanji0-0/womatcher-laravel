<?php

use App\Http\Controllers\Api\ExtractionController;
use App\Http\Controllers\Api\MatchedWorkOrdersExportController;
use App\Http\Controllers\Api\MatchingController;
use App\Http\Middleware\ProcessingDiagnostics;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'active', 'throttle:work-order-processing'])->group(function (): void {
    Route::post('/extract', ExtractionController::class)->name('extractions.store');
    Route::post('/matches/export/xlsx', MatchedWorkOrdersExportController::class)
        ->name('matches.export.xlsx');
    Route::post('/match', MatchingController::class)
        ->middleware(ProcessingDiagnostics::class)
        ->name('matches.store');
});
