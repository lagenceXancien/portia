<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Domain\Transcription\GenerateTranscriptionResponse;
use Ai\Domain\ValueObjects\Transcription;
use Ai\Domain\Transcription\TranscriptionServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Billing\Domain\ValueObjects\CreditCount;
use Override;
use Psr\Http\Message\StreamInterface;
use Traversable;

class TranscriptionService implements TranscriptionServiceInterface
{
    /** Tells the speakers apart; Réunions uses it (t05, 28/09), same price as whisper-1. */
    public const DIARIZE = 'gpt-4o-transcribe-diarize';

    /**
     * OpenAI's replacement for whisper-1 (both stop on 26/02/2027): text only, `json` or `text`;
     * `diarized_json` and `verbose_json` are refused (10/11). 0.0045 $/min, 30 min heard in 41 s.
     */
    public const TEXT = 'gpt-transcribe';

    /** A meeting part's wait: about half its length in listening, 20 minutes took 581 s (27/10). */
    private const PART_TIMEOUT = 900;

    private array $models = [
        'whisper-1',
        self::DIARIZE,
        self::TEXT,
    ];

    public function __construct(
        private Client $client,
        private CostCalculator $calc
    ) {
    }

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
            '/v1/audio/transcriptions',
            body: $this->body($model, $file, $params),
            headers: [
                'Content-Type' => 'multipart/form-data'
            ],
            // The transcript comes back in one block, after the whole part is heard.
            timeout: Client::BLOCK_ANSWER_TIMEOUT
        );

        return $this->answer($model, $resp->getBody()->getContents());
    }

    /**
     * The parts of a long meeting heard at once (27/10): one after the other, 67 minutes took
     * half an hour and the request was cut.
     *
     * @param list<array{bytes: string, filename: string, mime_type: string}> $parts
     * @return list<GenerateTranscriptionResponse>
     */
    public function generateTranscriptions(Model $model, array $parts, array $params = []): array
    {
        $bodies = array_map(fn (array $part): array => $this->body(
            $model,
            $part['bytes'],
            ['filename' => $part['filename'], 'mime_type' => $part['mime_type']] + $params,
        ), $parts);
        $answers = $this->client->sendConcurrently('/v1/audio/transcriptions', $bodies, self::PART_TIMEOUT);

        return array_map(fn (string $json): GenerateTranscriptionResponse => $this->answer($model, $json), $answers);
    }

    /** @param StreamInterface|string $file */
    private function body(Model $model, $file, array $params): array
    {
        $filename = basename((string) ($params['filename'] ?? 'recording.wav'));
        if ($filename === '' || $filename === '.' || $filename === '..') {
            $filename = 'recording.wav';
        }
        $mimeType = trim((string) ($params['mime_type'] ?? ''));
        $fileHeaders = $mimeType !== '' ? ['Content-Type' => $mimeType] : [];
        $file = ['resource' => $file, 'filename' => $filename, 'headers' => $fileHeaders];

        return ['file' => $file, 'model' => $model->value] + match ($model->value) {
            // Speaker labels (A, B…); beyond 30 s the API needs a chunking strategy.
            self::DIARIZE => ['response_format' => 'diarized_json', 'chunking_strategy' => 'auto'] + self::voices($params),
            self::TEXT => ['response_format' => 'json'] + self::textHints($params),
            default => ['response_format' => 'verbose_json'] + self::hints($params),
        };
    }

    /** gpt-transcribe takes language hints and keywords, not a prompt (10/11). */
    private static function textHints(array $params): array
    {
        $language = is_string($params['language'] ?? null) ? strtolower(trim($params['language'])) : '';
        $keywords = array_values(array_filter(array_map(
            fn ($word): string => trim((string) $word),
            is_array($params['keyterms'] ?? null) ? $params['keyterms'] : [],
        ), fn (string $word): bool => $word !== ''));

        return (preg_match('/^[a-z]{2}$/', $language) ? ['languages[]' => [$language]] : [])
            + ($keywords !== [] ? ['keywords[]' => array_slice($keywords, 0, 100)] : []);
    }

    /** Voices heard in an earlier part of the same meeting (up to 4), so its labels carry on. */
    private static function voices(array $params): array
    {
        return empty($params['known_speakers']) ? [] : [
            'known_speaker_names[]' => array_keys($params['known_speakers']),
            'known_speaker_references[]' => array_values($params['known_speakers']),
        ];
    }

    private static function hints(array $params): array
    {
        $prompt = is_string($params['prompt'] ?? null) ? trim($params['prompt']) : '';

        // Subtitles need each word's time (t16, 29/09); whisper-1 gives it on request.
        return (!empty($params['words']) ? ['timestamp_granularities[]' => ['word', 'segment']] : [])
            // The words likely heard (a voice-over's own text): names and brands come out spelled right.
            + ($prompt !== '' ? ['prompt' => mb_substr($prompt, 0, 800)] : []);
    }

    private function answer(Model $model, string $json): GenerateTranscriptionResponse
    {
        $data = json_decode($json);

        $segments = array_map(
            fn($segment): array => [
                'text' => $segment->text,
                'start' => $segment->start,
                'end' => $segment->end,
            ] + (isset($segment->speaker) ? ['speaker' => (string) $segment->speaker] : []),
            $data->segments ?? []
        );
        // diarized_json reports its length in usage when duration is absent.
        $duration = $data->duration ?? ($data->usage->seconds ?? null);

        $transcription = new Transcription(
            $data->text,
            // gpt-transcribe lists the languages heard.
            $data->language ?? ($data->languages[0]->code ?? null),
            $duration,
            $segments,
            array_map(fn ($word): array => ['word' => trim((string) $word->word), 'start' => (float) $word->start, 'end' => (float) $word->end], $data->words ?? []),
        );

        // Cost is not calculated for custom keys.
        $cost = $this->client->hasCustomKey() ? new CreditCount(0) : $this->calc->calculate($duration ?? 0, $model);

        return new GenerateTranscriptionResponse(
            $cost,
            $transcription,
        );
    }
}
