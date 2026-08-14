<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\FavoriteController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\RecentSearchController;
use App\Http\Controllers\Api\RecipeController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:20,1')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
});
Route::post('/email/verify', [AuthController::class, 'verifyEmail'])->middleware('throttle:10,1');
Route::post('/email/resend', [AuthController::class, 'resendVerification'])->middleware('throttle:6,1');

Route::post('/search', [RecipeController::class, 'search'])->middleware('throttle:30,1');
Route::get('/recipes/{recipeId}', [RecipeController::class, 'details'])->whereNumber('recipeId');
Route::get('/find-recipes', [RecipeController::class, 'findRecipes'])->middleware('throttle:30,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    Route::middleware('verified')->group(function () {
        Route::get('/favorites', [FavoriteController::class, 'index']);
        Route::post('/favorites', [FavoriteController::class, 'store']);
        Route::delete('/favorites/{recipeId}', [FavoriteController::class, 'destroy'])->whereNumber('recipeId');

        Route::get('/profile', [ProfileController::class, 'show']);
        Route::put('/profile', [ProfileController::class, 'update']);
        Route::get('/recent-searches', [RecentSearchController::class, 'index']);
    });
});
