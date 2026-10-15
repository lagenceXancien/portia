<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\FalAi;

use Ai\Domain\Composition\CompositionResponse;
use Ai\Domain\Composition\CompositionServiceInterface;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\ValueObjects\CompositionDetails;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Traversable;

class CompositionService implements CompositionServiceInterface
{
    private ?array $models = null;

    public function __construct(
        private Client $client,
        private ProviderMediaFetcher $mediaFetcher,
        private StreamFactoryInterface $streamFactory,
        private CostCalculator $calc,
        private ModelRegistry $registry,
    ) {
    }

    #[Override]
    public function supportsModel(Model $model): bool
    {
        $this->parseDirectory();
        return array_key_exists($model->value, $this->models);
    }

    #[Override]
    public function getSupportedModels(): Traversable
    {
        $this->parseDirectory();

        foreach (array_keys($this->models) as $key) {
            yield new Model($key);
        }
    }

    #[Override]
    public function generateComposition(
        Model $model,
        array $params = []
    ): Traversable {
        $this->parseDirectory();

        $queued = $this->submit($model, $params);
        for ($i = 0; $i < 180; $i++) {
            $composition = $this->collect($model, $params, $queued);
            if ($composition !== null) {
                yield $composition;
                return;
            }

            sleep(2);
        }

        throw new ApiException('Fal AI composition did not finish in time.');
    }

    /**
     * Envoie la génération sans attendre son résultat.
     *
     * Ce qu'il faut garder pour la relever ensuite (collect) : la réponse de fal,
     * ses adresses de file, et les unités qu'il a annoncées. Un Agent ne peut pas
     * attendre six minutes dans une action ; le studio, lui, boucle sur collect.
     *
     * @return array{payload:array<string,mixed>,units:?float}
     */
    public function submit(Model $model, array $params = []): array
    {
        $card = $this->card($model);
        [$endpoint, $body] = $this->buildRequestPayload($card, $model, $params);

        $response = $this->client->sendRequest('POST', $endpoint, $body);
        $payload = $this->decodeResponse($response);
        if ($this->extractFile($payload, ['audio_file', 'audio', 'file']) === []) {
            $this->throwIfProviderFailed($payload);
        }

        return ['payload' => json_decode((string) json_encode($payload), true), 'units' => $this->billableUnits($response)];
    }

    /**
     * Relève une fois ce que submit a envoyé : null tant que fal travaille.
     *
     * @param array{payload:array<string,mixed>,units:?float} $queued
     */
    public function collect(Model $model, array $params, array $queued): ?CompositionResponse
    {
        $card = $this->card($model);
        $payload = json_decode((string) json_encode($queued['payload']));
        $payload = $this->resultPayload($payload instanceof \stdClass ? $payload : new \stdClass());
        if ($payload === null) {
            return null;
        }

        $audio = $this->extractFile($payload, ['audio_file', 'audio', 'file']);
        $audioUrl = trim((string) ($audio['url'] ?? ''));

        if ($audioUrl === '') {
            throw new ApiException('Fal AI did not return a usable audio file.');
        }

        $audioResponse = $this->mediaFetcher->fetchFalAudio($audioUrl);
        $units = $queued['units'] ?? $this->durationUnits($params, $card);
        $cost = $units > 0 ? $this->calc->calculate($units, $model) : $this->calc->estimate($model);

        return new CompositionResponse(
            $this->streamFactory->createStream($audioResponse->body),
            $cost,
            null,
            $this->titleFromPayload($payload, $params),
            $this->detailsFromPayload($payload, $params),
            $this->extensionFromContentType($audioResponse->contentType),
            $audioResponse->contentType,
        );
    }

    /** Les unités que fal facturera pour ces réglages : la durée demandée, en secondes. */
    public function units(Model $model, array $params): float
    {
        return $this->durationUnits($params, $this->card($model));
    }

    private function card(Model $model): array
    {
        $this->parseDirectory();
        $card = $this->models[$model->value] ?? null;
        if (!$card) {
            throw new DomainException('Unsupported model: ' . $model->value);
        }

        return $card;
    }

