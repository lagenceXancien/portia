<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\TranscriptionEntity;

final class TranscriptionContentContextBuilder
{
    use BuildsTranscriptionLiveCaptureContext;

    private const CONTEXT_LIMIT = 35000;

    public function transcription(TranscriptionEntity $transcription): string
    {
        $content = $transcription->getContent();
        // Names given on the page to Speaker A, B… (t05, 28/09).
        $names = is_array($transcription->getMeta('speakers')) ? $transcription->getMeta('speakers') : [];
        $lines = [];

        foreach ($content->segments as $segment) {
            $text = trim((string) ($segment['text'] ?? ''));
            if ($text === '') {
                continue;
            }

            // Who speaks, when the model told the voices apart (t05): the notes can then name owners.
            $speaker = trim((string) ($segment['speaker'] ?? ''));
            $lines[] = sprintf(
                '[%s] %s%s',
                $this->formatTimestamp((float) ($segment['start'] ?? 0)),
                $speaker !== '' ? (trim((string) ($names[$speaker] ?? '')) ?: 'Speaker ' . $speaker) . ': ' : '',
                $text
            );
        }

        $context = trim(implode("\n", $lines));
        return $this->limitContext(
            $context === '' ? trim($content->text) : $context
        );
    }

    public function liveCapture(TranscriptionEntity $transcription): string
    {
        return $this->liveCaptureContext($transcription);
    }

    private function limitContext(string $context): string
    {
        if (mb_strlen($context) <= self::CONTEXT_LIMIT) {
            return $context;
        }

        $headLength = (int) floor(self::CONTEXT_LIMIT * 0.55);
        $tailLength = self::CONTEXT_LIMIT - $headLength;

        return trim(mb_substr($context, 0, $headLength))
            . "\n\n[Middle of the transcription omitted because it exceeded the context limit.]\n\n"
            . trim(mb_substr($context, -$tailLength));
    }

    private function formatTimestamp(float $seconds): string
    {
        $seconds = max(0, (int) floor($seconds));
        $hours = (int) floor($seconds / 3600);
        $minutes = (int) floor(($seconds % 3600) / 60);
        $remaining = $seconds % 60;

        if ($hours > 0) {
            return sprintf('%02d:%02d:%02d', $hours, $minutes, $remaining);
        }

        return sprintf('%02d:%02d', $minutes, $remaining);
    }
}
