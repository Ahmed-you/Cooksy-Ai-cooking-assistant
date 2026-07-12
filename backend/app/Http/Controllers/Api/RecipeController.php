<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\GeminiService;
use App\Services\SpoonacularService;
use Illuminate\Http\Request;

class RecipeController extends Controller
{
    public function findRecipes(
        Request $request,
        GeminiService $geminiService,
        SpoonacularService $spoonacularService
    ) {
        $textInput = $request->query('textInput');

        if (!$textInput) {
            return response()->json([
                'message' => 'textInput is required',
            ], 400);
        }

        $aiData = $geminiService->analyze($textInput);

        if (!$aiData['ready']) {
            return response()->json([
                'message' => $aiData['msg'],
                'textInput' => $textInput,
                'AIData' => $aiData,
                'recipes' => [],
            ]);
        }

        if ($aiData['search_mode'] === 'recipe_name') {
            $spoonacularData = $spoonacularService->searchByRecipeName(
                $aiData['recipe_name']
            );
        } elseif ($aiData['search_mode'] === 'ingredients') {
            $spoonacularData = $spoonacularService->searchByIngredients(
                $aiData['ingredients']
            );
        } else {
            $spoonacularData = [
                'message' => 'I need a recipe name or ingredients first.',
                'recipes' => [],
            ];
        }

        $message = $aiData['msg'];

        if (!$message) {
            if ($aiData['search_mode'] === 'recipe_name') {
                $message = 'Searching ' . $aiData['recipe_name'] . ' recipes... 🍳';
            } elseif ($aiData['search_mode'] === 'ingredients') {
                $message = 'Searching recipes with your ingredients... 🍳';
            } else {
                $message = $spoonacularData['message'];
            }
        }

        if (count($spoonacularData['recipes']) === 0) {
            $message = $spoonacularData['message'] ?? 'No recipes found.';
        }

        return response()->json([
            'message' => $message,
            'textInput' => $textInput,
            'AIData' => $aiData,
            'recipes' => $spoonacularData['recipes'],
        ]);
    }
}