<?php

namespace Tests\Unit;

use App\Services\GeminiService;
use App\Services\SpoonacularService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_gemini_output_is_cleaned_and_validated(): void
    {
        $payload = (new GeminiService)->parse(<<<'JSON'
            ```json
            {
                "recipe_name": "<b>Chicken Alfredo</b>",
                "ingredients": ["chicken", "pasta", "chicken", ""],
                "meal_type": "dinner",
                "cuisine": "Italian",
                "dietary_constraints": ["high protein"],
                "excluded_ingredients": ["mushrooms"],
                "max_ready_time": 45,
                "msg": "I found a good match.",
                "ready": true,
                "search_mode": "recipe_name"
            }
            ```
            JSON);

        $this->assertTrue($payload['ready']);
        $this->assertSame('Chicken Alfredo', $payload['recipe_name']);
        $this->assertSame(['chicken', 'pasta'], $payload['ingredients']);
        $this->assertSame(45, $payload['max_ready_time']);
        $this->assertSame('recipe_name', $payload['search_mode']);
    }

    public function test_invalid_gemini_output_falls_back_safely(): void
    {
        $payload = (new GeminiService)->parse('not valid json');

        $this->assertFalse($payload['ready']);
        $this->assertSame('', $payload['search_mode']);
        $this->assertSame([], $payload['ingredients']);
    }

    public function test_obvious_ingredient_search_does_not_spend_ai_quota(): void
    {
        config([
            'services.gemini.api_key' => null,
            'services.gemini.model' => 'gemini-test',
            'services.openrouter.api_key' => null,
        ]);
        Http::fake();

        $payload = (new GeminiService)->analyze('Show me recipes with chicken, rice and tomatoes');

        $this->assertTrue($payload['ready']);
        $this->assertSame('ingredients', $payload['search_mode']);
        $this->assertSame(['chicken', 'rice', 'tomatoes'], $payload['ingredients']);
        $this->assertSame('local', $payload['_ai']['provider']);
        $this->assertSame('deterministic', $payload['_ai']['reason']);
        Http::assertNothingSent();
    }

    public function test_ingredient_request_replaces_an_old_dish_and_uses_ingredient_mode(): void
    {
        config(['services.gemini.api_key' => null]);
        Http::fake();
        $draft = [
            'recipe_name' => 'pizza',
            'ingredients' => [],
            'meal_type' => '',
            'cuisine' => '',
            'dietary_constraints' => [],
            'excluded_ingredients' => [],
            'max_ready_time' => null,
            'search_mode' => 'recipe_name',
        ];

        $payload = (new GeminiService)->analyze(
            'tell me what i can cook with chees + pasta + tomatos',
            [],
            $draft,
        );
        $params = (new SpoonacularService)->buildSearchParameters($payload);

        $this->assertTrue($payload['ready']);
        $this->assertTrue($payload['reset_context']);
        $this->assertSame('', $payload['recipe_name']);
        $this->assertSame(['cheese', 'pasta', 'tomato'], $payload['ingredients']);
        $this->assertSame('ingredients', $payload['search_mode']);
        $this->assertSame('cheese,pasta,tomato', $params['includeIngredients']);
        $this->assertArrayNotHasKey('query', $params);
        Http::assertNothingSent();
    }

    public function test_greeting_is_conversation_and_does_not_call_an_ai_provider(): void
    {
        config(['services.gemini.api_key' => null]);
        Http::fake();

        $payload = (new GeminiService)->analyze('Hello');

        $this->assertFalse($payload['ready']);
        $this->assertSame('', $payload['search_mode']);
        Http::assertNothingSent();
    }

    public function test_openrouter_is_used_after_gemini_quota_is_exhausted(): void
    {
        config([
            'services.gemini.api_key' => 'gemini-test-key',
            'services.gemini.model' => 'gemini-test',
            'services.gemini.fallback_model' => null,
            'services.openrouter.api_key' => 'openrouter-test-key',
            'services.openrouter.model' => 'openrouter/free',
        ]);
        $openRouterContent = json_encode([
            'recipe_name' => 'Chicken Alfredo',
            'ingredients' => [],
            'meal_type' => 'dinner',
            'cuisine' => 'Italian',
            'dietary_constraints' => [],
            'excluded_ingredients' => [],
            'max_ready_time' => 30,
            'msg' => 'I found a quick Chicken Alfredo.',
            'ready' => true,
            'search_mode' => 'recipe_name',
        ]);
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([], 429),
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => $openRouterContent]]],
            ], 200),
        ]);

        $payload = (new GeminiService)->analyze('Please search something appropriate for tonight');

        $this->assertTrue($payload['ready']);
        $this->assertSame('openrouter', $payload['_ai']['provider']);
        $this->assertTrue($payload['_ai']['degraded']);
    }

    public function test_named_dish_stays_in_chat_until_user_authorizes_search(): void
    {
        config(['services.gemini.api_key' => null]);
        Http::fake();

        $payload = (new GeminiService)->analyze('Pizza');

        $this->assertFalse($payload['ready']);
        $this->assertSame('recipe_name', $payload['search_mode']);
        $this->assertSame('Pizza', $payload['recipe_name']);
        $this->assertStringContainsString('search for recipes now', mb_strtolower($payload['msg']));
        Http::assertNothingSent();
    }

    public function test_short_unlisted_dish_name_becomes_a_draft_without_ai(): void
    {
        config(['services.gemini.api_key' => null]);
        Http::fake();

        $payload = (new GeminiService)->analyze('Beef stroganoff');

        $this->assertFalse($payload['ready']);
        $this->assertSame('Beef stroganoff', $payload['recipe_name']);
        $this->assertSame('deterministic', $payload['_ai']['reason']);
        Http::assertNothingSent();
    }

    public function test_short_follow_ups_reuse_the_dish_and_correct_food_typos(): void
    {
        config(['services.gemini.api_key' => null]);
        Http::fake();
        $context = [
            ['role' => 'user', 'text' => 'I want pizza'],
            ['role' => 'assistant', 'text' => 'Do you have any topping preferences?'],
        ];

        $yes = (new GeminiService)->analyze('yes', $context);
        $anything = (new GeminiService)->analyze('no nothing spicific', $context);
        $cuisine = (new GeminiService)->analyze('italian', $context);
        $toppings = (new GeminiService)->analyze('paperoniy tomato chees', $context);

        foreach ([$yes, $anything, $cuisine, $toppings] as $payload) {
            $this->assertFalse($payload['ready']);
            $this->assertSame('recipe_name', $payload['search_mode']);
            $this->assertSame('pizza', mb_strtolower($payload['recipe_name']));
        }
        $this->assertSame('Italian', $cuisine['cuisine']);
        $this->assertSame(['pepperoni', 'tomato', 'cheese'], $toppings['ingredients']);
        Http::assertNothingSent();
    }

    public function test_search_runs_only_after_explicit_permission_and_remembers_the_draft(): void
    {
        config(['services.gemini.api_key' => null]);
        Http::fake();
        $context = [
            ['role' => 'user', 'text' => 'I want pizza'],
            ['role' => 'assistant', 'text' => 'What toppings would you like?'],
            ['role' => 'user', 'text' => 'Italian'],
            ['role' => 'assistant', 'text' => 'Got it. Any toppings?'],
            ['role' => 'user', 'text' => 'paperoniy tomato chees'],
            ['role' => 'assistant', 'text' => 'I have pizza with pepperoni, tomato, and cheese. Should I search for recipes now?'],
        ];

        $payload = (new GeminiService)->analyze('yes', $context);

        $this->assertTrue($payload['ready']);
        $this->assertSame('recipe_name', $payload['search_mode']);
        $this->assertSame('pizza', mb_strtolower($payload['recipe_name']));
        $this->assertSame('Italian', $payload['cuisine']);
        $this->assertSame(['pepperoni', 'tomato', 'cheese'], $payload['ingredients']);
        Http::assertNothingSent();
    }

    public function test_natural_confirmation_starts_the_pending_search(): void
    {
        config(['services.gemini.api_key' => null]);
        Http::fake();
        $context = [
            ['role' => 'user', 'text' => 'Suggest something quick'],
            ['role' => 'assistant', 'text' => 'How about Chicken Stir-fry? Would you like me to search for recipes?'],
        ];

        $payload = (new GeminiService)->analyze('Yes lets do that', $context, [
            'recipe_name' => 'Chicken Stir-fry',
            'ingredients' => [],
            'meal_type' => '',
            'cuisine' => '',
            'dietary_constraints' => [],
            'excluded_ingredients' => [],
            'max_ready_time' => 30,
            'search_mode' => 'recipe_name',
        ]);

        $this->assertTrue($payload['ready']);
        $this->assertSame('recipe_name', $payload['search_mode']);
        $this->assertSame('chicken stir-fry', mb_strtolower($payload['recipe_name']));
        Http::assertNothingSent();
    }

    public function test_abbreviated_yes_confirmation_starts_the_pending_search(): void
    {
        config(['services.gemini.api_key' => null]);
        Http::fake();
        $context = [
            ['role' => 'user', 'text' => 'There is a creamy dessert with melted sugar on top'],
            ['role' => 'assistant', 'text' => 'That sounds like Crème brûlée! Would you like me to search for recipes for it?'],
        ];

        $payload = (new GeminiService)->analyze('Yes plz', $context, [
            'recipe_name' => 'Crème brûlée',
            'ingredients' => [],
            'meal_type' => 'dessert',
            'cuisine' => 'French',
            'dietary_constraints' => [],
            'excluded_ingredients' => [],
            'max_ready_time' => null,
            'search_mode' => 'recipe_name',
        ]);

        $this->assertTrue($payload['ready']);
        $this->assertSame('recipe_name', $payload['search_mode']);
        $this->assertSame('crème brûlée', mb_strtolower($payload['recipe_name']));
        Http::assertNothingSent();
    }

    public function test_usage_questions_and_search_refusals_never_trigger_results(): void
    {
        config(['services.gemini.api_key' => 'test-key']);
        Http::fake();
        $context = [
            ['role' => 'user', 'text' => 'Pizza'],
            ['role' => 'assistant', 'text' => 'Should I search for recipes now?'],
        ];

        $usage = (new GeminiService)->analyze('Hello how can i use you as the book says', $context);
        $refusal = (new GeminiService)->analyze('no dont search imedatly', $context);

        $this->assertFalse($usage['ready']);
        $this->assertStringContainsString('say \'search now\'', mb_strtolower($usage['msg']));
        $this->assertFalse($refusal['ready']);
        $this->assertStringContainsString("won't search", mb_strtolower($refusal['msg']));
        Http::assertNothingSent();
    }

    public function test_offline_fallback_can_suggest_and_replace_an_unrelated_draft(): void
    {
        config(['services.gemini.api_key' => null]);
        $context = [
            ['role' => 'user', 'text' => 'Pizza'],
            ['role' => 'assistant', 'text' => 'Should I search for pizza recipes?'],
        ];

        $suggestion = (new GeminiService)->analyze("What is today's suggestion?", $context);
        $replacement = (new GeminiService)->analyze('No, I want something sweet', $context);

        $this->assertFalse($suggestion['ready']);
        $this->assertNotSame('pizza', mb_strtolower($suggestion['recipe_name']));
        $this->assertSame('suggest', $suggestion['intent']);
        $this->assertTrue($replacement['reset_context']);
        $this->assertSame('chocolate lava cake', $replacement['recipe_name']);
        $this->assertSame([], $replacement['ingredients']);
    }

    public function test_requested_recipe_count_is_passed_to_spoonacular(): void
    {
        config(['services.gemini.api_key' => null]);

        $payload = (new GeminiService)->analyze('10 piza recipes');
        $params = (new SpoonacularService)->buildSearchParameters($payload);

        $this->assertTrue($payload['ready']);
        $this->assertSame('pizza', mb_strtolower($payload['recipe_name']));
        $this->assertSame(10, $payload['result_limit']);
        $this->assertSame(10, $params['number']);
    }

    public function test_search_command_is_removed_from_the_recipe_query(): void
    {
        config(['services.gemini.api_key' => null]);

        $payload = (new GeminiService)->analyze('Search for pizza recipes');

        $this->assertTrue($payload['ready']);
        $this->assertSame('pizza', mb_strtolower($payload['recipe_name']));
    }

    public function test_misspelled_ingredient_suggestion_returns_real_dish_ideas_without_copying_input(): void
    {
        config(['services.gemini.api_key' => null]);

        $payload = (new GeminiService)->analyze('I wana cook something with checkin any suggestions');

        $this->assertFalse($payload['ready']);
        $this->assertSame('', $payload['recipe_name']);
        $this->assertSame(['chicken'], $payload['ingredients']);
        $this->assertSame('ingredients', $payload['search_mode']);
        $this->assertStringContainsString('Here are three dishes with chicken', $payload['msg']);
        $this->assertStringNotContainsString('something with checkin any suggestions', $payload['msg']);
    }

    public function test_filler_words_and_repeated_dish_names_do_not_pollute_the_draft_tag(): void
    {
        config(['services.gemini.api_key' => null]);

        $please = (new GeminiService)->analyze('pizza plz');
        $repeated = (new GeminiService)->parse(json_encode([
            'recipe_name' => 'Pizza yess pizza plz',
            'ingredients' => [],
            'meal_type' => '',
            'cuisine' => '',
            'dietary_constraints' => [],
            'excluded_ingredients' => [],
            'max_ready_time' => null,
            'msg' => 'Should I search?',
            'ready' => false,
            'search_mode' => 'recipe_name',
        ]));

        $this->assertSame('pizza', mb_strtolower($please['recipe_name']));
        $finalized = (new \ReflectionMethod(GeminiService::class, 'finalize'));
        $finalized->setAccessible(true);
        $clean = $finalized->invoke(new GeminiService, $repeated, 'pizza', [], 'gemini', false);
        $this->assertSame('pizza', mb_strtolower($clean['recipe_name']));
    }

    public function test_suggestion_context_survives_confirmation_and_natural_search_reference(): void
    {
        config(['services.gemini.api_key' => null]);
        $service = new GeminiService;
        $suggestion = $service->analyze('I want something else');
        $context = [
            ['role' => 'user', 'text' => 'I want something else'],
            ['role' => 'assistant', 'text' => $suggestion['msg']],
        ];

        $confirmation = $service->analyze('Yess', $context, $suggestion);
        $reference = $service->analyze('Noo search for what u sugested', $context, $suggestion);

        $this->assertTrue($confirmation['ready']);
        $this->assertSame($suggestion['recipe_name'], $confirmation['recipe_name']);
        $this->assertTrue($reference['ready']);
        $this->assertSame($suggestion['recipe_name'], $reference['recipe_name']);
        $this->assertNotSame('something else', mb_strtolower($reference['recipe_name']));
    }

    public function test_generic_flavor_craving_becomes_a_real_dish_suggestion(): void
    {
        config(['services.gemini.api_key' => null]);
        $service = new GeminiService;

        $suggestion = $service->analyze('I want something spicy');
        $confirmation = $service->analyze('Yes', [
            ['role' => 'user', 'text' => 'I want something spicy'],
            ['role' => 'assistant', 'text' => $suggestion['msg']],
        ], $suggestion);

        $this->assertFalse($suggestion['ready']);
        $this->assertSame('recipe_name', $suggestion['search_mode']);
        $this->assertNotSame('something spicy', mb_strtolower($suggestion['recipe_name']));
        $this->assertStringContainsString('Would you like me to search for recipes?', $suggestion['msg']);
        $this->assertTrue($confirmation['ready']);
        $this->assertSame($suggestion['recipe_name'], $confirmation['recipe_name']);
    }

    public function test_quota_failure_opens_a_short_circuit_instead_of_hitting_gemini_repeatedly(): void
    {
        config([
            'services.gemini.api_key' => 'test-key',
            'services.gemini.model' => 'gemini-cooldown-test',
            'services.gemini.fallback_model' => null,
            'services.openrouter.api_key' => null,
        ]);
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([], 429),
        ]);

        $first = (new GeminiService)->analyze('Could you help me decide on tonight’s plate?');
        $second = (new GeminiService)->analyze('Could you help me decide on tonight’s plate?');

        $this->assertFalse($first['ready']);
        $this->assertFalse($second['ready']);
        $this->assertSame('quota', $second['_ai']['reason']);
        Http::assertSentCount(1);
    }

    public function test_a_reaction_to_old_results_cannot_trigger_another_search(): void
    {
        config([
            'services.gemini.api_key' => 'test-key',
            'services.openrouter.api_key' => null,
        ]);
        $geminiContent = json_encode([
            'recipe_name' => 'Chicken Alfredo',
            'ingredients' => [],
            'meal_type' => '',
            'cuisine' => '',
            'dietary_constraints' => [],
            'excluded_ingredients' => [],
            'max_ready_time' => null,
            'msg' => 'Searching again.',
            'ready' => true,
            'search_mode' => 'recipe_name',
        ]);
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => $geminiContent]]]]],
            ], 200),
        ]);

        $payload = (new GeminiService)->analyze('That sounds good', [
            ['role' => 'user', 'text' => 'Find Chicken Alfredo'],
            ['role' => 'assistant', 'text' => 'Here are some recipes.'],
        ]);

        $this->assertFalse($payload['ready']);
        $this->assertSame('recipe_name', $payload['search_mode']);
    }

    public function test_spoonacular_results_are_normalized_for_the_frontend(): void
    {
        $service = new SpoonacularService;
        $summary = $service->normalizeRecipeSummary([
            'id' => '716429',
            'title' => 'Pasta with Garlic',
            'image' => 'https://example.com/pasta.jpg',
            'readyInMinutes' => '25',
            'servings' => 2,
            'vegetarian' => true,
            'nutrition' => ['nutrients' => [
                ['name' => 'Calories', 'amount' => 412.456],
            ]],
        ]);

        $this->assertSame(716429, $summary['id']);
        $this->assertSame(25, $summary['ready_in_minutes']);
        $this->assertSame(412.46, $summary['calories']);
        $this->assertTrue($summary['vegetarian']);

        $detail = $service->normalizeRecipeDetail([
            'id' => 716429,
            'title' => 'Pasta with Garlic',
            'summary' => '<p>A <strong>simple</strong> pasta.</p>',
            'extendedIngredients' => [[
                'id' => 11215,
                'name' => 'garlic',
                'original' => '2 cloves garlic',
                'amount' => 2,
                'unit' => 'cloves',
                'image' => 'garlic.png',
            ]],
            'analyzedInstructions' => [['steps' => [[
                'number' => 1,
                'step' => '<b>Boil</b> the pasta.',
                'ingredients' => [],
                'equipment' => [['id' => 404752, 'name' => 'pot']],
            ]]]],
        ]);

        $this->assertSame('A simple pasta.', $detail['summary']);
        $this->assertSame('https://spoonacular.com/cdn/ingredients_250x250/garlic.png', $detail['ingredients'][0]['image']);
        $this->assertSame('Boil the pasta.', $detail['instructions'][0]['step']);
    }

    public function test_spoonacular_builds_distinct_parameters_for_each_search_mode(): void
    {
        $service = new SpoonacularService;

        $byName = $service->buildSearchParameters([
            'search_mode' => 'recipe_name',
            'recipe_name' => 'Chicken Alfredo',
        ], ['cuisine' => 'Italian']);
        $this->assertSame('Chicken Alfredo', $byName['query']);
        $this->assertSame('Italian', $byName['cuisine']);
        $this->assertArrayNotHasKey('includeIngredients', $byName);

        $withToppings = $service->buildSearchParameters([
            'search_mode' => 'recipe_name',
            'recipe_name' => 'pizza',
            'ingredients' => ['pepperoni', 'tomato', 'cheese'],
        ]);
        $this->assertSame('pizza', $withToppings['query']);
        $this->assertSame('pepperoni,tomato,cheese', $withToppings['includeIngredients']);

        $byIngredients = $service->buildSearchParameters([
            'search_mode' => 'ingredients',
            'ingredients' => ['chicken', 'rice'],
        ], ['offset' => 24]);
        $this->assertSame('chicken,rice', $byIngredients['includeIngredients']);
        $this->assertSame('max-used-ingredients', $byIngredients['sort']);
        $this->assertSame(24, $byIngredients['offset']);
        $this->assertArrayNotHasKey('query', $byIngredients);
    }

    public function test_recipe_name_search_transliterates_diacritics_for_spoonacular(): void
    {
        $params = (new SpoonacularService)->buildSearchParameters([
            'search_mode' => 'recipe_name',
            'recipe_name' => 'Crème brûlée',
            'ingredients' => [],
        ]);

        $this->assertSame('Creme brulee', $params['query']);
    }

    public function test_spoonacular_broadens_an_overly_specific_zero_result_query(): void
    {
        config(['services.spoonacular.api_key' => 'test-key']);
        Http::fakeSequence()
            ->push(['results' => [], 'totalResults' => 0])
            ->push(['results' => [['id' => 5, 'title' => 'Mushroom Risotto']], 'totalResults' => 1]);

        $result = (new SpoonacularService)->search([
            'search_mode' => 'recipe_name',
            'recipe_name' => 'creamy mushroom risotto',
            'ingredients' => [],
        ]);

        $this->assertCount(1, $result['recipes']);
        $this->assertSame('mushroom risotto', $result['request']['parameters']['query']);
        Http::assertSentCount(2);
    }
}
