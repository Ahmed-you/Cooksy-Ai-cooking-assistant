<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

class GeminiService
{
    public function analyze(string $userInput): array
    {
        $apiKey = config('services.gemini.api_key');
        $model = config('services.gemini.model', 'gemini-2.5-flash');

        if (!$apiKey) {
            return $this->fallbackResponse('Gemini API key is missing.');
        }

        try {
            $response = Http::timeout(20)
                ->withOptions([
                    'verify' => storage_path('certs/cacert.pem'),
                ])
                ->retry(2, 500)
                ->withHeaders([
                    'x-goog-api-key' => $apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->post(
                    "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent",
                    [
                        'systemInstruction' => [
                            'parts' => [['text' => CooksyPrompt::text()]],
                        ],

                        'contents' => [
                            [
                                'role' => 'user',
                                'parts' => [['text' => $userInput]],
                            ],
                        ],

                        'generationConfig' => [
                            'temperature' => 0.6,
                            'maxOutputTokens' => 300,
                            'responseMimeType' => 'application/json',
                        ],
                    ],
                );

            if (!$response->successful()) {
                return $this->fallbackResponse(
                    'Gemini request failed: ' .
                        $response->status() .
                        ' - ' .
                        $response->body(),
                );
            }

            $rawText = data_get(
                $response->json(),
                'candidates.0.content.parts.0.text',
                '',
            );

            return $this->validateJson($rawText);
        } catch (Throwable $error) {
            return $this->fallbackResponse(
                'Gemini error: ' . $error->getMessage(),
            );
        }
    }

    private function validateJson(string $rawText): array
    {
        $cleaned = trim($rawText);
        $cleaned = str_replace(['```json', '```'], '', $cleaned);

        $startIndex = strpos($cleaned, '{');

        if ($startIndex === false) {
            return $this->fallbackResponse();
        }

        $cleaned = substr($cleaned, $startIndex);

        $parsed = json_decode($cleaned, true);

        if (!is_array($parsed)) {
            return $this->fallbackResponse();
        }

        $searchMode = $parsed['search_mode'] ?? '';

        if (!in_array($searchMode, ['', 'recipe_name', 'ingredients'], true)) {
            $searchMode = '';
        }

        $recipeName = trim((string) ($parsed['recipe_name'] ?? ''));

        $ingredients = is_array($parsed['ingredients'] ?? null)
            ? array_values($parsed['ingredients'])
            : [];

        $msg = trim((string) ($parsed['msg'] ?? ''));

        $ready = (bool) ($parsed['ready'] ?? false);

        if ($msg === '') {
            if ($ready && $searchMode === 'recipe_name' && $recipeName !== '') {
                $msg = "Yum, I’ll look for {$recipeName} ideas for you 🍳";
            } elseif ($ready && $searchMode === 'ingredients') {
                $msg =
                    'Nice combo — I’ll find recipes using those ingredients.';
            } else {
                $msg = 'Tell me a dish or ingredients you have 🍳';
            }
        }

        return [
            'recipe_name' => $recipeName,
            'ingredients' => $ingredients,
            'msg' => $msg,
            'ready' => $ready,
            'search_mode' => $searchMode,
        ];
    }

    private function fallbackResponse(
        string $message = 'Tell me a dish or ingredients 🍳',
    ): array {
        return [
            'recipe_name' => '',
            'ingredients' => [],
            'msg' => $message,
            'ready' => false,
            'search_mode' => '',
        ];
    }
}
