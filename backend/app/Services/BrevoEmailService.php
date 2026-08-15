<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Throwable;

class BrevoEmailService
{
    public function sendVerificationCode(User $user, string $code, int $expiresInMinutes): void
    {
        $fromAddress = trim((string) config('mail.from.address'));
        $fromName = trim((string) config('mail.from.name', 'Cooksy'));

        $response = Http::acceptJson()
            ->asJson()
            ->withHeaders([
                'api-key' => (string) config('services.brevo.api_key'),
            ])
            ->connectTimeout((int) config('services.brevo.connect_timeout', 5))
            ->timeout((int) config('services.brevo.timeout', 8))
            ->retry(
                (int) config('services.brevo.attempts', 2),
                200,
                static function (Throwable $exception): bool {
                    if ($exception instanceof ConnectionException) {
                        return true;
                    }

                    return $exception instanceof RequestException
                        && ($exception->response->status() === 429 || $exception->response->serverError());
                },
                false,
            )
            ->post((string) config('services.brevo.endpoint'), [
                'sender' => [
                    'name' => $fromName !== '' ? $fromName : 'Cooksy',
                    'email' => $fromAddress,
                ],
                'to' => [[
                    'name' => $user->name,
                    'email' => $user->email,
                ]],
                'subject' => 'Your Cooksy verification code',
                'htmlContent' => $this->htmlContent($user, $code, $expiresInMinutes),
            ]);

        $response->throw();
    }

    private function htmlContent(User $user, string $code, int $expiresInMinutes): string
    {
        $name = htmlspecialchars($user->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeCode = htmlspecialchars($code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<div style="font-family:Arial,sans-serif;color:#2d211d;line-height:1.6">'
            .'<h1 style="color:#c83b27">Welcome to Cooksy, '.$name.'!</h1>'
            .'<p>Use this code to verify that you own this email address:</p>'
            .'<p style="font-size:32px;font-weight:700;letter-spacing:8px">'.$safeCode.'</p>'
            .'<p>The code expires in '.$expiresInMinutes.' minutes and can only be used once.</p>'
            .'<p>If you did not create a Cooksy account, you can safely ignore this email.</p>'
            .'</div>';
    }
}
