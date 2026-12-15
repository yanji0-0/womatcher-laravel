<?php

use App\Http\Controllers\AcceptanceDatasetController;
use App\Http\Controllers\AcceptanceExportController;
use App\Http\Controllers\AcceptanceMappingController;
use App\Http\Controllers\AcceptanceMatchController;
use App\Http\Controllers\AcceptanceWorkbookController;
use App\Http\Controllers\AcceptanceWorkspaceController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:login')
        ->name('login.store');
});

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

Route::middleware(['auth', 'active'])->group(function (): void {
    Route::view('/', 'work-order-matcher')->name('work-order-matcher');
    Route::view('/work-order-matcher', 'work-order-matcher')->name('work-order-matcher.index');
    Route::view('/dashboard', 'dashboard')->name('dashboard');
    Route::view('/acceptance-matcher', 'acceptance-matcher')->name('acceptance-matcher');
    Route::middleware('throttle:acceptance-processing')->group(function (): void {
        Route::get('/acceptance-matcher/workspace', AcceptanceWorkspaceController::class)->name('acceptance.workspace.show');
        Route::post('/acceptance-matcher/workbooks', [AcceptanceWorkbookController::class, 'store'])->name('acceptance.workbooks.store');
        Route::post('/acceptance-matcher/workbooks/{workbook}/inspect', [AcceptanceWorkbookController::class, 'inspect'])->name('acceptance.workbooks.inspect');
        Route::delete('/acceptance-matcher/workbooks/{workbook}', [AcceptanceWorkbookController::class, 'destroy'])->name('acceptance.workbooks.destroy');
        Route::delete('/acceptance-matcher/workbooks', [AcceptanceWorkbookController::class, 'reset'])->name('acceptance.workbooks.reset');
        Route::post('/acceptance-matcher/mapping/validate', AcceptanceMappingController::class)->name('acceptance.mapping.validate');
        Route::post('/acceptance-matcher/datasets', [AcceptanceDatasetController::class, 'store'])->name('acceptance.datasets.store');
        Route::get('/acceptance-matcher/datasets/{dataset}/records', [AcceptanceDatasetController::class, 'index'])->name('acceptance.datasets.records');
        Route::get('/acceptance-matcher/datasets/{dataset}/records/{record}', [AcceptanceDatasetController::class, 'show'])->name('acceptance.datasets.records.show');
        Route::delete('/acceptance-matcher/datasets/{dataset}', [AcceptanceDatasetController::class, 'destroy'])->name('acceptance.datasets.destroy');
        Route::post('/acceptance-matcher/datasets/{dataset}/match', [AcceptanceMatchController::class, 'store'])->name('acceptance.matches.store');
        Route::get('/acceptance-matcher/datasets/{dataset}/matches', [AcceptanceMatchController::class, 'index'])->name('acceptance.matches.index');
        Route::get('/acceptance-matcher/datasets/{dataset}/matches/{result}', [AcceptanceMatchController::class, 'show'])->name('acceptance.matches.show');
        Route::get('/acceptance-matcher/datasets/{dataset}/matches/{result}/candidates', [AcceptanceMatchController::class, 'candidates'])->name('acceptance.matches.candidates');
        Route::post('/acceptance-matcher/datasets/{dataset}/matches/{result}/confirm', [AcceptanceMatchController::class, 'confirm'])->name('acceptance.matches.confirm');
        Route::get('/acceptance-matcher/datasets/{dataset}/matches/{result}/history', [AcceptanceMatchController::class, 'history'])->name('acceptance.matches.history');
        Route::get('/acceptance-matcher/datasets/{dataset}/export', AcceptanceExportController::class)->name('acceptance.export.xlsx');
    });
});

Route::middleware(['auth', 'active', 'admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function (): void {
        Route::get('/', DashboardController::class)->name('dashboard');
        Route::resource('users', UserController::class)->only(['index', 'create', 'store', 'edit', 'update']);
    });

Route::get('/health', HealthController::class)->name('health');
