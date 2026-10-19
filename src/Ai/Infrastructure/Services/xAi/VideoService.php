<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\xAi;

use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Exceptions\ModelNotSupportedException;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\State;
use Ai\Domain\Video\VideoServiceInterface;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Billing\Domain\Services\BillingService;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Psr\Http\Message\UploadedFileInterface;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class VideoService extends AbstractBaseService implements VideoServiceInterface
{
    private VideoProviderGateway $provider;
    private bool $webhooksEnabled;

    public function __construct(
        Client $client,
        private CostCalculator $calc,
        ModelRegistry $registry,
        private BillingService $billing,
        private EntityManagerInterface $em,
        private CanonicalPublicUrl $publicUrls,
        #[Inject('option.xai.webhook_secret')]
        private ?string $webhookSecret = null,
        #[Inject('config.security.provider_webhooks_enabled')]
        mixed $webhooksEnabled = null,
    ) {
        parent::__construct($registry, 'xai', 'video');
        $this->provider = new VideoProviderGateway($client);
        // Configuration is an external boundary: only a native true enables it.
        $this->webhooksEnabled = $webhooksEnabled === true;
    }

    public function generateVideo(
        WorkspaceEntity $workspace,
        UserEntity $user,
        Model $model,
        ?array $params = null
    ): VideoEntity {
        if (!$this->supportsModel($model)) {
            throw new ModelNotSupportedException(self::class, $model);
        }

        if (!$this->webhooksEnabled || empty($this->webhookSecret)) {
            throw new DomainException(
                'Video generation is temporarily unavailable.'
            );
        }

        if (!$params || !array_key_exists('prompt', $params)) {
            throw new DomainException('A prompt is required.');
        }

        $entity = new VideoEntity(
            $workspace,
            $user,
            $model,
            RequestParams::fromArray($params)
        );
        $entity->setState(State::PROCESSING);

        $uploadUrl = $this->buildSignedUploadUrl($entity);

        $body = [
            'model' => $model->value,
            'prompt' => $params['prompt'],
            'duration' => (int) ($params['duration'] ?? 8),
            'aspect_ratio' => $params['aspect_ratio'] ?? '16:9',
            'resolution' => $params['resolution'] ?? '720p',
            'output' => [
                'upload_url' => $uploadUrl,
            ],
        ];

        $allowedAspectRatios = ['1:1', '16:9', '9:16', '4:3', '3:4', '3:2', '2:3'];
        if (
            isset($params['aspect_ratio'])
            && in_array($params['aspect_ratio'], $allowedAspectRatios)
        ) {
            $body['aspect_ratio'] = $params['aspect_ratio'];
        }

        $allowedResolutions = ['1080p', '720p', '480p'];
        if (
            isset($params['resolution'])
            && in_array($params['resolution'], $allowedResolutions)
        ) {
            $body['resolution'] = $params['resolution'];
        }

        $duration = (int) ($params['duration'] ?? 8);
        $duration = max(1, min(15, $duration));
        $body['duration'] = $duration;

        if (
            isset($params['frames'])
            && is_array($params['frames'])
            && count($params['frames']) > 0
        ) {
            $frame = $params['frames'][0];
            if (!$frame instanceof UploadedFileInterface) {
                throw new DomainException('Invalid video frame upload.');
            }
            $body['image'] = [
                'url' => $this->provider->encodeFrame($frame),
            ];
        }

        // VideoUploadProcessor reads this to decide how to treat the result.
        $entity->addMeta('input_image_count', isset($body['image']) ? 1 : 0);

        $safeParams = [
            'prompt' => $params['prompt'],
            'duration' => $body['duration'],
            'aspect_ratio' => $body['aspect_ratio'],
            'resolution' => $body['resolution'],
        ];
        $entity->setRequestParams(RequestParams::fromArray($safeParams));

        $estimate = $this->calc->estimate($model, params: $params);
        $this->billing->reserve($workspace, $estimate, $model);
        try {
            $this->em->flush();
            $requestId = $this->provider->startGeneration($body);
        } catch (Throwable $th) {
            $this->billing->release($workspace, $estimate, $model);
            throw $th;
        }

        $entity->addMeta('request_id', $requestId);
        $entity->addMeta('reserved_credit', $estimate->value);
        $entity->setExternalId(new ExternalId('xai/' . $requestId));

        return $entity;
    }

    private function buildSignedUploadUrl(VideoEntity $entity): string
    {
        $entityId = $entity->getId()->getValue()->toString();
        $timestamp = (string) time();
        $payload = $entityId . '|' . $timestamp;
        $signature = base64_encode(
            hash_hmac('sha256', $payload, $this->webhookSecret, true)
        );

        return $this->publicUrls->forPath(sprintf(
            '/webhooks/xai/%s?%s',
            $entityId,
            http_build_query(
                ['sig' => $signature, 't' => $timestamp],
                '',
                '&',
                PHP_QUERY_RFC3986,
            ),
        ));
    }
}