    /**
     * @return array{0:string,1:array<string,mixed>}
     */
    private function buildRequestPayload(array $card, Model $model, array $params): array
    {
        $endpoint = $card['config']['endpoint'] ?? '/' . ltrim($model->value, '/');
        $body = [];
        $promptField = (string) ($card['config']['prompt_field'] ?? 'prompt');

        if (isset($params['prompt']) && trim((string) $params['prompt']) !== '') {
            $body[$promptField] = $params['prompt'];
        }

        if (
            isset($params['negative_prompt'])
            && ($card['config']['negative_prompt'] ?? false)
        ) {
            $body['negative_prompt'] = $params['negative_prompt'];
        }

        foreach ($card['config']['params'] ?? [] as $param) {
            $key = (string) ($param['key'] ?? '');
            if ($key === '' || !array_key_exists($key, $params)) {
                if (array_key_exists('default', $param)) {
                    $body[(string) ($param['field'] ?? $key)] =
                        $this->castParamValue(
                            $param['default'],
                            $param['type'] ?? 'string',
                        );
                }
                continue;
            }

            $value = $this->normalizeParamValue($params[$key], $param);
            if ($value === null) {
                continue;
            }

            $body[(string) ($param['field'] ?? $key)] = $value;
        }

        foreach ($card['config']['json_params'] ?? [] as $param) {
            $key = (string) ($param['key'] ?? '');
            if ($key === '' || !array_key_exists($key, $params)) {
                continue;
            }

            $value = $this->normalizeJsonParamValue($params[$key]);
            if ($value !== null) {
                $body[(string) ($param['field'] ?? $key)] = $value;
            }
        }

        // A music in sections carries its own lengths: ElevenLabs refuses the prompt-only fields beside it,
        // even their defaults (t17, 30/09: « music_length_ms cannot be used with composition_plan »).
        if (isset($body['composition_plan'])) {
            unset($body['prompt'], $body['music_length_ms'], $body['force_instrumental']);
        }

        return [$endpoint, $body];
    }

    /** Le résultat de fal s'il est prêt, null s'il travaille encore ; une erreur s'il a échoué. */
    private function resultPayload(object $payload): ?object
    {
        if ($this->extractFile($payload, ['audio_file', 'audio', 'file']) !== []) {
            return $payload;
        }

        $this->throwIfProviderFailed($payload);

        $statusUrl = trim((string) ($payload->status_url ?? ''));
        $responseUrl = trim((string) ($payload->response_url ?? ''));

        if ($statusUrl === '' && $responseUrl === '') {
            return $payload;
        }

        if ($statusUrl !== '') {
            $status = $this->decodeResponse($this->client->sendQueueRequest('GET', $statusUrl));
            $state = strtoupper((string) ($status->status ?? ''));

            if (in_array($state, ['FAILED', 'ERROR'], true)) {
                throw new ApiException($this->client->normalizeProviderError(
                    $status->error ?? $status->detail ?? $status->message ?? null,
                    'Fal AI composition failed.'
                ));
            }

            if (isset($status->response_url)) {
                $responseUrl = trim((string) $status->response_url);
            }

            if (in_array($state, ['COMPLETED', 'OK', 'SUCCESS'], true) && $responseUrl !== '') {
                $result = $this->decodeResponse($this->client->sendQueueRequest('GET', $responseUrl));
                $this->throwIfProviderFailed($result);

                return $result;
            }
        } elseif ($responseUrl !== '') {
            $result = $this->decodeResponse($this->client->sendQueueRequest('GET', $responseUrl));
            $this->throwIfProviderFailed($result);

            if ($this->extractFile($result, ['audio_file', 'audio', 'file']) !== []) {
                return $result;
            }
        }

        return null;
    }

    private function decodeResponse(ResponseInterface $response): object
    {
        $payload = json_decode(ProviderResponseReader::read($response));
        if (!$payload instanceof \stdClass) {
            throw new ApiException('Fal AI returned an invalid composition response.');
        }

        return $payload;
    }

    private function throwIfProviderFailed(object $payload): void
    {
        $state = strtoupper((string) ($payload->status ?? $payload->state ?? ''));
        $hasError = isset($payload->error) || isset($payload->detail);

        if (!in_array($state, ['FAILED', 'ERROR'], true) && !$hasError) {
            return;
        }

        if ($this->extractFile($payload, ['audio_file', 'audio', 'file']) !== []) {
            return;
        }

        throw new ApiException($this->client->normalizeProviderError(
            $payload->error ?? $payload->detail ?? $payload->message ?? null,
            'Fal AI composition failed.'
        ));
    }

    /**
     * @param string[] $keys
     * @return array<string,mixed>
     */
    private function extractFile(object $payload, array $keys): array
    {
        foreach ($keys as $key) {
            $file = $payload->{$key} ?? null;

            if ($file instanceof \stdClass) {
                return (array) $file;
            }

            if (is_string($file) && trim($file) !== '') {
                return ['url' => trim($file)];
            }
        }

        return [];
    }

