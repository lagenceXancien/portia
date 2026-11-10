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

        $framesConfig = $this->getModelConfig($model)['config']['frames'] ?? [];
        $frames = $this->frames($params, $framesConfig);
        $mode = $this->frameMode($frames, (string) $params['prompt'], $framesConfig);
        $encoded = array_map(
            fn (UploadedFileInterface $frame): array => ['url' => $this->provider->encodeFrame($frame)],
            $frames,
        );

        if ($mode === 'reference') {
            // Reference-to-video: the pictures guide the clip without fixing its
            // first frame, addressed as <IMAGE_0>… where the composer wrote @image1…
            $body['reference_images'] = $encoded;
            $body['prompt'] = preg_replace_callback(
                '/[@#]image(\d+)/i',
                fn (array $match): string => sprintf('<IMAGE_%d>', max(1, (int) $match[1]) - 1),
                (string) $body['prompt'],
            ) ?? $body['prompt'];
            // xAI renders references at 720p at most, and some models shorter.
            if ($body['resolution'] === '1080p') {
                $body['resolution'] = '720p';
            }
            $maxDuration = (int) ($framesConfig['reference_duration_max'] ?? 15);
            $body['duration'] = min($body['duration'], max(1, $maxDuration));
        } elseif ($encoded) {
            $body['image'] = $encoded[0];
            if ($mode === 'start_end') {
                $body['last_frame'] = $encoded[1];
            }
        }

        // VideoUploadProcessor reads this to decide how to treat the result.
        $entity->addMeta('input_image_count', count($encoded));

        $safeParams = [
            'prompt' => $params['prompt'],
            'duration' => $body['duration'],
            'aspect_ratio' => $body['aspect_ratio'],
            'resolution' => $body['resolution'],
        ];
        $entity->setRequestParams(RequestParams::fromArray($safeParams));

        $estimate = $this->calc->estimate(
            $model,
            params: array_replace($params, [
                'duration' => $body['duration'],
                'resolution' => $body['resolution'],
            ]),
        );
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

    /**
     * The uploaded pictures the card accepts, in the order the composer sent them.
     *
     * @return list<UploadedFileInterface>
     */
    private function frames(array $params, array $framesConfig): array
    {
        if (!isset($params['frames']) || !is_array($params['frames'])) {
            return [];
        }

        $limit = max(1, (int) ($framesConfig['limit'] ?? 1));
        $frames = array_slice(array_values($params['frames']), 0, $limit);
        foreach ($frames as $frame) {
            if (!$frame instanceof UploadedFileInterface) {
                throw new DomainException('Invalid video frame upload.');
            }
        }

        return $frames;
    }

    /**
     * What the pictures are: a start frame, a start and an end, or references.
     *
     * Same rule as the fal cards with reference_auto: an @image tag in the
     * prompt, or more pictures than the start/end pins take, makes them references.
     *
     * @param list<UploadedFileInterface> $frames
     */
    private function frameMode(array $frames, string $prompt, array $framesConfig): ?string
    {
        $count = count($frames);
        if ($count === 0) {
            return null;
        }

        $pins = ($framesConfig['last_frame'] ?? false) ? 2 : 1;
        if (
            ($framesConfig['reference_auto'] ?? false)
            && (preg_match('/[@#]image\d+/i', $prompt) === 1 || $count > $pins)
        ) {
            return 'reference';
        }

        return $count >= 2 && $pins === 2 ? 'start_end' : 'start';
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
