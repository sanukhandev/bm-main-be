<?php

namespace App\Services\Zaakiy;

final class VoiceText
{
    public const MARKER = "\n[[VOICE_TEXT]]\n";

    /** @return array{text: string, voice_text: ?string} */
    public static function split(string $text): array
    {
        $position = strpos($text, self::MARKER);
        if ($position === false) {
            return ['text' => trim($text), 'voice_text' => null];
        }

        return [
            'text' => trim(substr($text, 0, $position)),
            'voice_text' => self::clean(substr($text, $position + strlen(self::MARKER))),
        ];
    }

    public static function clean(string $text): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($text)) ?? '');

        return $text === '' ? null : mb_substr($text, 0, 500);
    }

    public static function fallback(string $text): ?string
    {
        $text = preg_replace('/```.*?```/s', ' ', $text) ?? $text;
        $text = preg_replace('/[`*_>#|]/u', ' ', $text) ?? $text;
        $text = self::clean($text);
        if ($text === null || mb_strlen($text) <= 280) {
            return $text;
        }

        $sentences = preg_split('/(?<=[.!?؟])\s+/u', $text, 3, PREG_SPLIT_NO_EMPTY) ?: [];
        $summary = self::clean(implode(' ', array_slice($sentences, 0, 2)));

        return $summary !== null && mb_strlen($summary) <= 500 ? $summary : mb_substr($text, 0, 497).'…';
    }
}
