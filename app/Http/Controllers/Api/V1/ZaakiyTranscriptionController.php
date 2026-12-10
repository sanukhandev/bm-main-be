<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ZaakiyTranscriptionController extends Controller
{
    public function transcribe(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'audio' => ['required', 'file', 'max:8192', 'mimes:webm,ogg,mp4,wav,mp3,aac,opus'],
        ]);

        $apiKey = (string) config('services.gemini.key');
        if ($apiKey === '') {
            return response()->json(['message' => 'Gemini voice input is not configured. Add GEMINI_API_KEY to the backend environment.'], 503);
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->timeout(60)
                ->post(rtrim((string) config('services.gemini.base_url'), '/').'/models/'.rawurlencode((string) config('services.gemini.model')).':generateContent', [
                    'contents' => [[
                        'role' => 'user',
                        'parts' => [
                            ['text' => 'Transcribe the spoken words exactly as heard. Preserve the original language and script; do not translate, summarize, or add commentary. Return only the transcript.'],
                            ['inlineData' => [
                                'mimeType' => match (strtolower($validated['audio']->getClientOriginalExtension())) {
                                    'ogg' => 'audio/ogg',
                                    'mp4' => 'audio/mp4',
                                    'wav' => 'audio/wav',
                                    'mp3' => 'audio/mpeg',
                                    'aac' => 'audio/aac',
                                    'opus' => 'audio/opus',
                                    default => 'audio/webm',
                                },
                                'data' => base64_encode($validated['audio']->getContent()),
                            ]],
                        ],
                    ]],
                    'generationConfig' => ['temperature' => 0, 'maxOutputTokens' => 700],
                ]);

            if (! $response->successful()) {
                Log::warning('Zaakiy Gemini transcription request failed.', ['status' => $response->status()]);

                return response()->json(['message' => 'Zaakiy could not understand that recording. Please try again.'], 502);
            }

            $text = trim(collect(data_get($response->json(), 'candidates.0.content.parts', []))
                ->pluck('text')->filter(fn ($part) => is_string($part))->implode(' '));
            if ($text === '') {
                return response()->json(['message' => 'No speech was recognized. Please try again.'], 422);
            }

            $language = preg_match('/[\x{0D00}-\x{0D7F}]/u', $text)
                ? 'ml-IN'
                : (preg_match('/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{08A0}-\x{08FF}]/u', $text) ? 'ar-XA' : 'en-IN');

            return response()->json(['text' => $text, 'language' => $language]);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Voice transcription is temporarily unavailable. Please try again.'], 502);
        }
    }
}
