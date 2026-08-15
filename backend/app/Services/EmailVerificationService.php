<?php

namespace App\Services;

use App\Exceptions\EmailDeliveryNotConfiguredException;
use App\Models\User;
use App\Notifications\EmailVerificationCodeNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class EmailVerificationService
{
    public const EXPIRES_IN_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public function __construct(private readonly BrevoEmailService $brevoEmail) {}

    public function assertDeliveryConfigured(): void
    {
        $mailer = (string) config('mail.default', 'log');

        if (app()->environment('testing') && $mailer === 'array') {
            return;
        }

        if (in_array($mailer, ['log', 'array'], true)) {
            throw new EmailDeliveryNotConfiguredException;
        }

        $from = strtolower(trim((string) config('mail.from.address')));
        if ($from === '' || str_ends_with($from, '@example.com') || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            throw new EmailDeliveryNotConfiguredException;
        }

        if ($mailer === 'brevo' && trim((string) config('services.brevo.api_key')) === '') {
            throw new EmailDeliveryNotConfiguredException;
        }

        if ($mailer === 'smtp') {
            $smtp = config('mail.mailers.smtp', []);
            $host = strtolower(trim((string) ($smtp['host'] ?? '')));
            $password = trim((string) ($smtp['password'] ?? ''));

            if ($host === '' || in_array($host, ['127.0.0.1', 'localhost'], true) || $password === '') {
                throw new EmailDeliveryNotConfiguredException;
            }
        }

        if ($mailer === 'resend' && trim((string) config('services.resend.key')) === '') {
            throw new EmailDeliveryNotConfiguredException;
        }
    }

    public function issue(User $user): void
    {
        $this->assertDeliveryConfigured();

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $user->emailVerificationCode()->delete();
        $user->emailVerificationCode()->create([
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(self::EXPIRES_IN_MINUTES),
            'attempts' => 0,
            'sent_at' => now(),
        ]);

        if (config('mail.default') === 'brevo') {
            $this->brevoEmail->sendVerificationCode($user, $code, self::EXPIRES_IN_MINUTES);

            return;
        }

        $user->notify(new EmailVerificationCodeNotification($code, self::EXPIRES_IN_MINUTES));
    }

    public function verify(User $user, string $code): void
    {
        $verification = $user->emailVerificationCode()->first();

        if (! $verification) {
            throw ValidationException::withMessages([
                'code' => 'This verification code is no longer valid. Request a new code.',
            ]);
        }

        if ($verification->expires_at->isPast()) {
            $verification->delete();

            throw ValidationException::withMessages([
                'code' => 'This verification code has expired. Request a new code.',
            ]);
        }

        if ($verification->attempts >= self::MAX_ATTEMPTS) {
            $verification->delete();

            throw ValidationException::withMessages([
                'code' => 'Too many incorrect attempts. Request a new code.',
            ]);
        }

        if (! Hash::check($code, $verification->code_hash)) {
            $verification->increment('attempts');

            if ($verification->attempts >= self::MAX_ATTEMPTS) {
                $verification->delete();
            }

            throw ValidationException::withMessages([
                'code' => 'The verification code is incorrect.',
            ]);
        }

        $user->markEmailAsVerified();
        $verification->delete();
    }
}
