<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ZaakiySpeechController extends Controller
{
    public function synthesize(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'text' => ['required', 'string', 'max:8000'],
        ]);

        $apiKey = (string) config('services.gemini.key');
        if ($apiKey === '') {
            return response()->json(['message' => 'Gemini TTS is not configured. Add GEMINI_API_KEY to the backend environment.'], 503);
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->timeout(60)
                ->post('https://generativelanguage.googleapis.com/v1beta/interactions', [
                    'model' => config('services.gemini.tts_model', 'gemini-3.8-flash-tts'),
                    'input' => [[
                        'type' => 'user_input',
                        'content' => [[
                            'type' => 'text',
                            'text' => $validated['text'],
                            'annotations' => [[
                                'type' => 'speech_metadata',
                                'style' => 'Speak clearly and naturally in a warm, reassuring conversational voice. Match your expression to the mood of the response: be empathetic and calm for concerns, steady and clear for instructions or facts, and gently positive for good news. Keep the pace unhurried, avoid exaggerated emotion, and read the response in the language it is written in without translating it.',
                            ]],
                        ]],
                    ]],
                    'response_format' => ['type' => 'audio'],
                    'generation_config' => ['speech_config' => [['voice' => 'Kore']]],
                ]);

            if (! $response->successful()) {
                Log::warning('Zaakiy Gemini TTS request failed.', ['status' => $response->status()]);

                if ($response->status() === 429) {
                    return response()->json(['message' => 'Gemini TTS quota or rate limit was reached. Check the Gemini API quota and try again.'], 429);
                }

                return response()->json(['message' => 'Gemini could not generate speech. Please try again.'], 502);
            }

            $audio = data_get($response->json(), 'output_audio.data');
            if (! is_string($audio)) {
                foreach (data_get($response->json(), 'steps', []) as $step) {
                    foreach (data_get($step, 'content', []) as $part) {
                        if (data_get($part, 'type') === 'audio' && is_string(data_get($part, 'data'))) {
                            $audio = data_get($part, 'data');
                        }
                    }
                }
            }

            if (! is_string($audio) || $audio === '') {
                return response()->json(['message' => 'Gemini returned no speech audio. Please try again.'], 502);
            }

            return response()->json(['audio' => $audio, 'mime_type' => 'audio/wav']);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Speech generation is temporarily unavailable. Please try again.'], 502);
        }
    }
}
