<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\TranscriptionEntity;

final class TranscriptionContentContextBuilder
{
    use BuildsTranscriptionLiveCaptureContext;

    private const CONTEXT_LIMIT = 35000;

    /** A report reads the meeting whole: a 47-minute one holds 63 000 characters (31/10). */
    public const WHOLE_MEETING = 800000;

    private const SLICE_SECONDS = 600;

    public function transcription(TranscriptionEntity $transcription, int $limit = self::CONTEXT_LIMIT): string
    {
        $context = trim(implode("\n", array_column($this->lines($transcription), 'line')));

        return $this->limitContext(
            $context === '' ? trim($transcription->getContent()->text) : $context,
            $limit
        );
    }

    /**
     * The meeting ten minutes at a time, for notes that keep every subject (31/10).
     *
     * @return list<string>
     */
    public function slices(TranscriptionEntity $transcription): array
    {
        $slices = [];
        foreach ($this->lines($transcription) as $line) {
            $slices[(int) floor($line['seconds'] / self::SLICE_SECONDS)][] = $line['line'];
        }

        return array_values(array_map(static fn (array $lines): string => implode("\n", $lines), $slices));
    }

    /** @return list<array{seconds:float,line:string}> */
    private function lines(TranscriptionEntity $transcription): array
    {
        // Names given on the page to Speaker A, B… (t05, 28/09).
        $names = is_array($transcription->getMeta('speakers')) ? $transcription->getMeta('speakers') : [];
        $lines = [];

        foreach ($transcription->getContent()->segments as $segment) {
            $text = trim((string) ($segment['text'] ?? ''));
            if ($text === '') {
                continue;
            }

            // Who speaks, when the model told the voices apart (t05): the notes can then name owners.
            $speaker = trim((string) ($segment['speaker'] ?? ''));
            $lines[] = [
                'seconds' => (float) ($segment['start'] ?? 0),
                'line' => sprintf(
                    '[%s] %s%s',
                    $this->formatTimestamp((float) ($segment['start'] ?? 0)),
                    $speaker !== '' ? (trim((string) ($names[$speaker] ?? '')) ?: 'Speaker ' . $speaker) . ': ' : '',
                    $text
                ),
            ];
        }

        return $lines;
    }

    public function liveCapture(TranscriptionEntity $transcription): string
    {
        return $this->liveCaptureContext($transcription);
    }

    private function limitContext(string $context, int $limit): string
    {
        if (mb_strlen($context) <= $limit) {
            return $context;
        }

        $headLength = (int) floor($limit * 0.55);
        $tailLength = $limit - $headLength;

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
