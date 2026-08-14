<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class GeminiService
{
    public function analyze(string $userInput, array $context = [], ?array $draft = null): array
    {
        $deterministic = $this->deterministicAnalysis($userInput, $context, $draft);
        if ($deterministic !== null && ($this->shouldAlwaysUseDeterministic($userInput) || ! config('services.gemini.api_key'))) {
            $deterministic['result_limit'] ??= $this->extractResultLimit($userInput);
            $deterministic['_ai'] = [
                'provider' => 'local',
                'degraded' => false,
                'reason' => 'deterministic',
            ];

            return $deterministic;
        }

        $input = $this->withConversationContext($userInput, $context, $draft);
        $failureReason = 'not_configured';

        $geminiModels = array_values(array_unique(array_filter([
            config('services.gemini.model', 'gemini-3.5-flash-lite'),
            config('services.gemini.fallback_model'),
        ])));

        if (config('services.gemini.api_key')) {
            foreach ($geminiModels as $model) {
                $geminiCooldownKey = $this->geminiCooldownKey((string) $model);
                if ($cooldown = Cache::get($geminiCooldownKey)) {
                    $failureReason = (string) $cooldown;
                    continue;
                }

                try {
                    $response = $this->baseRequest()
                        ->withHeaders(['x-goog-api-key' => config('services.gemini.api_key')])
                        ->post(
                            'https://generativelanguage.googleapis.com/v1beta/models/'.$model.':generateContent',
                            [
                                'systemInstruction' => [
                                    'parts' => [['text' => CooksyPrompt::text()]],
                                ],
                                'contents' => [[
                                    'role' => 'user',
                                    'parts' => [['text' => $input]],
                                ]],
                                'generationConfig' => [
                                    'maxOutputTokens' => 600,
                                    'responseMimeType' => 'application/json',
                                    'responseJsonSchema' => CooksyPrompt::schema(),
                                ],
                            ],
                        );

                    if ($response->successful()) {
                        $raw = (string) data_get($response->json(), 'candidates.0.content.parts.0.text', '');
                        if ($this->isJsonObject($raw)) {
                            $payload = $this->finalize($this->parse($raw), $userInput, $context, 'gemini', false);
                            $payload['_ai']['model'] = $model;

                            return $payload;
                        }

                        $failureReason = 'invalid_response';
                        Log::warning('Gemini returned an invalid structured response.', ['model' => $model]);
                    } else {
                        $failureReason = $this->failureReason($response->status());
                        $this->rememberProviderFailure($geminiCooldownKey, $failureReason);
                        Log::warning('Gemini request failed.', ['model' => $model, 'status' => $response->status(), 'reason' => $failureReason]);
                    }
                } catch (Throwable $error) {
                    $failureReason = 'network';
                    $this->rememberProviderFailure($geminiCooldownKey, $failureReason);
                    Log::warning('Gemini request error.', ['model' => $model, 'exception' => $error::class]);
                }
            }
        }

        if (config('services.openrouter.api_key')) {
            try {
                $response = $this->baseRequest()
                    ->withToken(config('services.openrouter.api_key'))
                    ->withHeaders(array_filter([
                        'HTTP-Referer' => config('services.openrouter.site_url'),
                        'X-Title' => config('services.openrouter.app_name', 'Cooksy'),
                    ]))
                    ->post('https://openrouter.ai/api/v1/chat/completions', [
                        'model' => config('services.openrouter.model', 'openrouter/free'),
                        'messages' => [
                            ['role' => 'system', 'content' => CooksyPrompt::text()],
                            ['role' => 'user', 'content' => $input],
                        ],
                        'temperature' => 0.1,
                        'max_tokens' => 600,
                        'response_format' => [
                            'type' => 'json_schema',
                            'json_schema' => [
                                'name' => 'cooksy_recipe_search',
                                'strict' => true,
                                'schema' => CooksyPrompt::schema(),
                            ],
                        ],
                        'provider' => ['require_parameters' => true],
                    ]);

                if ($response->successful()) {
                    $raw = data_get($response->json(), 'choices.0.message.content', '');
                    $raw = is_string($raw) ? $raw : json_encode($raw);
                    if ($this->isJsonObject((string) $raw)) {
                        return $this->finalize($this->parse((string) $raw), $userInput, $context, 'openrouter', true);
                    }

                    $failureReason = 'invalid_response';
                    Log::warning('OpenRouter returned an invalid structured response.');
                } else {
                    $failureReason = $this->failureReason($response->status());
                    Log::warning('OpenRouter request failed.', ['status' => $response->status(), 'reason' => $failureReason]);
                }
            } catch (Throwable $error) {
                $failureReason = 'network';
                Log::warning('OpenRouter request error.', ['exception' => $error::class]);
            }
        }

        return $this->localAnalysis($userInput, $context, $failureReason, $draft);
    }

    public function parse(string $rawText): array
    {
        $parsed = $this->decodeJsonObject($rawText);
        if ($parsed === null) {
            return $this->fallbackResponse();
        }

        $searchMode = in_array($parsed['search_mode'] ?? '', ['', 'recipe_name', 'ingredients'], true)
            ? $parsed['search_mode']
            : '';

        $recipeName = $this->cleanString($parsed['recipe_name'] ?? '', 160);
        $ingredients = $this->cleanStringArray($parsed['ingredients'] ?? []);
        if ($searchMode === '' && $recipeName !== '') {
            $searchMode = 'recipe_name';
        } elseif ($searchMode === '' && $ingredients !== []) {
            $searchMode = 'ingredients';
        }
        $mealType = $this->cleanString($parsed['meal_type'] ?? '', 60);
        $cuisine = $this->cleanString($parsed['cuisine'] ?? '', 80);
        $dietaryConstraints = $this->cleanStringArray($parsed['dietary_constraints'] ?? []);
        $excludedIngredients = $this->cleanStringArray($parsed['excluded_ingredients'] ?? []);
        $maxReadyTime = filter_var($parsed['max_ready_time'] ?? null, FILTER_VALIDATE_INT);
        $maxReadyTime = $maxReadyTime !== false && $maxReadyTime >= 1 && $maxReadyTime <= 600
            ? $maxReadyTime
            : null;

        $ready = (bool) ($parsed['ready'] ?? false);
        if (($searchMode === 'recipe_name' && $recipeName === '')
            || ($searchMode === 'ingredients' && $ingredients === [])
            || $searchMode === '') {
            $ready = false;
        }

        $message = $this->cleanString($parsed['msg'] ?? '', 160);
        if ($message === '') {
            $message = $ready
                ? 'Great choice. I will find the best matching recipes for you.'
                : 'Tell me a dish you want or the ingredients you have.';
        }

        $intent = in_array($parsed['intent'] ?? '', ['chat', 'refine', 'suggest', 'search', 'reset'], true)
            ? $parsed['intent']
            : ($ready ? 'search' : 'chat');
        $resetContext = (bool) ($parsed['reset_context'] ?? false);
        $resultLimit = filter_var($parsed['result_limit'] ?? null, FILTER_VALIDATE_INT);
        $resultLimit = $resultLimit !== false && $resultLimit >= 1 && $resultLimit <= 12 ? $resultLimit : null;

        return [
            'recipe_name' => $recipeName,
            'ingredients' => $ingredients,
            'meal_type' => $mealType,
            'cuisine' => $cuisine,
            'dietary_constraints' => $dietaryConstraints,
            'excluded_ingredients' => $excludedIngredients,
            'max_ready_time' => $maxReadyTime,
            'msg' => $message,
            'ready' => $ready,
            'search_mode' => $searchMode,
            'intent' => $intent,
            'reset_context' => $resetContext,
            'result_limit' => $resultLimit,
        ];
    }

    private function shouldAlwaysUseDeterministic(string $text): bool
    {
        return $this->isClearlyConversation($text)
            || $this->isUsageQuestion($text)
            || $this->isSearchRefusal($text);
    }

    private function baseRequest(): PendingRequest
    {
        $request = Http::timeout(20)->acceptJson();

        $certificate = storage_path('certs/cacert.pem');
        if (is_file($certificate)) {
            $request = $request->withOptions(['verify' => $certificate]);
        }

        return $request;
    }

    private function finalize(array $payload, string $userInput, array $context, string $provider, bool $fallback): array
    {
        if (($payload['recipe_name'] ?? '') !== '') {
            $payload['recipe_name'] = $this->cleanDishName(
                $this->normalizeFoodTypos((string) $payload['recipe_name']),
            );
        }

        if ($this->startsNewFoodRequest($userInput)) {
            $latestConstraints = $this->extractConstraints($userInput);
            $payload['reset_context'] = true;
            $payload['ingredients'] = $this->extractIngredients($this->normalizeFoodTypos($userInput));
            $payload['cuisine'] = $latestConstraints['cuisine'];
            $payload['meal_type'] = $latestConstraints['meal_type'];
            $payload['dietary_constraints'] = $latestConstraints['dietary_constraints'];
            $payload['excluded_ingredients'] = $latestConstraints['excluded_ingredients'];
            $payload['max_ready_time'] = $latestConstraints['max_ready_time'];

            if ($this->isGenericDishName((string) ($payload['recipe_name'] ?? ''))) {
                $payload['recipe_name'] = $this->localSuggestion($userInput);
                $payload['search_mode'] = 'recipe_name';
                $payload['intent'] = 'suggest';
                $payload['msg'] = "How about {$payload['recipe_name']}? I can search for real recipes when you are ready.";
            }
        }

        if (($payload['result_limit'] ?? null) === null) {
            $payload['result_limit'] = $this->extractResultLimit($userInput);
        }

        if ($this->isSearchRefusal($userInput)) {
            $payload['ready'] = false;
            $payload['msg'] = "No problem - I won't search yet. Keep adding details, then say 'search now' when you are ready.";
        } elseif ($this->isClearlyConversation($userInput) || $this->isUsageQuestion($userInput)) {
            $payload = $this->fallbackResponse($this->conversationReply($userInput));
        } elseif (($payload['search_mode'] === 'recipe_name' && $payload['recipe_name'] !== '')
            || ($payload['search_mode'] === 'ingredients' && $payload['ingredients'] !== [])) {
            $payload['ready'] = $this->explicitSearchIntent($userInput, $context);
            if ($payload['ready']) {
                $payload['intent'] = 'search';
                if (trim((string) ($payload['msg'] ?? '')) === '') {
                    $payload['msg'] = $payload['search_mode'] === 'recipe_name'
                        ? "Great - I am searching for {$payload['recipe_name']} recipes now."
                        : 'Great - I am searching for recipes that use those ingredients now.';
                }
            } elseif (trim((string) ($payload['msg'] ?? '')) === ''
                || preg_match('/\b(?:searching|finding|looking\s+for)\b/iu', (string) $payload['msg'])) {
                $payload['msg'] = $this->draftReply($payload);
            }
        } elseif ($payload['ready'] && ! $this->explicitSearchIntent($userInput, $context)) {
            $payload = $this->fallbackResponse('Tell me a dish you want or the ingredients you would like to use.');
        }

        $payload['_ai'] = [
            'provider' => $provider,
            'degraded' => $fallback,
        ];

        return $payload;
    }

    private function startsNewFoodRequest(string $text): bool
    {
        $latest = mb_strtolower($this->normalizeFoodTypos($text));

        return (bool) preg_match(
            '/\b(?:something\s+(?:else|different)|anything\s+else|instead|forget\s+(?:that|it)|start\s+over|new\s+(?:request|dish)|i\s+(?:want|feel\s+like|am\s+craving)\s+(?:a\s+)?(?:dessert|something\s+(?:sweet|spicy|healthy|light|fresh|savory|warm|comforting|quick))|want\s+to\s+eat\s+(?:dessert|something\s+(?:sweet|spicy|healthy|light|fresh|savory|warm|comforting|quick)))\b/u',
            $latest,
        );
    }

    private function isGenericDishName(string $dish): bool
    {
        $dish = mb_strtolower(trim($dish));

        return $dish === '' || (bool) preg_match(
            '/^(?:something(?:\s+(?:else|different|sweet|spicy|healthy|light|fresh|savory|warm|comforting|quick))?|anything|dessert|sweet|spicy|meal|food|dish|suggestion|dinner\s+ideas?)$|\b(?:any\s+)?suggestions?\b/u',
            $dish,
        );
    }

    private function localSuggestion(string $text): string
    {
        $latest = mb_strtolower($this->normalizeFoodTypos($text));

        return match (true) {
            str_contains($latest, 'sweet'), str_contains($latest, 'dessert') => 'chocolate lava cake',
            str_contains($latest, 'spicy') => $this->randomSuggestion([
                'spicy chicken tacos',
                'Thai red curry',
                'spicy shrimp noodles',
                'buffalo chicken pasta',
                'jalapeno chicken quesadillas',
                'spicy beef rice bowls',
            ]),
            str_contains($latest, 'healthy') => $this->randomSuggestion([
                'Mediterranean salmon bowls',
                'grilled chicken quinoa salad',
                'lentil vegetable soup',
                'turkey lettuce wraps',
                'chickpea grain bowls',
            ]),
            str_contains($latest, 'light'), str_contains($latest, 'fresh') => $this->randomSuggestion([
                'lemon herb fish',
                'Greek chicken salad',
                'shrimp lettuce wraps',
                'tomato cucumber couscous',
                'vegetable rice paper rolls',
            ]),
            str_contains($latest, 'warm'), str_contains($latest, 'comforting') => $this->randomSuggestion([
                'creamy chicken soup',
                'beef shepherd pie',
                'baked macaroni and cheese',
                'chicken pot pie',
                'mushroom risotto',
            ]),
            str_contains($latest, 'chicken') => $this->randomSuggestion([
                'chicken stir-fry',
                'chicken fajitas',
                'creamy chicken pasta',
                'lemon herb chicken',
                'chicken curry',
                'chicken shawarma bowls',
            ]),
            str_contains($latest, 'pantry'), str_contains($latest, 'shelf-stable') => $this->randomSuggestion([
                'chickpea tomato stew',
                'black bean rice bowls',
                'tuna tomato pasta',
                'lentil coconut curry',
                'white bean garlic soup',
            ]),
            str_contains($latest, 'vegetarian') => $this->randomSuggestion([
                'mushroom risotto',
                'eggplant parmesan',
                'spinach ricotta pasta',
                'chickpea vegetable curry',
                'roasted vegetable tacos',
            ]),
            str_contains($latest, 'breakfast') => $this->randomSuggestion([
                'spinach and feta omelette',
                'banana oat pancakes',
                'shakshuka',
                'avocado egg toast',
            ]),
            str_contains($latest, 'quick'), str_contains($latest, '30 min') => $this->randomSuggestion([
                'pasta',
                'tacos',
                'fried rice',
                'salmon',
                'chicken',
            ]),
            default => $this->randomSuggestion([
                'one-pan lemon herb chicken',
                'creamy tomato pasta',
                'Mediterranean chicken bowls',
                'honey garlic salmon',
            ]),
        };
    }

    private function randomSuggestion(array $suggestions): string
    {
        return $suggestions[random_int(0, count($suggestions) - 1)];
    }

    private function extractResultLimit(string $text): ?int
    {
        if (! preg_match('/\b(\d{1,2})\s+(?:[\pL-]+\s+){0,3}recipes?\b/iu', $text, $matches)) {
            return null;
        }

        return min(12, max(1, (int) $matches[1]));
    }

    private function explicitSearchIntent(string $userInput, array $context): bool
    {
        if ($this->searchesSuggestedDish($userInput)) {
            return true;
        }

        if ($this->isSearchRefusal($userInput)) {
            return false;
        }

        $latest = mb_strtolower(trim($userInput));
        if (preg_match('/^\s*(?:\d+\s+)?[\pL-]+(?:\s+[\pL-]+){0,3}\s+recipes?(?:\s+(?:please|plz))?[.!?]*\s*$/u', $latest)) {
            return true;
        }
        if (preg_match(
            '/\b(?:search(?:\s+now|\s+for)?|find\b.{0,100}\b(?:recipes?|meals?|dishes|ideas|results)\b|show\s+me\b.{0,100}\b(?:recipes?|meals?|dishes|ideas|results)\b|give\s+me\s+(?:recipes?|results)|get\s+me\s+(?:recipes?|results)|look\s+up|recommend\s+(?:me\s+)?recipes?|i\s+want\s+recipes?|recipe(?:s)?\s+for|what\s+(?:can\s+i|i\s+can)\s+(?:make|cook)\s+with)\b/u',
            $latest,
        )) {
            return true;
        }

        $affirmative = (bool) preg_match(
            '/^(?:yes+|yeah|yep|sure|okay|ok|go\s+ahead|please\s+do|do\s+it|yes+\s+(?:please|plz)|yes+\s+let[\x{2019}\x{0027}]?s\s+do\s+(?:it|that)|let[\x{2019}\x{0027}]?s\s+do\s+(?:it|that))[.!?]*$/u',
            $latest,
        );

        return $affirmative && $this->assistantAskedToSearch($context);
    }

    private function assistantAskedToSearch(array $context): bool
    {
        foreach (array_reverse(array_slice($context, -20)) as $message) {
            if (($message['role'] ?? '') !== 'assistant') {
                continue;
            }

            return (bool) preg_match(
                '/\b(?:should|would|shall|do)\s+(?:i|you|we)\b[^?]{0,80}\b(?:search|find)\b|\b(?:search|find)\b[^?]{0,80}\bnow\?/iu',
                (string) ($message['text'] ?? ''),
            );
        }

        return false;
    }

    private function isSearchRefusal(string $text): bool
    {
        if ($this->searchesSuggestedDish($text)) {
            return false;
        }

        return (bool) preg_match(
            '/\b(?:do\s*not|don[\x{2019}\x{0027}]?t|dont|no)\s+(?:search|find|look)|\b(?:not\s+yet|wait(?:\s+a\s+(?:second|minute))?|stop)\b/iu',
            mb_strtolower($text),
        );
    }

    private function searchesSuggestedDish(string $text): bool
    {
        $normalized = mb_strtolower($this->normalizeFoodTypos($text));

        return (bool) preg_match(
            '/^\s*(?:no+\s*[,.-]?\s*)?(?:please\s+)?search(?:\s+now)?\s+(?:for\s+)?(?:what\s+(?:you|u)\s+sug+est(?:ed)?|your\s+sug+estion|that\s+(?:dish|one)|it)\b/iu',
            $normalized,
        );
    }

    private function localAnalysis(string $userInput, array $context, string $reason, ?array $draft = null): array
    {
        $deterministic = $this->deterministicAnalysis($userInput, $context, $draft);
        if ($deterministic !== null) {
            $payload = $deterministic;
        } else {
            $contextText = implode(' ', array_map(
                fn (array $message) => ($message['role'] ?? '') === 'user'
                    ? $this->cleanString($message['text'] ?? '', 1000)
                    : '',
                array_slice($context, -20),
            ));
            $combined = trim($contextText.' '.$userInput);
            $ingredients = $this->extractIngredients($userInput);
            if ($ingredients === [] && $contextText !== '') {
                $ingredients = $this->extractIngredients($contextText);
            }

            $recipeName = $ingredients === [] ? $this->extractRecipeName($userInput) : '';
            if ($recipeName === '' && $ingredients === [] && $contextText !== '') {
                $recipeName = $this->extractRecipeName($contextText);
            }

            $constraints = $this->extractConstraints($combined);
            if ($ingredients !== []) {
                $payload = array_merge($this->fallbackResponse(), $constraints, [
                    'ingredients' => $ingredients,
                    'msg' => 'I have those ingredients. Should I search for recipes now?',
                    'ready' => $this->explicitSearchIntent($userInput, $context),
                    'search_mode' => 'ingredients',
                ]);
            } elseif ($recipeName !== '') {
                $payload = array_merge($this->fallbackResponse(), $constraints, [
                    'recipe_name' => $recipeName,
                    'msg' => "{$recipeName} sounds good. Should I search for recipes now?",
                    'ready' => $this->explicitSearchIntent($userInput, $context),
                    'search_mode' => 'recipe_name',
                ]);
            } else {
                $payload = $this->fallbackResponse(
                    $reason === 'not_configured'
                        ? 'Tell me a specific dish or list the ingredients you want to use.'
                        : 'Cooksy’s AI is busy, but you can still search by naming a dish or listing ingredients.',
                );
            }
        }

        $payload['_ai'] = [
            'provider' => 'local',
            'degraded' => true,
            'reason' => $reason,
        ];

        return $payload;
    }

    private function deterministicAnalysis(string $userInput, array $context, ?array $draft = null): ?array
    {
        $normalized = $this->normalizeFoodTypos($userInput);
        $contextText = implode(' ', array_map(
            fn (array $message) => ($message['role'] ?? '') === 'user'
                ? $this->normalizeFoodTypos($this->cleanString($message['text'] ?? '', 1000))
                : '',
            array_slice($context, -20),
        ));

        if ($this->isSearchRefusal($normalized)) {
            return $this->fallbackResponse("No problem - I won't search yet. Keep adding details, then say 'search now' when you are ready.");
        }

        if ($this->isClearlyConversation($normalized) || $this->isUsageQuestion($normalized)) {
            return $this->fallbackResponse($this->conversationReply($normalized));
        }

        if (preg_match('/\b(?:dumb|stupid|not\s+helpful|useless)\b/iu', $normalized)) {
            return $this->fallbackResponse("You're right - that was not useful. Tell me an ingredient or ask for dish ideas, and I will give real suggestions without searching yet.");
        }

        if (preg_match('/\bwhy\s+(?:is|are|only)\b.{0,60}\b(?:one|1)\s+recip/iu', $normalized)) {
            return array_merge($this->fallbackResponse(
                'Only one close provider match was found. I can broaden the dish, remove toppings, or relax filters if you want.',
            ), ['intent' => 'chat']);
        }

        $asksForSuggestion = (bool) preg_match(
            '/\b(?:suggest|suggestions?|ideas?|recommend\s+(?:a\s+)?dish|what\s+should\s+i\s+(?:eat|cook)|what\s+is\s+today.?s\s+suggestion|surprise\s+me|something\s+(?:else|different|sweet))\b/iu',
            $normalized,
        );
        $asksForSeveralIdeas = (bool) preg_match('/\b(?:suggestions?|ideas?|some\s+dishes)\b/iu', $normalized);
        if ($asksForSuggestion && $asksForSeveralIdeas) {
            $foodModifiers = $this->extractLooseFoodModifiers($normalized);
            if ($foodModifiers === []) {
                $foodModifiers = array_values(array_filter($draft['ingredients'] ?? []));
            }
            if ($foodModifiers === [] && isset($draft['recipe_name'])) {
                $foodModifiers = $this->extractLooseFoodModifiers(
                    $this->normalizeFoodTypos((string) $draft['recipe_name']),
                );
            }

            $mainIngredient = $foodModifiers[0] ?? null;
            $ideas = $this->suggestionIdeas($mainIngredient);
            $subject = $mainIngredient ? "with {$mainIngredient}" : 'you could try';

            return array_merge($this->fallbackResponse(), $this->extractConstraints($normalized), [
                'ingredients' => $mainIngredient ? [$mainIngredient] : [],
                'msg' => 'Here are three dishes '.$subject.': '.implode(', ', $ideas).'. Which one sounds best?',
                'ready' => false,
                'search_mode' => $mainIngredient ? 'ingredients' : '',
                'intent' => 'suggest',
                'reset_context' => false,
            ]);
        }
        if ($asksForSuggestion || $this->startsNewFoodRequest($normalized)) {
            $dish = $this->localSuggestion($normalized);
            $ready = $this->explicitSearchIntent($normalized, $context);

            return array_merge($this->fallbackResponse(), $this->extractConstraints($normalized), [
                'recipe_name' => $dish,
                'msg' => $ready
                    ? "Great - I am searching for {$dish} recipes now."
                    : "How about {$dish}? Would you like me to search for recipes?",
                'ready' => $ready,
                'search_mode' => 'recipe_name',
                'intent' => $ready ? 'search' : 'suggest',
                'reset_context' => $this->startsNewFoodRequest($normalized),
                'result_limit' => $this->extractResultLimit($normalized),
            ]);
        }

        $priorRecipe = $this->cleanDishName(
            $this->normalizeFoodTypos($this->cleanString($draft['recipe_name'] ?? '', 160)),
        );
        if ($this->isGenericDishName($priorRecipe)) {
            $priorRecipe = '';
        }
        if ($priorRecipe === '') {
            $priorRecipe = $this->lastRecipeName($context);
        }

        if ($priorRecipe !== '' && preg_match('/^\s*what\s*\??\s*$|\b(?:what\s+is\s+it|what\s+is\s+that|tell\s+me\s+(?:the\s+)?dish\s+name)\b/iu', $normalized)) {
            return array_merge($this->fallbackResponse("I suggested {$priorRecipe}. Would you like me to search for recipes?"), [
                'recipe_name' => $priorRecipe,
                'search_mode' => 'recipe_name',
                'intent' => 'chat',
            ]);
        }
        $constraints = $this->extractConstraints(trim($contextText.' '.$normalized));
        foreach (['meal_type', 'cuisine', 'dietary_constraints', 'excluded_ingredients', 'max_ready_time'] as $field) {
            if (($constraints[$field] === '' || $constraints[$field] === [] || $constraints[$field] === null)
                && isset($draft[$field])) {
                $constraints[$field] = $draft[$field];
            }
        }
        $latestIngredients = $this->extractIngredients($normalized);
        $priorIngredients = array_values(array_filter($draft['ingredients'] ?? []));
        if ($priorIngredients === []) {
            $priorIngredients = $this->lastIngredients($context);
        }
        $modifiers = array_values(array_unique(array_merge(
            $priorIngredients,
            $this->extractLooseFoodModifiers(trim($contextText.' '.$normalized)),
        )));
        $explicitSearch = $this->explicitSearchIntent($normalized, $context);
        $startsIngredientRequest = $latestIngredients !== [] && (bool) preg_match(
            '/\b(?:what\s+(?:can\s+i|i\s+can)\s+(?:make|cook)\s+with|(?:find|show|give)\s+me\b.{0,80}\b(?:with|using)|recipes?\s+(?:with|using))\b/iu',
            $normalized,
        );

        if ($startsIngredientRequest) {
            $payload = array_merge($this->fallbackResponse(), $this->extractConstraints($normalized), [
                'recipe_name' => '',
                'ingredients' => $latestIngredients,
                'ready' => $explicitSearch,
                'search_mode' => 'ingredients',
                'intent' => $explicitSearch ? 'search' : 'refine',
                'reset_context' => true,
            ]);
            $payload['msg'] = $explicitSearch
                ? 'Great - I am searching for recipes that use '.implode(', ', $latestIngredients).'.'
                : $this->draftReply($payload);

            return $payload;
        }

        if ($priorRecipe !== ''
            && ($explicitSearch || $this->isContextualAnswer($normalized) || $constraints !== $this->emptyConstraints() || $modifiers !== [])) {
            $payload = array_merge($this->fallbackResponse(), $constraints, [
                'recipe_name' => $priorRecipe,
                'ingredients' => $modifiers,
                'ready' => $explicitSearch,
                'search_mode' => 'recipe_name',
            ]);

            $payload['msg'] = $explicitSearch
                ? "Great - I am searching for {$priorRecipe} recipes now."
                : $this->draftReply($payload);

            return $payload;
        }

        if ($latestIngredients !== [] || ($explicitSearch && $priorIngredients !== [])) {
            $ingredients = $latestIngredients !== [] ? $latestIngredients : $priorIngredients;
            $payload = array_merge($this->fallbackResponse(), $constraints, [
                'ingredients' => $ingredients,
                'ready' => $explicitSearch,
                'search_mode' => 'ingredients',
            ]);
            $payload['msg'] = $explicitSearch
                ? 'Great - I am searching for recipes that use those ingredients now.'
                : $this->draftReply($payload);

            return $payload;
        }

        $recipeName = $this->extractRecipeName($normalized);
        if ($recipeName !== '') {
            $payload = array_merge($this->fallbackResponse(), $this->extractConstraints($normalized), [
                'recipe_name' => $recipeName,
                'ingredients' => $this->extractLooseFoodModifiers($normalized),
                'ready' => $explicitSearch,
                'search_mode' => 'recipe_name',
            ]);
            $payload['msg'] = $explicitSearch
                ? "Great - I am searching for {$recipeName} recipes now."
                : $this->draftReply($payload);

            return $payload;
        }

        if ($priorRecipe === '' && $this->isContextualAnswer($normalized)) {
            return $this->fallbackResponse('Tell me the dish you want, or list the ingredients you have.');
        }

        return null;
    }

    private function lastRecipeName(array $context): string
    {
        foreach (array_reverse(array_slice($context, -20)) as $message) {
            if (($message['role'] ?? '') !== 'user') {
                continue;
            }

            $text = $this->normalizeFoodTypos((string) ($message['text'] ?? ''));
            if ($this->extractIngredients($text) !== []) {
                continue;
            }

            $modifiers = $this->extractLooseFoodModifiers($text);
            if (count($modifiers) >= 2
                && ! preg_match('/\b(?:pizza|pasta|burger|soup|salad|curry|taco|sandwich|cake|bread|omelette|lasagna|alfredo|risotto|steak)\b/iu', $text)) {
                continue;
            }

            $recipeName = $this->extractRecipeName($text);
            if ($recipeName !== '' && ! $this->isGenericDishName($recipeName)) {
                return $recipeName;
            }
        }

        return '';
    }

    private function lastIngredients(array $context): array
    {
        foreach (array_reverse(array_slice($context, -20)) as $message) {
            if (($message['role'] ?? '') !== 'user') {
                continue;
            }

            $ingredients = $this->extractIngredients(
                $this->normalizeFoodTypos((string) ($message['text'] ?? '')),
            );
            if ($ingredients !== []) {
                return $ingredients;
            }
        }

        return [];
    }

    private function extractLooseFoodModifiers(string $text): array
    {
        $known = [
            'pepperoni', 'tomato', 'cheese', 'mozzarella', 'mushroom', 'onion', 'garlic', 'olive',
            'chicken', 'beef', 'pork', 'sausage', 'bacon', 'ham', 'tuna', 'salmon', 'shrimp',
            'rice', 'pasta', 'potato', 'spinach', 'broccoli', 'pepper', 'basil', 'pineapple',
        ];
        $lower = mb_strtolower($this->normalizeFoodTypos($text));
        $found = [];
        foreach ($known as $food) {
            if (preg_match('/\b'.preg_quote($food, '/').'s?\b/u', $lower)) {
                $found[] = $food;
            }
        }

        return $found;
    }

    private function isContextualAnswer(string $text): bool
    {
        $normalized = mb_strtolower(trim($text, " \t\n\r\0\x0B.!?"));

        return (bool) preg_match(
            '/^(?:yes|yeah|yep|sure|okay|ok|anything|whatever|surprise me|no|nope|nothing|nothing specific|no nothing specific)$/u',
            $normalized,
        );
    }

    private function normalizeFoodTypos(string $text): string
    {
        $replacements = [
            '/\b(?:checkin|chiken|chikcen|chikken)\b/iu' => 'chicken',
            '/\bwana\b/iu' => 'want to',
            '/\b(?:sugested|sugggested)\b/iu' => 'suggested',
            '/\b(?:sugest|sugestt|suggst)\b/iu' => 'suggest',
            '/\bnoo+\b/iu' => 'no',
            '/\b(?:chess|chesse|chees)\b/iu' => 'cheese',
            '/\b(?:paperoniy|paperoni|peperoni|pepperoney)\b/iu' => 'pepperoni',
            '/\b(?:tomatos|tomatoe)\b/iu' => 'tomato',
            '/\bspicific\b/iu' => 'specific',
            '/\bvegitarian\b/iu' => 'vegetarian',
            '/\b(?:deseart|desertt|desert)\b/iu' => 'dessert',
            '/\b(?:piza|pizzza)\b/iu' => 'pizza',
        ];

        return preg_replace(array_keys($replacements), array_values($replacements), $text) ?? $text;
    }

    private function suggestionIdeas(?string $ingredient): array
    {
        $ideas = match (mb_strtolower((string) $ingredient)) {
            'chicken' => [
                'chicken stir-fry',
                'chicken fajitas',
                'creamy chicken pasta',
                'lemon herb chicken',
                'chicken curry',
                'chicken shawarma bowls',
            ],
            'beef' => ['beef tacos', 'beef and broccoli', 'beef stroganoff', 'kofta bowls', 'beef fried rice'],
            'salmon' => ['honey garlic salmon', 'salmon rice bowls', 'lemon salmon pasta', 'salmon tacos'],
            'pasta' => ['tomato basil pasta', 'creamy mushroom pasta', 'pesto chicken pasta', 'vegetable primavera'],
            default => ['chicken stir-fry', 'mushroom risotto', 'fish tacos', 'creamy tomato pasta', 'vegetable curry', 'salmon rice bowls'],
        };
        shuffle($ideas);

        return array_slice($ideas, 0, 3);
    }

    private function emptyConstraints(): array
    {
        return [
            'meal_type' => '',
            'cuisine' => '',
            'dietary_constraints' => [],
            'excluded_ingredients' => [],
            'max_ready_time' => null,
        ];
    }

    private function extractIngredients(string $text): array
    {
        $patterns = [
            '/(?:i\s+(?:have|got)|ingredients?\s*(?:are|:)|what\s+(?:can\s+i|i\s+can)\s+(?:make|cook)\s+with|something\s+(?:made\s+)?with|(?:recipes?|meals?|ideas?)\s+(?:with|using))\s+(.+)/iu',
        ];

        foreach ($patterns as $pattern) {
            if (! preg_match($pattern, $text, $matches)) {
                continue;
            }

            $candidate = preg_replace('/\b(?:for\s+)?(?:breakfast|lunch|dinner|snack|dessert)\b.*$/iu', '', $matches[1]);
            $parts = preg_split('/\s*(?:,|;|\+|\band\b)\s*/iu', (string) $candidate);
            $parts = array_map(function (string $item): string {
                $item = preg_replace('/^(?:and\s+)?(?:no|without|except|avoid)\s+.*/iu', '', trim($item));
                $item = preg_replace('/^\d+(?:\.\d+)?\s*(?:cups?|grams?|g|kg|ounces?|oz|pieces?|cloves?)?\s*(?:of\s+)?/iu', '', (string) $item);

                return $this->cleanString($item, 80);
            }, $parts ?: []);

            return array_slice(array_values(array_unique(array_filter($parts))), 0, 20);
        }

        return [];
    }

    private function extractRecipeName(string $text): string
    {
        if (preg_match('/^\s*\d{1,2}\s+(.+?)\s+recipes?\s*$/iu', trim($text), $counted)) {
            return $this->cleanDishName($counted[1]);
        }

        if (preg_match('/^\s*(?:please\s+)?search(?:\s+now)?\s+for\s+(.+?)\s+recipes?(?:\s+please)?[.!?]*\s*$/iu', trim($text), $searched)) {
            return $this->cleanDishName($searched[1]);
        }

        $patterns = [
            '/(?:recipe(?:s)?\s+(?:for|of)|how\s+(?:do|can)\s+i\s+(?:make|cook)|(?:make|cook)\s+(?:a\s+|an\s+)?|(?:find|show|give)\s+me\s+(?:a\s+|an\s+|some\s+)?(?:recipe(?:s)?\s+(?:for|of)\s+)?|i\s+(?:want|would\s+like|feel\s+like)\s+(?:to\s+(?:make|cook|eat)\s+)?)(.+)$/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, trim($text), $matches)) {
                return $this->cleanDishName($matches[1]);
            }
        }

        $plain = trim($text, " \t\n\r\0\x0B.!?");
        $foodWords = 'chicken|beef|pork|fish|salmon|tuna|shrimp|pasta|pizza|burger|soup|salad|rice|noodles|curry|tacos?|sandwich|cake|cookies?|bread|omelettes?|lasagna|alfredo|risotto|steak';
        if (str_word_count($plain) <= 7 && preg_match('/\b('.$foodWords.')\b/iu', $plain)) {
            return $this->cleanDishName($plain);
        }

        $wordCount = str_word_count($plain);
        $blockedShortPhrase = '/\b(?:i|me|my|you|your|we|our|they|this|that|what|why|how|who|can|could|would|should|is|are|am|do|does|did|yes+|no+|anything|nothing|hello|thanks?|please|plz|help|search|find|suggested|suggestion|surprise|italian|mexican|chinese|japanese|indian|thai|mediterranean|french|greek|korean|spanish|vegan|vegetarian|breakfast|lunch|dinner|snack|dessert)\b/iu';
        if ($wordCount >= 1
            && $wordCount <= 4
            && preg_match('/^[\pL][\pL\pM\s\'’-]*$/u', $plain)
            && ! preg_match($blockedShortPhrase, $plain)) {
            return $this->cleanDishName($plain);
        }

        return '';
    }

    private function cleanDishName(string $value): string
    {
        $value = preg_replace('/\s+(?:in|under|within)\s+\d+\s*(?:minutes?|mins?|hours?|hrs?).*$/iu', '', trim($value));
        $value = preg_replace('/\s+(?:without|except|but\s+no|and\s+no)\s+.+$/iu', '', (string) $value);
        $value = preg_replace('/\s+(?:any\s+)?suggestions?.*$/iu', '', (string) $value);
        $value = preg_replace('/\b(?:please|plz|yes+|yeah|yep|okay|ok)\b/iu', ' ', (string) $value);
        $words = preg_split('/\s+/u', trim((string) $value)) ?: [];
        $seen = [];
        $words = array_values(array_filter($words, function (string $word) use (&$seen): bool {
            $key = mb_strtolower(trim($word, " ,.!?"));
            if ($key === '' || isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;

            return true;
        }));
        $value = implode(' ', $words);

        return $this->cleanString(trim((string) $value, " \t\n\r\0\x0B.!?"), 160);
    }

    private function extractConstraints(string $text): array
    {
        $lower = mb_strtolower($text);
        $mealType = '';
        foreach (['breakfast', 'lunch', 'dinner', 'snack', 'dessert', 'appetizer', 'main course'] as $candidate) {
            if (preg_match('/\b'.preg_quote($candidate, '/').'\b/u', $lower)) {
                $mealType = $candidate;
                break;
            }
        }

        $cuisine = '';
        foreach (['italian', 'mexican', 'chinese', 'japanese', 'indian', 'thai', 'mediterranean', 'french', 'greek', 'korean', 'spanish', 'middle eastern'] as $candidate) {
            if (preg_match('/\b'.preg_quote($candidate, '/').'\b/u', $lower)) {
                $cuisine = ucfirst($candidate);
                break;
            }
        }

        $diets = [];
        foreach (['vegetarian', 'vegan', 'gluten free', 'ketogenic', 'paleo', 'pescetarian', 'whole30'] as $candidate) {
            if (preg_match('/\b'.preg_quote($candidate, '/').'\b/u', $lower)) {
                $diets[] = $candidate;
            }
        }

        $excluded = [];
        if (preg_match('/\b(?:without|except|avoid|but\s+no|no)\s+([^.;]+)/iu', $text, $matches)) {
            $excluded = preg_split('/\s*(?:,|;|\band\b)\s*/iu', $matches[1]) ?: [];
            $excluded = $this->cleanStringArray($excluded);
        }

        $maxTime = null;
        if (preg_match('/\b(?:in|under|within|max(?:imum)?\s*)\s*(\d+)\s*(minutes?|mins?|hours?|hrs?)\b/iu', $text, $matches)) {
            $maxTime = (int) $matches[1];
            if (str_starts_with(mb_strtolower($matches[2]), 'hour') || str_starts_with(mb_strtolower($matches[2]), 'hr')) {
                $maxTime *= 60;
            }
            $maxTime = min(600, max(1, $maxTime));
        }

        return [
            'meal_type' => $mealType,
            'cuisine' => $cuisine,
            'dietary_constraints' => $diets,
            'excluded_ingredients' => $excluded,
            'max_ready_time' => $maxTime,
        ];
    }

    private function isClearlyConversation(string $text): bool
    {
        $normalized = mb_strtolower(trim($text, " \t\n\r\0\x0B.!?"));

        return (bool) preg_match(
            '/^(?:hi|hello|hey|hello\s+there|good\s+(?:morning|afternoon|evening)|thanks?|thank\s+you|cool|great|how\s+are\s+you|who\s+are\s+you|what\s+can\s+you\s+do)$/u',
            $normalized,
        );
    }

    private function isUsageQuestion(string $text): bool
    {
        $normalized = mb_strtolower($text);

        return (bool) preg_match(
            '/\b(?:how\s+(?:can|do)\s+i\s+(?:use|talk\s+to)|how\s+(?:do|does)\s+(?:you|cooksy)\s+work|what\s+can\s+(?:you|cooksy)\s+do|help\s+me\s+use)\b/u',
            $normalized,
        );
    }

    private function conversationReply(string $text): string
    {
        $normalized = mb_strtolower($text);
        if ($this->isUsageQuestion($text)) {
            return "Tell me a dish or your ingredients, add preferences while we chat, then say 'search now' when you want recipe results.";
        }
        if (str_contains($normalized, 'thank')) {
            return "You're welcome! We can keep chatting, and I will only search when you ask me to.";
        }
        if (preg_match('/\b(?:no|no\s+no)\b/u', trim($normalized))) {
            return 'No problem. Tell me what you would like to cook when you are ready.';
        }

        return 'Hi there! What would you like to cook today?';
    }

    private function draftReply(array $payload): string
    {
        if (($payload['search_mode'] ?? '') === 'recipe_name' && ($payload['recipe_name'] ?? '') !== '') {
            $dish = (string) $payload['recipe_name'];
            $details = array_values(array_filter([
                ($payload['cuisine'] ?? '') !== '' ? $payload['cuisine'].' style' : '',
                ($payload['ingredients'] ?? []) !== [] ? 'with '.implode(', ', array_slice($payload['ingredients'], 0, 4)) : '',
            ]));
            $summary = $details === [] ? $dish : $dish.' '.implode(' ', $details);

            return "I have {$summary}. Should I search for recipes now?";
        }

        if (($payload['search_mode'] ?? '') === 'ingredients' && ($payload['ingredients'] ?? []) !== []) {
            $ingredients = implode(', ', array_slice($payload['ingredients'], 0, 4));

            return "I have {$ingredients}. Should I search for recipes now?";
        }

        return "Keep telling me what you want, then say 'search now' when you are ready.";
    }

    private function withConversationContext(string $userInput, array $context, ?array $draft = null): string
    {
        if ($context === [] && ! $draft) {
            return $userInput;
        }

        $lines = [];
        if ($draft) {
            $lines[] = 'Current structured draft: '.json_encode($draft, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $lines[] = 'Conversation so far:';
        foreach (array_slice($context, -20) as $message) {
            $role = ($message['role'] ?? '') === 'assistant' ? 'Cooksy' : 'User';
            $text = $this->cleanString($message['text'] ?? '', 1000);
            if ($text !== '') {
                $lines[] = "{$role}: {$text}";
            }
        }

        $lines[] = "Latest user message: {$userInput}";
        $lines[] = "Update the draft from the full conversation. Search only if the latest message explicitly asks to search/find/show recipes, or confirms Cooksy's direct search question.";

        return implode("\n", $lines);
    }

    private function decodeJsonObject(string $rawText): ?array
    {
        $cleaned = trim(str_replace(['```json', '```'], '', $rawText));
        $startIndex = strpos($cleaned, '{');
        $endIndex = strrpos($cleaned, '}');
        if ($startIndex === false || $endIndex === false || $endIndex < $startIndex) {
            return null;
        }

        $parsed = json_decode(substr($cleaned, $startIndex, $endIndex - $startIndex + 1), true);

        return is_array($parsed) ? $parsed : null;
    }

    private function isJsonObject(string $rawText): bool
    {
        return $this->decodeJsonObject($rawText) !== null;
    }

    private function cleanString(mixed $value, int $maxLength): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        return mb_substr(trim(strip_tags((string) $value)), 0, $maxLength);
    }

    private function cleanStringArray(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $items = array_map(fn ($item) => $this->cleanString($item, 80), $value);

        return array_slice(array_values(array_unique(array_filter($items))), 0, 20);
    }

    private function failureReason(int $status): string
    {
        return match (true) {
            $status === 429 => 'quota',
            $status >= 500 => 'provider_unavailable',
            $status === 401 || $status === 403 => 'configuration',
            default => 'provider_error',
        };
    }

    private function geminiCooldownKey(?string $model = null): string
    {
        return 'cooksy.ai.gemini.cooldown.'.hash('sha256', $model ?: (string) config('services.gemini.model'));
    }

    private function rememberProviderFailure(string $key, string $reason): void
    {
        $seconds = match ($reason) {
            'quota' => 300,
            'provider_unavailable', 'network' => 60,
            'configuration' => 600,
            default => 30,
        };

        Cache::put($key, $reason, now()->addSeconds($seconds));
    }

    private function fallbackResponse(string $message = 'Tell me a dish you want or the ingredients you have.'): array
    {
        return [
            'recipe_name' => '',
            'ingredients' => [],
            'meal_type' => '',
            'cuisine' => '',
            'dietary_constraints' => [],
            'excluded_ingredients' => [],
            'max_ready_time' => null,
            'msg' => $message,
            'ready' => false,
            'search_mode' => '',
            'intent' => 'chat',
            'reset_context' => false,
            'result_limit' => null,
        ];
    }
}
