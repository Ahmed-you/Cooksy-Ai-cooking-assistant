<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FavoriteController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'favorites' => $request->user()->favorites()->latest()->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'recipe_id' => ['required', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:255'],
            'image' => ['nullable', 'url', 'max:2048'],
        ]);

        $favorite = $request->user()->favorites()->updateOrCreate(
            ['recipe_id' => $validated['recipe_id']],
            ['title' => $validated['title'], 'image' => $validated['image'] ?? null],
        );

        return response()->json(['favorite' => $favorite], $favorite->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, int $recipeId): JsonResponse
    {
        $deleted = $request->user()->favorites()->where('recipe_id', $recipeId)->delete();

        if (! $deleted) {
            return response()->json(['message' => 'Favorite not found.'], 404);
        }

        return response()->json(['message' => 'Recipe removed from favorites.']);
    }
}
