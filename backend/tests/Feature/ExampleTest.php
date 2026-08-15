<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\EmailVerificationCodeNotification;
use App\Services\GeminiService;
use App\Services\SpoonacularService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery\MockInterface;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://localhost:5173');
    }

    public function test_registration_reports_when_real_email_delivery_is_not_configured(): void
    {
        config([
            'mail.default' => 'log',
            'mail.from.address' => 'hello@example.com',
        ]);

        $this->postJson('/api/register', [
            'name' => 'Mail Tester',
            'email' => 'mail-tester@example.com',
            'password' => 'cooksy123',
            'password_confirmation' => 'cooksy123',
        ])->assertStatus(503)
            ->assertJsonPath('code', 'EMAIL_DELIVERY_NOT_CONFIGURED');

        $this->assertDatabaseMissing('users', ['email' => 'mail-tester@example.com']);
    }

    public function test_registration_profile_favorites_and_logout_flow(): void
    {
        Notification::fake();
        $register = $this->postJson('/api/register', [
            'name' => 'Cooksy Tester',
            'email' => 'tester@example.com',
            'password' => 'cooksy123',
            'password_confirmation' => 'cooksy123',
        ]);

        $register
            ->assertCreated()
            ->assertJsonPath('email', 'tester@example.com')
            ->assertJsonPath('verification_required', true);
        $this->assertGuest();

        $user = User::where('email', 'tester@example.com')->firstOrFail();
        $code = $this->verificationCodeFor($user);
        $this->postJson('/api/email/verify', [
            'email' => $user->email,
            'code' => $code,
        ])->assertOk()
            ->assertJsonPath('user.email_verified', true);
        $this->assertAuthenticated();

        $this->putJson('/api/profile', [
            'name' => 'Cooksy Tester',
            'email' => 'tester@example.com',
            'preferred_cuisine' => 'Italian',
            'max_calories' => 650,
        ])->assertOk()
            ->assertJsonPath('profile.preferred_cuisine', 'Italian')
            ->assertJsonPath('profile.max_calories', 650);

        $this->postJson('/api/favorites', [
            'recipe_id' => 716429,
            'title' => 'Pasta with Garlic',
            'image' => 'https://example.com/pasta.jpg',
        ])->assertCreated();

        $this->getJson('/api/favorites')
            ->assertOk()
            ->assertJsonCount(1, 'favorites')
            ->assertJsonPath('favorites.0.recipe_id', 716429);

        $this->deleteJson('/api/favorites/716429')->assertOk();
        $this->getJson('/api/favorites')->assertJsonCount(0, 'favorites');

        $this->postJson('/api/logout')->assertOk();
        $this->assertGuest();
    }

    public function test_registration_can_retry_an_existing_unverified_account(): void
    {
        Notification::fake();
        $user = User::factory()->create([
            'name' => 'First Attempt',
            'email' => 'retry@example.com',
            'email_verified_at' => null,
        ]);

        $this->postJson('/api/register', [
            'name' => 'Retry User',
            'email' => 'retry@example.com',
            'password' => 'updated123',
            'password_confirmation' => 'updated123',
        ])->assertCreated()
            ->assertJsonPath('verification_required', true);

        $this->assertDatabaseCount('users', 1);
        $this->assertSame('Retry User', $user->fresh()->name);
        Notification::assertSentTo($user, EmailVerificationCodeNotification::class);
    }

    public function test_protected_features_require_authentication(): void
    {
        $this->getJson('/api/favorites')->assertUnauthorized();
        $this->getJson('/api/profile')->assertUnauthorized();
        $this->getJson('/api/recent-searches')->assertUnauthorized();
    }

    public function test_search_returns_normalized_contract_and_records_history(): void
    {
        $this->actingAs(User::factory()->create([
            'name' => 'Search Tester',
            'email' => 'search@example.com',
        ]));

        $this->mock(GeminiService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('analyze')->once()->with('quick Italian pasta')->andReturn([
                'recipe_name' => 'pasta',
                'ingredients' => [],
                'meal_type' => 'dinner',
                'cuisine' => 'Italian',
                'dietary_constraints' => [],
                'excluded_ingredients' => [],
                'max_ready_time' => 30,
                'msg' => 'Here are quick Italian pasta recipes.',
                'ready' => true,
                'search_mode' => 'recipe_name',
            ]);
        });

        $this->mock(SpoonacularService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('search')->once()->andReturn([
                'recipes' => [[
                    'id' => 42,
                    'title' => 'Fast Pasta',
                    'image' => null,
                    'ready_in_minutes' => 20,
                ]],
                'total' => 1,
            ]);
        });

        $this->postJson('/api/search', [
            'message' => 'quick Italian pasta',
            'filters' => ['max_calories' => 700],
        ])->assertOk()
            ->assertJsonPath('recipes.0.id', 42)
            ->assertJsonPath('meta.count', 1)
            ->assertJsonPath('meta.filters.max_calories', 700);

        $this->getJson('/api/recent-searches')
            ->assertOk()
            ->assertJsonPath('recent_searches.0.query', 'quick Italian pasta');
    }

    public function test_conversation_does_not_run_a_recipe_search_or_record_history(): void
    {
        $this->actingAs(User::factory()->create([
            'name' => 'Conversation Tester',
            'email' => 'conversation@example.com',
        ]));

        $this->mock(GeminiService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('analyze')->once()->with('Hello')->andReturn([
                'recipe_name' => '',
                'ingredients' => [],
                'meal_type' => '',
                'cuisine' => '',
                'dietary_constraints' => [],
                'excluded_ingredients' => [],
                'max_ready_time' => null,
                'msg' => 'Hi there! What would you like to cook today?',
                'ready' => false,
                'search_mode' => '',
            ]);
        });

        $this->mock(SpoonacularService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('search');
        });

        $this->postJson('/api/search', ['message' => 'Hello'])
            ->assertOk()
            ->assertJsonPath('extraction.ready', false)
            ->assertJsonPath('recipes', [])
            ->assertJsonPath('meta.total', 0);

        $this->getJson('/api/recent-searches')
            ->assertOk()
            ->assertJsonCount(0, 'recent_searches');
    }

    public function test_follow_up_message_uses_the_existing_conversation_context(): void
    {
        $context = [
            ['role' => 'user', 'text' => 'I have chicken, pasta, tomatoes, and garlic.'],
            ['role' => 'assistant', 'text' => 'What kind of meal are you looking for?'],
        ];

        $this->mock(GeminiService::class, function (MockInterface $mock) use ($context): void {
            $mock->shouldReceive('analyze')->once()->with('Dinner', $context)->andReturn([
                'recipe_name' => '',
                'ingredients' => ['chicken', 'pasta', 'tomatoes', 'garlic'],
                'meal_type' => 'dinner',
                'cuisine' => '',
                'dietary_constraints' => [],
                'excluded_ingredients' => [],
                'max_ready_time' => null,
                'msg' => 'Here are some chicken pasta dinner ideas.',
                'ready' => true,
                'search_mode' => 'ingredients',
            ]);
        });

        $this->mock(SpoonacularService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('search')->once()->andReturn([
                'recipes' => [['id' => 91, 'title' => 'Chicken Tomato Pasta']],
                'total' => 1,
            ]);
        });

        $this->postJson('/api/search', [
            'message' => 'Dinner',
            'context' => $context,
        ])->assertOk()
            ->assertJsonPath('extraction.meal_type', 'dinner')
            ->assertJsonPath('recipes.0.id', 91);
    }

    public function test_search_validation_and_provider_failures_are_safe(): void
    {
        $this->postJson('/api/search', ['message' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('message');

        $this->mock(GeminiService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('analyze')->once()->andReturn([
                'recipe_name' => 'soup',
                'ingredients' => [],
                'meal_type' => '',
                'cuisine' => '',
                'dietary_constraints' => [],
                'excluded_ingredients' => [],
                'max_ready_time' => null,
                'msg' => 'Searching for soup.',
                'ready' => true,
                'search_mode' => 'recipe_name',
            ]);
        });

        $this->mock(SpoonacularService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('search')->once()->andThrow(new \RuntimeException('provider secret'));
        });

        $this->postJson('/api/search', ['message' => 'soup'])
            ->assertStatus(502)
            ->assertJsonMissing(['message' => 'provider secret'])
            ->assertJsonPath('meta.retryable', true);
    }

    public function test_unverified_accounts_cannot_login_and_codes_are_single_use(): void
    {
        Notification::fake();
        $this->postJson('/api/register', [
            'name' => 'Verification Tester',
            'email' => 'verify@example.com',
            'password' => 'cooksy123',
            'password_confirmation' => 'cooksy123',
        ])->assertCreated();

        $user = User::where('email', 'verify@example.com')->firstOrFail();
        $code = $this->verificationCodeFor($user);

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'cooksy123',
        ])->assertForbidden()
            ->assertJsonPath('code', 'EMAIL_UNVERIFIED');

        $this->actingAs($user)
            ->getJson('/api/favorites')
            ->assertForbidden();

        $this->postJson('/api/email/verify', [
            'email' => $user->email,
            'code' => '111111',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        $this->postJson('/api/email/verify', [
            'email' => $user->email,
            'code' => $code,
        ])->assertOk();

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertDatabaseMissing('email_verification_codes', ['user_id' => $user->id]);
    }

    public function test_expired_verification_codes_are_rejected(): void
    {
        Notification::fake();
        $this->postJson('/api/register', [
            'name' => 'Expired Tester',
            'email' => 'expired@example.com',
            'password' => 'cooksy123',
            'password_confirmation' => 'cooksy123',
        ])->assertCreated();

        $user = User::where('email', 'expired@example.com')->firstOrFail();
        $code = $this->verificationCodeFor($user);
        $user->emailVerificationCode()->update(['expires_at' => now()->subMinute()]);

        $this->postJson('/api/email/verify', [
            'email' => $user->email,
            'code' => $code,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('code');
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_google_callback_creates_a_verified_session(): void
    {
        config([
            'app.frontend_url' => 'http://localhost:5173',
            'services.google.client_id' => 'test-client',
            'services.google.client_secret' => 'test-secret',
            'services.google.redirect' => 'http://localhost/auth/google/callback',
        ]);

        $googleUser = (new SocialiteUser)->map([
            'id' => 'google-123',
            'name' => 'Google Cook',
            'email' => 'google@example.com',
            'avatar' => 'https://example.com/avatar.jpg',
            'verified_email' => true,
        ]);
        Socialite::fake('google', $googleUser);

        $this->withSession(['google_auth_return_to' => '/favorites'])
            ->get('/auth/google/callback')
            ->assertRedirect('http://localhost:5173/auth/google/complete?returnTo=%2Ffavorites');

        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', [
            'email' => 'google@example.com',
            'google_id' => 'google-123',
        ]);
        $this->assertTrue(User::where('email', 'google@example.com')->firstOrFail()->hasVerifiedEmail());
    }

    private function verificationCodeFor(User $user): string
    {
        $code = '';
        Notification::assertSentTo(
            $user,
            EmailVerificationCodeNotification::class,
            function (EmailVerificationCodeNotification $notification) use (&$code): bool {
                $code = $notification->code;

                return true;
            },
        );

        return $code;
    }
}
