<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

class SpoonacularService
{
    public function searchByRecipeName(string $recipeName): array
    {
        return $this->complexSearch([
            'query' => $recipeName,
        ]);
    }

    public function searchByIngredients(array $ingredients): array
    {
        return $this->complexSearch([
            'query' => implode(' ', $ingredients),
            'includeIngredients' => implode(',', $ingredients),
        ]);
    }

    private function complexSearch(array $extraParams): array
    {
        $apiKey = config('services.spoonacular.api_key');

        if (!$apiKey) {
            return [
                'message' => 'Spoonacular API key is missing.',
                'recipes' => [],
            ];
        }

        try {
            $response = Http::timeout(20)
                ->withOptions([
                    'verify' => storage_path('certs/cacert.pem'),
                ])
                ->retry(2, 500)
                ->withHeaders([
                    'Accept' => 'application/json',
                ])
                ->get(
                    'https://api.spoonacular.com/recipes/complexSearch',
                    array_merge(
                        [
                            'apiKey' => $apiKey,
                            'number' => 10,
                            'instructionsRequired' => true,
                            'addRecipeInformation' => true,
                            'fillIngredients' => true,
                        ],
                        $extraParams,
                    ),
                );

            if (!$response->successful()) {
                return [
                    'message' =>
                        'Spoonacular request failed: ' .
                        $response->status() .
                        ' - ' .
                        $response->body(),
                    'recipes' => [],
                ];
            }

            return [
                'message' => 'Recipes found.',
                'recipes' => data_get($response->json(), 'results', []),
            ];
        } catch (Throwable $error) {
            return [
                'message' => 'Spoonacular error: ' . $error->getMessage(),
                'recipes' => [],
            ];
        }
    }
}
