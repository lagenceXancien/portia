<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\ElevenLabs;

use Ai\Domain\Transcription\GenerateTranscriptionResponse;
use Ai\Domain\Transcription\TranscriptionServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Transcription;
use Ai\Infrastructure\Services\CostCalculator;
use Override;
use Psr\Http\Message\StreamInterface;
use Throwable;
use Traversable;

/**
 * Meetings and subtitles with ElevenLabs Scribe v2 (10/11), replacing OpenAI's models that stop on
 * 26/02/2027. A whole meeting goes in one request (10 h per file): no five-minute parts and no
 * reference voices. Measured on a fictional four-voice meeting: 4 voices found and every word given
 * to the right one at a threshold of 0.15, against 2 voices for gpt-4o-transcribe-diarize.
 */
class TranscriptionService implements TranscriptionServiceInterface
{
    public const SCRIBE = 'scribe_v2';

    /** Lower than the provider's 0.22: two people taken for one cannot be undone, one person split in two can (names). */
    private const SPEAKER_THRESHOLD = '0.15';

    /** A three-hour meeting is heard in about two minutes; 30 min took 16 to 24 s (10/11). */
    private const TIMEOUT = 600;

    private array $models = [self::SCRIBE];

    public function __construct(
        private Client $client,
        private CostCalculator $calc,
    ) {}

    #[Override]
    public function supportsModel(Model $model): bool
    {
        return in_array($model->value, $this->models);
    }

    #[Override]
    public function getSupportedModels(): Traversable
    {
        foreach ($this->models as $model) {
            yield new Model($model);
        }
    }

    #[Override]
    public function generateTranscription(
        Model $model,
        StreamInterface $file,
        array $params = [],
    ): GenerateTranscriptionResponse {
        $resp = $this->client->sendRequest(
            'POST',
            '/speech-to-text',
            self::body($model, $file, $params),
            ['Content-Type' => 'multipart/form-data'],
            self::TIMEOUT,
        );
        $data = json_decode((string) $resp->getBody(), true) ?: [];

        // ElevenLabs keeps each transcript until it is deleted (checked 10/11): nothing stays there.
        if (is_string($data['transcription_id'] ?? null) && $data['transcription_id'] !== '') {
            try {
                $this->client->sendRequest('DELETE', '/speech-to-text/transcripts/' . rawurlencode($data['transcription_id']));
            } catch (Throwable) {
                // ponytail: a failed delete leaves one transcript at ElevenLabs; a retry queue if it ever happens.
            }
        }

        $transcription = self::transcription($data, !empty($params['words']));

        return new GenerateTranscriptionResponse(
            $this->calc->calculate($transcription->duration ?? 0, $model),
            $transcription,
        );
    }

    /** @param StreamInterface|string $file */
    private static function body(Model $model, $file, array $params): array
    {
        $filename = basename((string) ($params['filename'] ?? 'recording.webm')) ?: 'recording.webm';
        $mimeType = trim((string) ($params['mime_type'] ?? ''));
        $speakers = (int) ($params['num_speakers'] ?? 0);
        $language = is_string($params['language'] ?? null) ? strtolower(trim($params['language'])) : '';

        return [
            'model_id' => $model->value,
            'file' => ['resource' => $file, 'filename' => $filename, 'headers' => $mimeType !== '' ? ['Content-Type' => $mimeType] : []],
            'diarize' => 'true',
            'timestamps_granularity' => 'word',
            'tag_audio_events' => 'false',
        ]
            // The number of people, when known (an online meeting), beats any threshold.
            + ($speakers >= 1 && $speakers <= 32 ? ['num_speakers' => (string) $speakers] : ['diarization_threshold' => self::SPEAKER_THRESHOLD])
            + (preg_match('/^[a-z]{2,3}$/', $language) ? ['language_code' => $language] : [])
            + (($terms = self::keyterms($params['keyterms'] ?? [])) !== [] ? ['keyterms' => $terms] : []);
    }

    /**
     * Names to spell right (+0.05 $/h): at most 50 characters and 5 words each, without < > { } [ ] \.
     *
     * @return list<string>
     */
    private static function keyterms(mixed $terms): array
    {
        $kept = [];
        foreach (is_array($terms) ? $terms : [] as $term) {
            $term = trim(preg_replace('/[<>{}\[\]\\\\]+/', ' ', (string) $term) ?? '');
            $term = preg_replace('/\s+/', ' ', $term) ?? '';
            if ($term === '' || mb_strlen($term) > 50 || count(explode(' ', $term)) > 5) { continue; }
            $kept[mb_strtolower($term)] = $term;
        }

        return array_slice(array_values($kept), 0, 100);
    }

    /**
     * Words with their times, and the turns of each voice as Portia keeps them: speaker_0 becomes A,
     * the next new voice B, so names linked to letters keep working.
     */
    private static function transcription(array $data, bool $keepWords): Transcription
    {
        $letters = [];
        $segments = [];
        $words = [];
        foreach ($data['words'] ?? [] as $token) {
            $type = $token['type'] ?? 'word';
            if ($type === 'audio_event') { continue; }
            $id = (string) ($token['speaker_id'] ?? '');
            $speaker = $id === '' ? null : ($letters[$id] ??= chr(ord('A') + min(25, count($letters))));
            $last = array_key_last($segments);
            if ($type === 'spacing') {
                if ($last !== null) { $segments[$last]['text'] .= (string) ($token['text'] ?? ''); }
                continue;
            }
            $start = (float) ($token['start'] ?? 0);
            $end = (float) ($token['end'] ?? $start);
            $words[] = ['word' => trim((string) ($token['text'] ?? '')), 'start' => $start, 'end' => $end];
            if ($last !== null && ($segments[$last]['speaker'] ?? null) === $speaker) {
                $segments[$last]['text'] .= (string) ($token['text'] ?? '');
                $segments[$last]['end'] = $end;
                continue;
            }
            $segments[] = ['text' => (string) ($token['text'] ?? ''), 'start' => $start, 'end' => $end]
                + ($speaker !== null ? ['speaker' => $speaker] : []);
        }
        foreach ($segments as &$segment) { $segment['text'] = trim($segment['text']); }
        unset($segment);

        $duration = isset($data['audio_duration_secs']) ? (float) $data['audio_duration_secs'] : ($words === [] ? null : end($words)['end']);

        return new Transcription(
            trim((string) ($data['text'] ?? '')),
            isset($data['language_code']) ? (string) $data['language_code'] : null,
            $duration,
            $segments,
            // Only subtitles ask for every word; a meeting keeps its turns, as before.
            $keepWords ? $words : [],
        );
    }
}
