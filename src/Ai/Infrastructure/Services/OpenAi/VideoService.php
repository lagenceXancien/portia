<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Exceptions\ModelNotSupportedException;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\Video\VideoServiceInterface;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\InputMediaStore;
use Billing\Domain\Services\BillingService;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Psr\Http\Message\StreamFactoryInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class VideoService extends AbstractBaseService implements VideoServiceInterface
{
    public function __construct(
        private Client $client,
        private CostCalculator $calc,
        private CdnInterface $cdn,
        private InputMediaStore $inputs,
        private ModelRegistry $registry,
        private BillingService $billing,
        private EntityManagerInterface $em,
        private StreamFactoryInterface $streamFactory,
    ) {
        parent::__construct($registry, 'openai', 'video');
    }

    #[Override]
    public function generateVideo(
        WorkspaceEntity $workspace,
        UserEntity $user,
        Model $model,
        ?array $params = null
    ): VideoEntity {
        if (!$this->supportsModel($model)) {
            throw new ModelNotSupportedException(
                self::class,
                $model
            );
        }

        if (!$params || !array_key_exists('prompt', $params)) {
            throw new DomainException('A prompt is required.');
        }

        $estimate = $this->calc->estimate($model, params: $params);

        $this->billing->reserve($workspace, $estimate, $model);
        $this->em->flush(); // Save the workspace with the allocated credits

        $endpoint = '/v1/videos';
        $data = [
            'prompt' => $params['prompt'],
            'model' => $model->value
        ];
        $headers = [];

        if (array_key_exists('aspect_ratio', $params)) {
            $data['size'] = $params['aspect_ratio'];
        }

        if (array_key_exists('duration', $params)) {
            $data['seconds'] = $params['duration'];
        }

        // A frame the provider cannot take, or a storage read that fails, is
        // a failure like the request itself: the reservation goes back.
        try {
            if (isset($params['frames'])) {
                // Already on the CDN -- the command handler stored it before we
                // were called, and the store hands back that same object rather
                // than writing the bytes twice.
                $key = $this->inputs
                    ->store($params['frames'][0], $workspace, $user)
                    ->getObjectKey()
                    ->value;

                $data['input_reference'] = $this->streamFactory
                    ->createStreamFromResource($this->cdn->readStream($key));
                $headers['Content-Type'] = 'multipart/form-data';
            }

            $resp = $this->client->sendRequest('POST', $endpoint, $data, headers: $headers);
        } catch (Throwable $th) {
            $this->billing->release($workspace, $estimate, $model);
            throw $th;
        }

        $entity = new VideoEntity(
            $workspace,
            $user,
            $model,
            RequestParams::fromArray($params)
        );

        $content = $resp->getBody()->getContents();
        $content = json_decode($content);

        $externalId = "openai/" . $content->id;
        $entity->setExternalId(new ExternalId($externalId));

        // Only what was really reserved (#703): a workspace on its own provider
        // key, or an Agent's take paid by its mission, reserved nothing here.
        $billable = $this->billing->isBillable($workspace, $model);
        $entity->addMeta('reserved_credit', $billable ? $estimate->value : 0);

        return $entity;
    }
}
