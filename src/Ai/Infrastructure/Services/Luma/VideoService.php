<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Luma;

use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\Video\VideoServiceInterface;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderImageUpload;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use Billing\Domain\Services\BillingService;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use League\Flysystem\Visibility;
use Override;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Throwable;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class VideoService implements VideoServiceInterface
{
    private array $models = [
        'luma/ray-1-6',
    ];

    public function __construct(
        private Client $client,
        private CostCalculator $calc,
        private CdnInterface $cdn,
        private BillingService $billing,
        private EntityManagerInterface $em,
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

    public function generateVideo(
        WorkspaceEntity $workspace,
        UserEntity $user,
        Model $model,
        ?array $params = null
    ): VideoEntity {
        if (!$params || !array_key_exists('prompt', $params)) {
            throw new DomainException('A prompt is required.');
        }

        $estimate = $this->calc->estimate($model, params: $params);
        $this->billing->reserve($workspace, $estimate, $model);
        $this->em->flush(); // Save the workspace with the allocated credits

        $entity = new VideoEntity(
            $workspace,
            $user,
            $model
        );

        $body = [
            'generation_type' => 'video',
            'prompt' => $params['prompt'],
            'aspect_ratio' => '16:9', // default
            'loop' => false, // default
            'model' => preg_replace('/^luma\//', '', $model->value),
            'resolution' => '1080p', // default
            'duration' => '5s', // default
        ];

        // aspect ratio
        $allowed = ['1:1', '16:9', '9:16', '4:3', '3:4', '21:9', '9:21'];
        if (
            isset($params['aspect_ratio'])
            && in_array($params['aspect_ratio'], $allowed)
        ) {
            $body['aspect_ratio'] = $params['aspect_ratio'];
        }

        // loop
        if (isset($params['loop'])) {
            $body['loop'] = (bool) $params['loop'];
        }

        // duration
        $allowed = [5, 9];
        if (
            isset($params['duration'])
            && in_array((int) $params['duration'], $allowed)
            && !in_array($model->value, ['luma/ray-1-6'])
        ) {
            $body['duration'] = ((int) $params['duration']) . 's';
        }

        // resolution
        $allowed = ['540p', '720p', '1080p', '4k'];
        if (
            isset($params['resolution'])
            && in_array($params['resolution'], $allowed)
        ) {
            $body['resolution'] = $params['resolution'];
        }

        if (in_array($model->value, ['luma/ray-1-6'])) {
            unset($body['duration']);
            unset($body['resolution']);
        }

        $temporaryInputKeys = [];
        try {
            if (isset($params['frames'])) {
                $body['keyframes'] = [];
                $i = 0;

                /** @var UploadedFileInterface $frame */
                foreach ($params['frames'] as $frame) {
                    $validated = ProviderImageUpload::fromUploadedFile($frame);

                    $key = LumaTemporaryInputSweeper::temporaryPath(
                        $this->cdn->generatePath(
                            $validated->extension,
                            $workspace,
                            $user,
                        ),
                    );
                    $temporaryInputKeys[] = $key;
                    $this->cdn->write($key, $validated->contents, [
                        // Luma currently accepts only publicly reachable inputs.
                        'visibility' => Visibility::PUBLIC,
                    ]);

                    $frame = [
                        'type' => 'image',
                        'url' => $this->cdn->getUrl($key),
                    ];

                    $body['keyframes']['frame' . $i] = $frame;
                    $i++;

                    if ($i > 1) {
                        break;
                    }
                }
            }

            $storedParams = $body;
            unset($storedParams['keyframes']);
            $entity->setRequestParams(RequestParams::fromArray($storedParams));

            $resp = $this->client->sendRequest(
                'POST',
                '/dream-machine/v1/generations',
                $body
            );
        } catch (Throwable $th) {
            $this->deleteTemporaryInputs($temporaryInputKeys);
            $this->billing->release($workspace, $estimate, $model);
            throw $th;
        }

        // A 2xx reply means Luma took the job and will bill it. One we cannot
        // read leaves no id to follow it: the reservation becomes the charge
        // instead of going back (#703). The public inputs go as before.
        try {
            $content = json_decode(ProviderResponseReader::read($resp));
            if (
                !is_object($content)
                || trim((string) ($content->id ?? '')) === ''
            ) {
                throw new ApiException(
                    'Luma did not return a usable generation identifier.',
                );
            }
        } catch (Throwable $th) {
            $this->deleteTemporaryInputs($temporaryInputKeys);
            $this->billing->release($workspace, $estimate, $model);
            $this->billing->consume($workspace, $estimate, $model);
            throw $th;
        }

        // Only what was really reserved (#703): an Agent's take paid by its
        // mission reserved nothing here.
        $billable = $this->billing->isBillable($workspace, $model);
        $entity->addMeta('reserved_credit', $billable ? $estimate->value : 0);
        $entity->addMeta('luma_id', trim((string) $content->id));
        if ($temporaryInputKeys !== []) {
            $entity->addMeta(
                'provider_input_object_keys',
                $temporaryInputKeys,
            );
        }

        return $entity;
    }

    /** @param list<string> $keys */
    private function deleteTemporaryInputs(array $keys): void
    {
        foreach ($keys as $key) {
            try {
                $this->cdn->delete($key);
            } catch (Throwable) {
                // The generation was not created, so an external orphan
                // sweeper remains the final safety net for this rare failure.
            }
        }
    }
}
