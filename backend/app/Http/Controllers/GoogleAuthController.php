<?php

namespace App\Http\Controllers;

use App\Models\User;
use GuzzleHttp\Client;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Throwable;

class GoogleAuthController extends Controller
{
    public function redirect(Request $request): RedirectResponse
    {
        if (! $this->isConfigured()) {
            return $this->frontendRedirect('/login', [
                'oauth_error' => 'Google sign-in still needs its Google Cloud credentials.',
            ]);
        }

        $returnTo = $this->safeReturnTo($request->query('returnTo'));
        $request->session()->put('google_auth_return_to', $returnTo);

        return $this->googleProvider()
            ->scopes(['openid', 'email', 'profile'])
            ->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        $returnTo = $this->safeReturnTo($request->session()->pull('google_auth_return_to', '/'));

        try {
            $googleUser = $this->googleProvider()->user();
            $email = strtolower((string) $googleUser->getEmail());
            $rawUser = $googleUser->user ?? [];

            if ($email === '' || (array_key_exists('verified_email', $rawUser) && ! $rawUser['verified_email'])) {
                return $this->frontendRedirect('/login', [
                    'oauth_error' => 'Google did not provide a verified email address.',
                ]);
            }

            $user = DB::transaction(function () use ($googleUser, $email): User {
                $user = User::where('google_id', $googleUser->getId())
                    ->orWhere('email', $email)
                    ->first();

                if (! $user) {
                    $user = User::create([
                        'name' => $googleUser->getName() ?: Str::before($email, '@'),
                        'email' => $email,
                        'password' => Str::password(48),
                    ]);
                }

                $user->forceFill([
                    'google_id' => (string) $googleUser->getId(),
                    'avatar' => $googleUser->getAvatar(),
                    'email_verified_at' => $user->email_verified_at ?: now(),
                ])->save();
                $user->emailVerificationCode()->delete();

                return $user;
            });

            Auth::guard('web')->login($user, true);
            $request->session()->regenerate();

            return $this->frontendRedirect('/auth/google/complete', [
                'returnTo' => $returnTo,
            ]);
        } catch (InvalidStateException $exception) {
            Log::warning('Google OAuth state validation failed. Start and callback hosts must match.', [
                'request_host' => $request->getHost(),
            ]);

            return $this->frontendRedirect('/login', [
                'oauth_error' => 'Your Google sign-in session expired. Please start again from Cooksy.',
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return $this->frontendRedirect('/login', [
                'oauth_error' => 'Google sign-in could not be completed. Please try again.',
            ]);
        }
    }

    private function isConfigured(): bool
    {
        return filled(config('services.google.client_id'))
            && filled(config('services.google.client_secret'))
            && filled(config('services.google.redirect'));
    }

    private function googleProvider(): mixed
    {
        $provider = Socialite::driver('google');
        $certificate = (string) config('services.google.ca_bundle');

        if ($certificate !== '' && is_file($certificate) && method_exists($provider, 'setHttpClient')) {
            $provider->setHttpClient(new Client([
                'verify' => $certificate,
                'timeout' => 20,
                'connect_timeout' => 10,
            ]));
        }

        return $provider;
    }

    private function safeReturnTo(mixed $returnTo): string
    {
        if (! is_string($returnTo) || ! str_starts_with($returnTo, '/') || str_starts_with($returnTo, '//')) {
            return '/';
        }

        return $returnTo;
    }

    private function frontendRedirect(string $path, array $query = []): RedirectResponse
    {
        $url = rtrim((string) config('app.frontend_url'), '/').$path;

        return redirect()->away($query ? $url.'?'.http_build_query($query) : $url);
    }
}
