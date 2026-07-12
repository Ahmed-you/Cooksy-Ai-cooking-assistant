<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\RecipeController;

Route::get('/find-recipes', [RecipeController::class, 'findRecipes']);