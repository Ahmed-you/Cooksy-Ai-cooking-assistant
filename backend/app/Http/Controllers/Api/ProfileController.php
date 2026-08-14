<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\EmailVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProfileController extends Controller
{
    public function __construct(private readonly EmailVerificationService $emailVerification) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['profile' => $this->payload($request)]);
    }

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'preferred_cuisine' => ['nullable', 'string', 'max:100'],
            'max_calories' => ['nullable', 'integer', 'between:100,5000'],
        ]);

        $nextEmail = strtolower($validated['email']);
        $emailChanged = $nextEmail !== $user->email;
        $user->update([
            'name' => $validated['name'],
            'email' => $nextEmail,
            ...($emailChanged ? ['email_verified_at' => null, 'google_id' => null] : []),
        ]);

        $user->preference()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'preferred_cuisine' => $validated['preferred_cuisine'] ?? null,
                'max_calories' => $validated['max_calories'] ?? null,
            ],
        );

        if ($emailChanged) {
            $this->emailVerification->issue($user);
        }

        return response()->json([
            'message' => $emailChanged
                ? 'Profile updated. Verify your new email address to continue.'
                : 'Profile updated.',
            'profile' => $this->payload($request),
            'verification_required' => $emailChanged,
            'email' => $emailChanged ? $user->email : null,
        ]);
    }

    private function payload(Request $request): array
    {
        $user = $request->user()->load('preference');

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified' => $user->hasVerifiedEmail(),
            'avatar' => $user->avatar,
            'preferred_cuisine' => $user->preference?->preferred_cuisine,
            'max_calories' => $user->preference?->max_calories,
        ];
    }
}
