<?php

use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\ProductAiController;
use App\Http\Controllers\Api\ProductImageController;
use App\Http\Controllers\Api\ProductReviewController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\SettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/settings', [SettingsController::class, 'show']);
Route::put('/settings', [SettingsController::class, 'update']);

Route::post('/search', [SearchController::class, 'search'])->middleware('throttle:30,1');

Route::get('/imports', [ImportController::class, 'index']);
Route::post('/imports', [ImportController::class, 'store'])->middleware('throttle:20,1');
Route::get('/imports/{batch}', [ImportController::class, 'show']);
Route::put('/imports/{batch}', [ImportController::class, 'update']);
Route::post('/imports/{batch}/start', [ImportController::class, 'start'])->middleware('throttle:10,1');
Route::post('/imports/{batch}/pause', [ImportController::class, 'pause']);
Route::post('/imports/{batch}/resume', [ImportController::class, 'resume'])->middleware('throttle:10,1');

Route::get('/products', [ProductReviewController::class, 'index']);
Route::get('/products/{product}', [ProductReviewController::class, 'show']);
Route::put('/products/{product}', [ProductReviewController::class, 'update']);
Route::post('/products/{product}/approve', [ProductReviewController::class, 'approve']);
Route::post('/products/{product}/unapprove', [ProductReviewController::class, 'unapprove']);

Route::get('/products/{product}/images', [ProductImageController::class, 'show']);
Route::post('/products/{product}/images/process', [ProductImageController::class, 'process'])->middleware('throttle:10,1');
Route::post('/products/{product}/images/upload', [ProductImageController::class, 'upload'])->middleware('throttle:20,1');
Route::post('/products/{product}/images/reorder', [ProductImageController::class, 'reorder']);
Route::post('/products/{product}/images/{image}/main', [ProductImageController::class, 'setMain']);
Route::delete('/products/{product}/images/{image}', [ProductImageController::class, 'destroy']);

Route::post('/products/{product}/verify-images', [ProductAiController::class, 'verifyImages'])->middleware('throttle:10,1');
Route::post('/products/{product}/generate-text', [ProductAiController::class, 'generateText'])->middleware('throttle:10,1');
