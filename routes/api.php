<?php

use App\Http\Controllers\Api\ProductAiController;
use App\Http\Controllers\Api\ProductImageController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\SettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/settings', [SettingsController::class, 'show']);
Route::put('/settings', [SettingsController::class, 'update']);

Route::post('/search', [SearchController::class, 'search'])->middleware('throttle:30,1');

Route::get('/products/{product}/images', [ProductImageController::class, 'show']);
Route::post('/products/{product}/images/process', [ProductImageController::class, 'process'])->middleware('throttle:10,1');

Route::post('/products/{product}/verify-images', [ProductAiController::class, 'verifyImages'])->middleware('throttle:10,1');
Route::post('/products/{product}/generate-text', [ProductAiController::class, 'generateText'])->middleware('throttle:10,1');
