<?php

namespace App\Services\Zaakiy;

final class VoiceTextStream
{
    private string $pending = '';

    private string $voiceText = '';

    private bool $voiceMode = false;

    public function append(string $text): string
    {
        if ($this->voiceMode) {
            $this->voiceText .= $text;

            return '';
        }

        $this->pending .= $text;
        $position = strpos($this->pending, VoiceText::MARKER);
        if ($position !== false) {
            $visible = substr($this->pending, 0, $position);
            $this->voiceText = substr($this->pending, $position + strlen(VoiceText::MARKER));
            $this->pending = '';
            $this->voiceMode = true;

            return $visible;
        }

        $safeLength = strlen($this->pending) - strlen(VoiceText::MARKER) + 1;
        if ($safeLength <= 0) {
            return '';
        }

        $visible = substr($this->pending, 0, $safeLength);
        $this->pending = substr($this->pending, $safeLength);

        return $visible;
    }

    /** @return array{visible: string, voice_text: ?string} */
    public function finish(): array
    {
        return [
            'visible' => $this->voiceMode ? '' : $this->pending,
            'voice_text' => $this->voiceMode ? VoiceText::clean($this->voiceText) : null,
        ];
    }
}
