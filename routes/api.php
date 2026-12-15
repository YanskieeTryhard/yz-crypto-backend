<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\KaryawanController;
use App\Http\Controllers\Api\MarketController;
use App\Http\Controllers\Api\PortfolioController;
use App\Http\Controllers\Api\TradeController;
use App\Http\Controllers\Api\TransactionReportController;
use App\Http\Controllers\Api\WalletController;
use App\Http\Controllers\Api\WatchlistController;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
Route::post('/reset-password', [AuthController::class, 'resetPassword']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/profile', [AuthController::class, 'profile']);

    Route::post('/wallet/topup', [WalletController::class, 'topup']);

    Route::post('/trade/buy', [TradeController::class, 'buy']);
    Route::post('/trade/sell', [TradeController::class, 'sell']);
    Route::get('/portfolio', [PortfolioController::class, 'index']);
    Route::get('/transactions/export-pdf', [TransactionReportController::class, 'exportPdf']);
    Route::get('/transactions/preview-pdf', [TransactionReportController::class, 'previewPdf']);

    Route::get('/watchlist', [WatchlistController::class, 'index']);
    Route::post('/watchlist', [WatchlistController::class, 'store']);
    Route::delete('/watchlist/{coin_symbol}', [WatchlistController::class, 'destroy']);

    Route::middleware('admin')->prefix('admin')->group(function () {
        Route::get('/dashboard', [AdminController::class, 'dashboard']);
        Route::get('/users', [AdminController::class, 'users']);
        Route::get('/audit-logs', [AdminController::class, 'auditLogs']);
    });
});

Route::get('/market', [MarketController::class, 'index']);

Route::apiResource('karyawan', KaryawanController::class);