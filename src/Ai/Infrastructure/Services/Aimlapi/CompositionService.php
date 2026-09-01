<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Aimlapi;

use Ai\Domain\ValueObjects\CompositionDetails;
use Ai\Domain\Composition\CompositionResponse;
use Ai\Domain\Composition\CompositionServiceInterface;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Override;
use Psr\Http\Message\StreamFactoryInterface;
use Traversable;

class CompositionService implements CompositionServiceInterface
{
    private array $models = [
        'aimlapi/chirp-v3.5',
        'aimlapi/chirp-v3',
    ];

    public function __construct(
        private readonly Client $client,
        private readonly ProviderMediaFetcher $mediaFetcher,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly CostCalculator $calc,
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
    public function generateComposition(
        Model $model,
        array $params = []
    ): Traversable {
        $custom = true;

        if (isset($params['instrumental']) && (bool) $params['instrumental']) {
            $custom = false;
        } elseif (isset($params['tags']) && trim($params['tags']) !== '') {
            $custom = true;
        }

        $data = [
            'mv' => str_replace('aimlapi/', '', $model->value),
        ];

        if (isset($params['prompt'])) {
            $data[$custom ? 'prompt' : 'gpt_description_prompt'] = $params['prompt'];
        }

        if (isset($params['instrumental'])) {
            $data['make_instrumental'] = (bool) $params['instrumental'];
        }

        if ($custom) {
            if (isset($params['tags']) && trim($params['tags']) !== '') {
                $data['tags'] = $params['tags'];
            }
        }

        $resp = $this->client->sendRequest(
            'POST',
            '/v2/generate/audio/suno-ai/clip/',
            $data,
        );
        $content = $resp->getBody()->getContents();
        $data = json_decode($content);

        if ($resp->getStatusCode() !== 201) {
            throw new ApiException(
                'Failed to generate composition: '
                . ($data?->message ?? ''),
            );
        }

        $processing = [];
        foreach ($data->clip_ids as $id) {
            $processing[$id] = (object)[
                'id' => $id,
                'status' => 'submitted',
            ];
        }

        while (true) {
            foreach ($processing as $id => $gen) {
                $resp = $this->client->sendRequest(
                    'GET',
                    '/v2/generate/audio/suno-ai/clip/?status=queued&clip_id='
                    . $gen->id,
                );
                $content = json_decode($resp->getBody()->getContents());

                if ($resp->getStatusCode() !== 200) {
                    throw new ApiException(
                        'Failed to check composition status.'
                        . ($content?->message ?? ''),
                    );
                }

                $processing[$id] = $content;
                $gen = $content;

                if (in_array($gen->status, ['complete', 'completed'])) {
                    $audioUrl = trim((string) ($gen->audio_url ?? ''));
                    if ($audioUrl === '') {
                        throw new ApiException(
                            'AIMLAPI returned an invalid composition URL.',
                        );
                    }
                    $audioMedia = $this->mediaFetcher
                        ->fetchAimlapiAudio($audioUrl);

                    $image = null;
                    if (!empty($gen->image_url)) {
                        $imageMedia = $this->mediaFetcher->fetchAimlapiImage(
                            (string) $gen->image_url,
                        );
                        $image = imagecreatefromstring($imageMedia->body);
                        if (!$image) {
                            throw new ApiException(
                                'AIMLAPI returned an invalid composition image.',
                            );
                        }
                    }

                    $cost = $this->calc->calculate(
                        // Fixed provider price split across returned clips.
                        157500 / count($data->clip_ids),
                        $model
                    );

                    $audioContent = $this->streamFactory->createStream(
                        $audioMedia->body,
                    );
                    $extension = match ($audioMedia->contentType) {
                        'audio/aac' => 'aac',
                        'audio/flac' => 'flac',
                        'audio/mp4' => 'm4a',
                        'audio/ogg' => 'ogg',
                        'audio/wav' => 'wav',
                        'audio/webm' => 'webm',
                        default => 'mp3',
                    };

                    $prompt = isset($gen->metadata->prompt)
                        && trim((string) $gen->metadata->prompt) !== ''
                            ? (string) $gen->metadata->prompt
                            : null;
                    $tags = isset($gen->metadata->tags)
                        && trim((string) $gen->metadata->tags) !== ''
                            ? (string) $gen->metadata->tags
                            : null;
                    $details = new CompositionDetails(
                        $prompt,
                        $tags,
                    );

                    $title = isset($gen->title)
                        && trim((string) $gen->title) !== ''
                            ? (string) $gen->title
                            : null;

                    yield new CompositionResponse(
                        $audioContent,
                        $cost,
                        $image,
                        new Title($title),
                        $details,
                        $extension,
                        $audioMedia->contentType,
                    );

                    unset($processing[$id]);
                } elseif ($gen->status === 'error') {
                    // Handle error state
                    unset($processing[$id]);
                }
            }

            if (empty($processing)) {
                break;
            }

            sleep(5);
        }
    }
}
