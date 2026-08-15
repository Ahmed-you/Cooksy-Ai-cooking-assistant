<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BrevoEmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'brevo',
            'mail.from.address' => 'verify@cooksy.test',
            'mail.from.name' => 'Cooksy',
            'services.brevo.api_key' => 'test-brevo-key',
            'services.brevo.endpoint' => 'https://api.brevo.com/v3/smtp/email',
            'services.brevo.connect_timeout' => 1,
            'services.brevo.timeout' => 2,
            'services.brevo.attempts' => 2,
        ]);
    }

    public function test_registration_sends_the_verification_code_through_brevo_https(): void
    {
        Http::fake([
            'api.brevo.com/*' => Http::response(['messageId' => '<cooksy-test@brevo>'], 201),
        ]);

        $this->postJson('/api/register', $this->registrationPayload())
            ->assertCreated()
            ->assertJsonPath('verification_required', true);

        $user = User::where('email', 'new-cook@example.net')->firstOrFail();
        $this->assertNotNull($user->emailVerificationCode()->first());

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return $request->url() === 'https://api.brevo.com/v3/smtp/email'
                && $request->hasHeader('api-key', 'test-brevo-key')
                && data_get($payload, 'sender.email') === 'verify@cooksy.test'
                && data_get($payload, 'to.0.email') === 'new-cook@example.net'
                && data_get($payload, 'subject') === 'Your Cooksy verification code'
                && preg_match('/\b\d{6}\b/', (string) data_get($payload, 'htmlContent')) === 1;
        });
    }

    public function test_brevo_temporarily_failed_requests_are_retried_once(): void
    {
        Http::fakeSequence('api.brevo.com/*')
            ->push(['message' => 'temporary failure'], 500)
            ->push(['messageId' => '<cooksy-retry@brevo>'], 201);

        $this->postJson('/api/register', $this->registrationPayload())->assertCreated();

        Http::assertSentCount(2);
    }

    public function test_brevo_requires_an_api_key_and_valid_sender_before_creating_an_account(): void
    {
        Http::fake();
        config(['services.brevo.api_key' => '']);

        $this->postJson('/api/register', $this->registrationPayload())
            ->assertStatus(503)
            ->assertJsonPath('code', 'EMAIL_DELIVERY_NOT_CONFIGURED');

        $this->assertDatabaseMissing('users', ['email' => 'new-cook@example.net']);
        Http::assertNothingSent();

        config([
            'services.brevo.api_key' => 'test-brevo-key',
            'mail.from.address' => 'not-an-email',
        ]);

        $this->postJson('/api/register', $this->registrationPayload())
            ->assertStatus(503)
            ->assertJsonPath('code', 'EMAIL_DELIVERY_NOT_CONFIGURED');

        $this->assertDatabaseMissing('users', ['email' => 'new-cook@example.net']);
        Http::assertNothingSent();
    }

    private function registrationPayload(): array
    {
        return [
            'name' => 'New Cook',
            'email' => 'new-cook@example.net',
            'password' => 'cooksy123',
            'password_confirmation' => 'cooksy123',
        ];
    }
}
