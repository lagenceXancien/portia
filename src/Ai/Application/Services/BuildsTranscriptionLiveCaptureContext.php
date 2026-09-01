<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\TranscriptionEntity;

trait BuildsTranscriptionLiveCaptureContext
{
    private const LIVE_CAPTURE_CONTEXT_LIMIT = 6000;

    private function liveCaptureContext(TranscriptionEntity $transcription): string
    {
        $sections = [];
        $notes = $transcription->getMeta('notes');

        if (is_string($notes) && trim($notes) !== '') {
            $sections[] = "User notes:\n<<<NOTES\n" . trim($notes) . "\nNOTES>>>";
        }

        $markerLines = [];
        foreach ($this->liveCaptureMarkers($transcription->getMeta('markers')) as $marker) {
            $type = trim((string) ($marker['type'] ?? 'marker')) ?: 'marker';
            $time = $marker['t'] ?? $marker['time'] ?? $marker['start'] ?? null;

            if (!is_numeric($time)) {
                $markerLines[] = sprintf('- %s', $type);
                continue;
            }

            $time = (float) $time;
            $line = sprintf('- [%s] %s', $this->formatTimestamp($time), $type);
            $excerpt = $this->segmentTextAtCaptureMarker($transcription, $time);

            if ($excerpt !== '') {
                $line .= ': ' . $excerpt;
            }

            $markerLines[] = $line;
        }

        if ($markerLines !== []) {
            $sections[] = "User markers:\n" . implode("\n", $markerLines);
        }

        return $this->limitLiveCaptureContext(trim(implode("\n\n", $sections)));
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function liveCaptureMarkers(mixed $raw): array
    {
        if (is_string($raw)) {
            if (trim($raw) === '') {
                return [];
            }

            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                return [];
            }

            $raw = $decoded;
        }

        if (!is_array($raw)) {
            return [];
        }

        return array_values(array_filter(
            $raw,
            static fn(mixed $marker): bool => is_array($marker)
        ));
    }

    private function segmentTextAtCaptureMarker(
        TranscriptionEntity $transcription,
        float $time
    ): string {
        $nearest = null;
        $nearestDistance = INF;

        foreach ($transcription->getContent()->segments as $segment) {
            $text = trim((string) ($segment['text'] ?? ''));
            if ($text === '') {
                continue;
            }

            $start = (float) ($segment['start'] ?? 0);
            $end = (float) ($segment['end'] ?? $start);

            if ($time >= $start && $time <= $end) {
                return $text;
            }

            $distance = abs($start - $time);
            if ($distance < $nearestDistance) {
                $nearestDistance = $distance;
                $nearest = $text;
            }
        }

        return $nearest ?? '';
    }

    private function limitLiveCaptureContext(string $context): string
    {
        if ($context === '' || mb_strlen($context) <= self::LIVE_CAPTURE_CONTEXT_LIMIT) {
            return $context;
        }

        return trim(mb_substr($context, 0, self::LIVE_CAPTURE_CONTEXT_LIMIT))
            . "\n[Live capture context truncated.]";
    }
}
