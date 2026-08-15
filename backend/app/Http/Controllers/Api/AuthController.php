<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\EmailDeliveryNotConfiguredException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\EmailVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

class AuthController extends Controller
{
    public function __construct(private readonly EmailVerificationService $emailVerification) {}

    public function register(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
        ]);

        $user = User::where('email', $validated['email'])->first();
        if ($user?->hasVerifiedEmail()) {
            throw ValidationException::withMessages([
                'email' => ['An account already exists for this email address.'],
            ]);
        }

        try {
            $this->emailVerification->assertDeliveryConfigured();
        } catch (EmailDeliveryNotConfiguredException) {
            return response()->json([
                'message' => 'Email delivery is not configured yet. Add the Brevo, Resend, or SMTP credentials, then try again.',
                'code' => 'EMAIL_DELIVERY_NOT_CONFIGURED',
            ], 503);
        }

        $user ??= new User;
        $user->forceFill([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
        ])->save();

        try {
            $this->emailVerification->issue($user);
        } catch (EmailDeliveryNotConfiguredException) {
            return response()->json([
                'message' => 'Email delivery is not configured yet. Add the Brevo, Resend, or SMTP credentials, then request a new code.',
                'code' => 'EMAIL_DELIVERY_NOT_CONFIGURED',
                'verification_required' => true,
                'email' => $user->email,
            ], 503);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => 'Your account was created, but the verification email could not be sent. Check the mail configuration and request a new code.',
                'verification_required' => true,
                'email' => $user->email,
            ], 503);
        }

        return response()->json([
            'message' => 'We sent a six-digit verification code to your email address.',
            'verification_required' => true,
            'email' => $user->email,
            'expires_in' => EmailVerificationService::EXPIRES_IN_MINUTES * 60,
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', strtolower($credentials['email']))->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return response()->json([
                'message' => 'The provided email or password is incorrect.',
            ], 422);
        }

        if (! $user->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'Verify your email address before signing in.',
                'code' => 'EMAIL_UNVERIFIED',
                'verification_required' => true,
                'email' => $user->email,
            ], 403);
        }

        Auth::guard('web')->login($user, true);

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        return response()->json(['user' => $this->userPayload($user)]);
    }

    public function verifyEmail(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ]);

        $user = User::where('email', strtolower($validated['email']))->first();

        if (! $user) {
            throw ValidationException::withMessages([
                'code' => 'The verification code is incorrect or expired.',
            ]);
        }

        if (! $user->hasVerifiedEmail()) {
            $this->emailVerification->verify($user, $validated['code']);
        }

        Auth::guard('web')->login($user, true);
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        return response()->json([
            'message' => 'Your email address has been verified.',
            'user' => $this->userPayload($user->fresh()),
        ]);
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);
        $email = strtolower($validated['email']);
        $rateLimitKey = 'email-verification:resend:'.hash('sha256', $email.'|'.$request->ip());

        if (RateLimiter::tooManyAttempts($rateLimitKey, 3)) {
            return response()->json([
                'message' => 'Please wait before requesting another verification code.',
                'retry_after' => RateLimiter::availableIn($rateLimitKey),
            ], 429);
        }

        RateLimiter::hit($rateLimitKey, 600);
        $user = User::where('email', $email)->first();

        if ($user && ! $user->hasVerifiedEmail()) {
            try {
                $this->emailVerification->issue($user);
            } catch (EmailDeliveryNotConfiguredException) {
                return response()->json([
                    'message' => 'Email delivery is not configured yet. Add the Resend or SMTP credentials to backend/.env, then try again.',
                    'code' => 'EMAIL_DELIVERY_NOT_CONFIGURED',
                ], 503);
            } catch (Throwable $exception) {
                report($exception);

                return response()->json([
                    'message' => 'The verification email could not be sent. Please try again later.',
                ], 503);
            }
        }

        return response()->json([
            'message' => 'If that address has an unverified Cooksy account, a new code has been sent.',
            'expires_in' => EmailVerificationService::EXPIRES_IN_MINUTES * 60,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
        Auth::forgetGuards();

        return response()->json(['message' => 'You have been signed out.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->userPayload($request->user())]);
    }

    private function userPayload(User $user): array
    {
        $user->loadMissing('preference');

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified' => $user->hasVerifiedEmail(),
            'avatar' => $user->avatar,
            'preferences' => [
                'preferred_cuisine' => $user->preference?->preferred_cuisine,
                'max_calories' => $user->preference?->max_calories,
            ],
        ];
    }
}
