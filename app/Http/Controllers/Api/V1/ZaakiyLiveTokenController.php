<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ZaakiyLiveTokenController extends Controller
{
    public function create(): JsonResponse
    {
        $apiKey = (string) config('services.gemini.key');
        if ($apiKey === '') {
            return response()->json(['message' => 'Gemini voice mode is not configured.'], 503);
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->timeout(15)
                ->post(rtrim((string) config('services.gemini.base_url'), '/').'/auth_tokens', [
                    'uses' => 1,
                    'expireTime' => now()->addMinutes(5)->toIso8601String(),
                    'newSessionExpireTime' => now()->addMinute()->toIso8601String(),
                    'bidiGenerateContentSetup' => [
                        'model' => 'models/gemini-4-live',
                        'generationConfig' => [
                            'responseModalities' => ['AUDIO'],
                            'speechConfig' => ['voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => 'Kore']]],
                        ],
                        'systemInstruction' => ['parts' => [[
                            'text' => 'Speak the supplied response aloud exactly as written, in its original language. Do not add, omit, translate, or answer its content. Use a warm, natural, reassuring conversational tone.',
                        ]]],
                    ],
                ]);

            if (! $response->successful() || ! is_string($response->json('name'))) {
                Log::warning('Zaakiy Gemini Live token request failed.', ['status' => $response->status()]);

                if ($response->status() === 429) {
                    return response()->json(['message' => 'Gemini Live quota or rate limit was reached. Please try again later.'], 429);
                }

                return response()->json(['message' => 'Gemini Live voice is temporarily unavailable. Please try again.'], 502);
            }

            return response()->json(['token' => $response->json('name')]);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Gemini Live voice is temporarily unavailable. Please try again.'], 502);
        }
    }
}
