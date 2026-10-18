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

    private array $models = [
        'whisper-1',
        self::DIARIZE,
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
        $filename = basename((string) ($params['filename'] ?? 'recording.wav'));
        if ($filename === '' || $filename === '.' || $filename === '..') {
            $filename = 'recording.wav';
        }
        $mimeType = trim((string) ($params['mime_type'] ?? ''));
        $fileHeaders = $mimeType !== '' ? ['Content-Type' => $mimeType] : [];

        $resp = $this->client->sendRequest(
            'POST',
            '/v1/audio/transcriptions',
            body: [
                'file' => [
                    'resource' => $file,
                    'filename' => $filename,
                    'headers' => $fileHeaders,
                ],
                'model' => $model->value,
            ] + ($model->value === self::DIARIZE
                // Speaker labels (A, B…); beyond 30 s the API needs a chunking strategy.
                ? ['response_format' => 'diarized_json', 'chunking_strategy' => 'auto']
                    // Voices heard in an earlier part of the same meeting (up to 4), so its labels carry on.
                    + (!empty($params['known_speakers']) ? ['known_speaker_names[]' => array_keys($params['known_speakers']),
                        'known_speaker_references[]' => array_values($params['known_speakers'])] : [])
                : ['response_format' => 'verbose_json']
                    // Subtitles need each word's time (t16, 29/09); whisper-1 gives it on request.
                    + (!empty($params['words']) ? ['timestamp_granularities[]' => ['word', 'segment']] : [])
                    // The words likely heard (a voice-over's own text): names and brands come out spelled right.
                    + (is_string($params['prompt'] ?? null) && trim($params['prompt']) !== '' ? ['prompt' => mb_substr(trim($params['prompt']), 0, 800)] : [])),
            headers: [
                'Content-Type' => 'multipart/form-data'
            ],
            // The transcript comes back in one block, after the whole part is heard.
            timeout: Client::BLOCK_ANSWER_TIMEOUT
        );

        $data = json_decode($resp->getBody()->getContents());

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
            $data->language ?? null,
            $duration,
            $segments,
            array_map(fn ($word): array => ['word' => trim((string) $word->word), 'start' => (float) $word->start, 'end' => (float) $word->end], $data->words ?? []),
        );

        if ($this->client->hasCustomKey()) {
            // Cost is not calculated for custom keys,
            $cost = new CreditCount(0);
        } else {
            $cost = $this->calc->calculate($duration ?? 0, $model);
        }

        return new GenerateTranscriptionResponse(
            $cost,
            $transcription,
        );
    }
}
