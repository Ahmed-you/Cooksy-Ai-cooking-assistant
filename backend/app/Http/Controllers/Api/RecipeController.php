<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\GeminiService;
use App\Services\SpoonacularService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class RecipeController extends Controller
{
    public function search(
        Request $request,
        GeminiService $geminiService,
        SpoonacularService $spoonacularService,
    ): JsonResponse {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:1000'],
            'filters' => ['sometimes', 'array'],
            'filters.meal_type' => ['nullable', 'string', 'max:60'],
            'filters.cuisine' => ['nullable', 'string', 'max:80'],
            'filters.diet' => ['nullable', 'string', 'max:80'],
            'filters.exclude_ingredients' => ['nullable', 'string', 'max:500'],
            'filters.max_ready_time' => ['nullable', 'integer', 'between:1,600'],
            'filters.max_calories' => ['nullable', 'integer', 'between:50,5000'],
            'filters.offset' => ['nullable', 'integer', 'between:0,10000'],
            'paginate' => ['sometimes', 'boolean'],
            'context' => ['sometimes', 'array', 'max:20'],
            'context.*.role' => ['required', 'in:user,assistant'],
            'context.*.text' => ['required', 'string', 'max:1000'],
            'draft' => ['sometimes', 'nullable', 'array'],
            'draft.recipe_name' => ['nullable', 'string', 'max:160'],
            'draft.ingredients' => ['sometimes', 'array', 'max:20'],
            'draft.ingredients.*' => ['string', 'max:80'],
            'draft.meal_type' => ['nullable', 'string', 'max:60'],
            'draft.cuisine' => ['nullable', 'string', 'max:80'],
            'draft.dietary_constraints' => ['sometimes', 'array', 'max:10'],
            'draft.excluded_ingredients' => ['sometimes', 'array', 'max:20'],
            'draft.max_ready_time' => ['nullable', 'integer', 'between:1,600'],
            'draft.search_mode' => ['nullable', 'in:recipe_name,ingredients'],
            'draft.result_limit' => ['nullable', 'integer', 'between:1,12'],
        ]);

        $message = trim($validated['message']);
        $filters = array_filter($validated['filters'] ?? [], fn ($value) => $value !== null && $value !== '');
        $context = $validated['context'] ?? [];
        $draft = $validated['draft'] ?? null;
        $isPagination = (bool) ($validated['paginate'] ?? false);
        if ($isPagination && $draft) {
            $extraction = array_merge([
                'recipe_name' => '',
                'ingredients' => [],
                'meal_type' => '',
                'cuisine' => '',
                'dietary_constraints' => [],
                'excluded_ingredients' => [],
                'max_ready_time' => null,
                'search_mode' => '',
            ], $draft, [
                'msg' => 'Loading more matching recipes.',
                'ready' => true,
                'intent' => 'search',
                'reset_context' => false,
                'result_limit' => 12,
            ]);
        } else {
            $extraction = $draft
                ? $geminiService->analyze($message, $context, $draft)
                : ($context === []
                    ? $geminiService->analyze($message)
                    : $geminiService->analyze($message, $context));
        }
        $aiMeta = $extraction['_ai'] ?? null;
        unset($extraction['_ai']);

        if (! $extraction['ready']) {
            return response()->json([
                'message' => $extraction['msg'],
                'extraction' => $extraction,
                'recipes' => [],
                'meta' => array_filter([
                    'count' => 0,
                    'total' => 0,
                    'filters' => $filters,
                    'ai' => $aiMeta,
                ], fn ($value) => $value !== null),
            ]);
        }

        if ($request->user()?->preference?->max_calories && ! isset($filters['max_calories'])) {
            $filters['max_calories'] = $request->user()->preference->max_calories;
        }

        try {
            $result = $spoonacularService->search($extraction, $filters);
        } catch (Throwable $error) {
            report($error);

            return response()->json([
                'message' => 'Recipes are taking a little longer than expected. Please try again.',
                'extraction' => $extraction,
                'recipes' => [],
                'meta' => ['count' => 0, 'total' => 0, 'filters' => $filters, 'retryable' => true],
            ], 502);
        }

        if ($request->user() && ! $isPagination) {
            $request->user()->recentSearches()->create([
                'query' => $message,
                'extraction' => $extraction,
            ]);
        }

        $recipes = $result['recipes'];
        $responseMessage = $recipes === [] && ! $isPagination
            ? 'I could not find a close match. Try changing an ingredient or filter.'
            : ($isPagination ? 'More recipes loaded.' : $extraction['msg']);

        return response()->json([
            'message' => $responseMessage,
            'extraction' => $extraction,
            'recipes' => $recipes,
            'meta' => [
                'count' => count($recipes),
                'total' => $result['total'],
                'filters' => $filters,
                'search_mode' => $extraction['search_mode'],
                'provider_request' => $result['request'] ?? null,
                'ai' => $aiMeta,
            ],
        ]);
    }

    public function details(int $recipeId, SpoonacularService $spoonacularService): JsonResponse
    {
        try {
            return response()->json(['recipe' => $spoonacularService->details($recipeId)]);
        } catch (Throwable $error) {
            report($error);

            return response()->json([
                'message' => 'This recipe could not be loaded. Please try again.',
            ], 502);
        }
    }

    public function findRecipes(
        Request $request,
        GeminiService $geminiService,
        SpoonacularService $spoonacularService,
    ): JsonResponse {
        $request->merge(['message' => $request->query('textInput')]);
        $response = $this->search($request, $geminiService, $spoonacularService);
        $payload = $response->getData(true);
        $payload['AIData'] = $payload['extraction'] ?? null;

        return response()->json($payload, $response->getStatusCode());
    }
}