    private function normalizeParamValue(mixed $value, array $config): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        $allowed = array_map(static fn(array $option): mixed => $option['value'] ?? null, $config['options'] ?? []);
        // Les options sont des préréglages ; une plage min/max déclarée admet toute valeur entre les deux
        // (recette 27/09 : 20 s demandées hors préréglages, champ retiré, 2 min 30 composées, 20 s facturées).
        if (isset($config['min'], $config['max']) && is_numeric($value)) {
            return $this->castParamValue(max($config['min'], min($config['max'], $value)), (string) ($config['type'] ?? 'string'));
        }
        if ($allowed && !in_array($value, $allowed, false)) {
            return null;
        }

        return $this->castParamValue($value, (string) ($config['type'] ?? 'string'));
    }

    private function castParamValue(mixed $value, string $type): mixed
    {
        if ($value === 'true' || $value === true) {
            return true;
        }

        if ($value === 'false' || $value === false) {
            return false;
        }

        return match ($type) {
            'integer' => (int) $value,
            'number', 'float' => (float) $value,
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'json', 'array', 'object', 'list' => $this->normalizeJsonParamValue($value),
            default => $value,
        };
    }

    private function normalizeJsonParamValue(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_array($value)) {
            return $value;
        }

        if (!is_string($value)) {
            return null;
        }

        $decoded = json_decode($value, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    private function titleFromPayload(object $payload, array $params): ?Title
    {
        $title = trim((string) ($payload->title ?? $params['title'] ?? ''));
        if ($title === '') {
            $prompt = trim((string) ($params['prompt'] ?? ''));
            $title = $prompt !== '' ? mb_substr($prompt, 0, 80) : '';
        }

        return $title !== '' ? new Title($title) : null;
    }

    private function detailsFromPayload(object $payload, array $params): ?CompositionDetails
    {
        $lyrics = trim((string) ($payload->lyrics ?? $payload->metadata->prompt ?? $params['prompt'] ?? ''));
        $tags = trim((string) (
            $payload->tags
            ?? $payload->metadata->tags
            ?? $params['style']
            ?? $params['tags']
            ?? ''
        ));

        return ($lyrics !== '' || $tags !== '')
            ? new CompositionDetails($lyrics !== '' ? $lyrics : null, $tags !== '' ? $tags : null)
            : null;
    }

    private function billableUnits(ResponseInterface $response): ?float
    {
        $value = trim($response->getHeaderLine('x-fal-billable-units'));
        return is_numeric($value) ? (float) $value : null;
    }

    private function durationUnits(array $params, array $card): float
    {
        if (isset($params['duration']) && is_numeric($params['duration'])) {
            return max(1.0, (float) $params['duration']);
        }

        if (isset($params['music_length_ms']) && is_numeric($params['music_length_ms'])) {
            return max(1.0, ((float) $params['music_length_ms']) / 1000);
        }

        // A music in sections (t17) lasts their sum; a sound effect, its own length (it was priced as 1 s).
        $plan = is_string($params['composition_plan'] ?? null) ? json_decode($params['composition_plan'], true) : ($params['composition_plan'] ?? null);
        if (is_array($plan)) {
            $ms = array_sum(array_map(fn ($part) => is_array($part) ? (float) ($part['duration_ms'] ?? 0) : 0.0, $plan['chunks'] ?? $plan['sections'] ?? []));
            if ($ms > 0) { return max(1.0, $ms / 1000); }
        }
        if (isset($params['duration_seconds']) && is_numeric($params['duration_seconds'])) {
            return max(1.0, (float) $params['duration_seconds']);
        }

        $configuredDuration = $card['config']['duration_seconds'] ?? null;
        if (is_numeric($configuredDuration)) {
            return max(1.0, (float) $configuredDuration);
        }

        return 1.0;
    }

    private function extensionFromContentType(string $contentType): string
    {
        return match (strtolower(strtok($contentType, ';') ?: '')) {
            'audio/wav', 'audio/x-wav' => 'wav',
            'audio/ogg' => 'ogg',
            'audio/aac' => 'aac',
            'audio/flac' => 'flac',
            'audio/m4a', 'audio/mp4', 'audio/x-m4a' => 'm4a',
            'audio/webm' => 'webm',
            'audio/mpeg', 'audio/mp3' => 'mp3',
            default => 'mp3',
        };
    }

    private function parseDirectory(): void
    {
        if ($this->models !== null) {
            return;
        }

        $services = array_filter(
            $this->registry['directory'],
            fn(array $service): bool => ($service['key'] ?? null) === 'falai',
        );

        if (count($services) === 0) {
            $this->models = [];
            return;
        }

        $service = array_values($services)[0];
        $models = array_filter(
            $service['models'] ?? [],
            fn(array $model): bool => ($model['type'] ?? null) === 'composition',
        );

        $this->models = array_reduce($models, function (array $carry, array $model): array {
            $carry[(string) $model['key']] = $model;
            return $carry;
        }, []);
    }
}
