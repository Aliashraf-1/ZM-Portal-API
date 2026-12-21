<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminTrainingController;
use App\Http\Controllers\Api\ApplicationController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ProgressController;
use App\Http\Controllers\Api\TrainingController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function (): void {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:8,1');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
    });
});

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/training/courses', [TrainingController::class, 'index']);
    Route::get('/training/courses/{slug}', [TrainingController::class, 'show']);
    Route::get('/training/progress', [ProgressController::class, 'index']);
    Route::post('/training/progress/heartbeat', [ProgressController::class, 'heartbeat'])->middleware('throttle:120,1');

    Route::post('/applications', [ApplicationController::class, 'store']);
    Route::get('/applications/{application}/quiz', [ApplicationController::class, 'quiz']);
    Route::post('/applications/{application}/quiz/submit', [ApplicationController::class, 'submitTest']);

    Route::prefix('admin')->middleware('admin')->group(function (): void {
        Route::get('/dashboard', [AdminController::class, 'dashboard']);
        Route::get('/users', [AdminController::class, 'users']);
        Route::get('/applications', [AdminController::class, 'applications']);
        Route::get('/courses', [AdminTrainingController::class, 'index']);
        Route::get('/courses/{slug}', [AdminTrainingController::class, 'show']);
        Route::put('/courses/{slug}', [AdminTrainingController::class, 'update']);
        Route::post('/courses/{slug}/resources', [AdminTrainingController::class, 'uploadResource']);
        Route::put('/courses/{slug}/resources/order', [AdminTrainingController::class, 'reorderResources']);
        Route::delete('/resources/{resource}', [AdminTrainingController::class, 'destroyResource']);
        Route::get('/courses/{slug}/quiz', [AdminTrainingController::class, 'quiz']);
        Route::post('/courses/{slug}/quiz/generate', [AdminTrainingController::class, 'generateQuiz']);
        Route::put('/courses/{slug}/quiz', [AdminTrainingController::class, 'saveQuiz']);
    });
});
