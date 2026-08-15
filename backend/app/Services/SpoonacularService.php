<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class SpoonacularService
{
    public function search(array $extraction, array $filters = []): array
    {
        $params = $this->buildSearchParameters($extraction, $filters);
        $cacheKey = 'cooksy.search.'.hash('sha256', json_encode($params));

        return Cache::remember($cacheKey, now()->addMinutes(15), function () use ($params, $extraction) {
            $data = $this->request()->get('/recipes/complexSearch', $params)->throw()->json();
            $usedParams = $params;

            if (($data['results'] ?? []) === [] && ($extraction['search_mode'] ?? '') === 'recipe_name') {
                $broaderQuery = $this->broadenRecipeQuery((string) ($params['query'] ?? ''));
                if ($broaderQuery !== '' && $broaderQuery !== ($params['query'] ?? '')) {
                    $usedParams['query'] = $broaderQuery;
                    unset($usedParams['includeIngredients']);
                    $data = $this->request()->get('/recipes/complexSearch', $usedParams)->throw()->json();
                }
            }

            $recipes = array_map(
                fn (array $recipe) => $this->normalizeRecipeSummary($recipe),
                $data['results'] ?? [],
            );

            return [
                'recipes' => $recipes,
                'total' => (int) ($data['totalResults'] ?? count($recipes)),
                'request' => [
                    'endpoint' => '/recipes/complexSearch',
                    'mode' => $extraction['search_mode'],
                    'parameters' => $usedParams,
                ],
            ];
        });
    }

    private function broadenRecipeQuery(string $query): string
    {
        $words = preg_split('/\s+/u', trim($query)) ?: [];
        $adjectives = ['quick', 'easy', 'delicious', 'popular', 'creamy', 'classic', 'healthy', 'homemade', 'authentic', 'simple', 'best'];
        $broader = array_values(array_filter(
            $words,
            fn (string $word) => ! in_array(mb_strtolower(trim($word, ',.!?')), $adjectives, true),
        ));

        $broaderQuery = implode(' ', $broader);
        if ($broaderQuery !== $query) {
            return $broaderQuery;
        }

        $coreFoods = [
            'pizza', 'pasta', 'noodles', 'rice', 'tacos', 'taco', 'burger', 'sandwich', 'wraps',
            'chicken', 'beef', 'pork', 'turkey', 'salmon', 'shrimp', 'fish', 'soup', 'salad',
            'curry', 'risotto', 'lasagna', 'omelette', 'cake', 'cookies', 'bread',
        ];
        foreach ($coreFoods as $food) {
            if (preg_match('/\b'.preg_quote($food, '/').'\b/iu', $query)) {
                return $food === 'taco' ? 'tacos' : $food;
            }
        }

        return $broaderQuery;
    }

    public function buildSearchParameters(array $extraction, array $filters = []): array
    {
        $params = [
            'number' => min(12, max(1, (int) ($extraction['result_limit'] ?? 12))),
            'instructionsRequired' => true,
            'addRecipeInformation' => true,
            'addRecipeNutrition' => true,
            'fillIngredients' => true,
        ];

        if (($extraction['search_mode'] ?? '') === 'recipe_name') {
            $recipeName = trim((string) ($extraction['recipe_name'] ?? ''));
            if ($recipeName === '') {
                throw new RuntimeException('A recipe name is required for recipe-name search.');
            }
            // Spoonacular misses valid matches for some accented dish names.
            // Keep the accented name in Cooksy, but search the provider with
            // an equivalent ASCII query.
            $params['query'] = Str::ascii($recipeName);
            $modifiers = array_values(array_filter($extraction['ingredients'] ?? []));
            if ($modifiers !== []) {
                $params['includeIngredients'] = implode(',', $modifiers);
            }
        } elseif (($extraction['search_mode'] ?? '') === 'ingredients') {
            $ingredients = $extraction['ingredients'] ?? [];
            if (! is_array($ingredients) || $ingredients === []) {
                throw new RuntimeException('At least one ingredient is required for ingredient search.');
            }
            $params['includeIngredients'] = implode(',', $ingredients);
            $params['sort'] = 'max-used-ingredients';
            $params['sortDirection'] = 'desc';
        } else {
            throw new RuntimeException('A supported recipe search mode is required.');
        }

        $resolved = array_filter([
            'type' => $filters['meal_type'] ?? $extraction['meal_type'] ?? null,
            'cuisine' => $filters['cuisine'] ?? $extraction['cuisine'] ?? null,
            'diet' => $filters['diet'] ?? data_get($extraction, 'dietary_constraints.0'),
            'excludeIngredients' => $filters['exclude_ingredients'] ?? implode(',', $extraction['excluded_ingredients'] ?? []),
            'maxReadyTime' => $filters['max_ready_time'] ?? $extraction['max_ready_time'] ?? null,
            'maxCalories' => $filters['max_calories'] ?? null,
            'offset' => $filters['offset'] ?? null,
        ], fn ($value) => $value !== null && $value !== '' && $value !== []);

        return array_merge($params, $resolved);
    }

    public function details(int $recipeId): array
    {
        return Cache::remember("cooksy.recipe.{$recipeId}", now()->addHour(), function () use ($recipeId) {
            $data = $this->request()
                ->get("/recipes/{$recipeId}/information", ['includeNutrition' => true])
                ->throw()
                ->json();

            return $this->normalizeRecipeDetail($data);
        });
    }

    public function searchByRecipeName(string $recipeName): array
    {
        $result = $this->search([
            'search_mode' => 'recipe_name',
            'recipe_name' => $recipeName,
            'ingredients' => [],
        ]);

        return ['message' => 'Recipes found.', 'recipes' => $result['recipes']];
    }

    public function searchByIngredients(array $ingredients): array
    {
        $result = $this->search([
            'search_mode' => 'ingredients',
            'recipe_name' => '',
            'ingredients' => $ingredients,
        ]);

        return ['message' => 'Recipes found.', 'recipes' => $result['recipes']];
    }

    public function normalizeRecipeSummary(array $recipe): array
    {
        return [
            'id' => (int) ($recipe['id'] ?? 0),
            'title' => (string) ($recipe['title'] ?? 'Untitled recipe'),
            'image' => $recipe['image'] ?? null,
            'ready_in_minutes' => $this->nullableInt($recipe['readyInMinutes'] ?? null),
            'servings' => $this->nullableInt($recipe['servings'] ?? null),
            'calories' => $this->nutrientAmount($recipe, 'Calories'),
            'vegetarian' => (bool) ($recipe['vegetarian'] ?? false),
            'vegan' => (bool) ($recipe['vegan'] ?? false),
            'gluten_free' => (bool) ($recipe['glutenFree'] ?? false),
            'health_score' => $this->nullableFloat($recipe['healthScore'] ?? null),
            'aggregate_likes' => (int) ($recipe['aggregateLikes'] ?? 0),
            'cuisines' => array_values($recipe['cuisines'] ?? []),
            'dish_types' => array_values($recipe['dishTypes'] ?? []),
        ];
    }

    public function normalizeRecipeDetail(array $recipe): array
    {
        $steps = data_get($recipe, 'analyzedInstructions.0.steps', []);
        $ingredients = array_map(fn (array $ingredient) => [
            'id' => (int) ($ingredient['id'] ?? 0),
            'name' => (string) ($ingredient['nameClean'] ?? $ingredient['name'] ?? 'Ingredient'),
            'original' => (string) ($ingredient['original'] ?? ''),
            'amount' => $this->nullableFloat($ingredient['amount'] ?? null),
            'unit' => (string) ($ingredient['unit'] ?? ''),
            'image' => $this->ingredientImage($ingredient['image'] ?? null),
        ], $recipe['extendedIngredients'] ?? []);

        return array_merge($this->normalizeRecipeSummary($recipe), [
            'summary' => $this->plainText($recipe['summary'] ?? ''),
            'source_name' => $recipe['sourceName'] ?? null,
            'source_url' => $recipe['sourceUrl'] ?? null,
            'price_per_serving' => $this->nullableFloat($recipe['pricePerServing'] ?? null),
            'ingredients' => $ingredients,
            'instructions' => array_map(fn (array $step) => [
                'number' => (int) ($step['number'] ?? 0),
                'step' => $this->plainText($step['step'] ?? ''),
                'ingredients' => array_map(fn (array $ingredient) => [
                    'id' => (int) ($ingredient['id'] ?? 0),
                    'name' => (string) ($ingredient['localizedName'] ?? $ingredient['name'] ?? 'Ingredient'),
                    'image' => $this->ingredientImage($ingredient['image'] ?? null),
                ], $step['ingredients'] ?? []),
                'equipment' => array_map(fn (array $equipment) => [
                    'id' => (int) ($equipment['id'] ?? 0),
                    'name' => (string) ($equipment['localizedName'] ?? $equipment['name'] ?? 'Equipment'),
                ], $step['equipment'] ?? []),
            ], $steps),
            'nutrition' => $this->nutritionPayload($recipe),
        ]);
    }

    private function request(): PendingRequest
    {
        $apiKey = config('services.spoonacular.api_key');

        if (! $apiKey) {
            throw new RuntimeException('Recipe provider is not configured.');
        }

        $request = Http::baseUrl('https://api.spoonacular.com')
            ->timeout(20)
            ->retry(2, 400)
            ->acceptJson()
            ->withQueryParameters(['apiKey' => $apiKey]);

        $certificate = storage_path('certs/cacert.pem');
        if (is_file($certificate)) {
            $request = $request->withOptions(['verify' => $certificate]);
        }

        return $request;
    }

    private function nutritionPayload(array $recipe): array
    {
        $nutrients = data_get($recipe, 'nutrition.nutrients', []);
        $wanted = ['Calories', 'Protein', 'Fat', 'Carbohydrates', 'Fiber', 'Sugar'];
        $payload = [];

        foreach ($wanted as $name) {
            foreach ($nutrients as $nutrient) {
                if (strcasecmp((string) ($nutrient['name'] ?? ''), $name) === 0) {
                    $payload[strtolower($name)] = [
                        'amount' => $this->nullableFloat($nutrient['amount'] ?? null),
                        'unit' => (string) ($nutrient['unit'] ?? ''),
                        'percent_daily_needs' => $this->nullableFloat($nutrient['percentOfDailyNeeds'] ?? null),
                    ];
                    break;
                }
            }
        }

        return $payload;
    }

    private function nutrientAmount(array $recipe, string $name): ?float
    {
        foreach (data_get($recipe, 'nutrition.nutrients', []) as $nutrient) {
            if (strcasecmp((string) ($nutrient['name'] ?? ''), $name) === 0) {
                return $this->nullableFloat($nutrient['amount'] ?? null);
            }
        }

        return null;
    }

    private function ingredientImage(mixed $image): ?string
    {
        if (! is_string($image) || $image === '') {
            return null;
        }

        return str_starts_with($image, 'http')
            ? $image
            : "https://spoonacular.com/cdn/ingredients_250x250/{$image}";
    }

    private function plainText(mixed $value): string
    {
        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $value))));
    }

    private function nullableInt(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function nullableFloat(mixed $value): ?float
    {
        return is_numeric($value) ? round((float) $value, 2) : null;
    }
}
