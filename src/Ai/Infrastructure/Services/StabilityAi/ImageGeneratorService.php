<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\StabilityAi;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Exceptions\ModelNotSupportedException;
use Ai\Domain\Image\ImageServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderImageUpload;
use Billing\Domain\Services\BillingService;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\BlurhashGenerator;
use Override;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class ImageGeneratorService implements ImageServiceInterface
{
    /** Stability docs: one `image` per Ultra request (read 2026-11-27). */
    private const MAX_REFERENCE_IMAGES = 1;

    /** Required by the provider as soon as an image is sent. */
    private const DEFAULT_STRENGTH = 0.5;

    private array $models = [
        'sd-ultra',
        'sd-core',
        'stable-diffusion-xl-1024-v1-0',
        'stable-diffusion-v1-6',
    ];

    public function __construct(
        private Client $client,
        private CostCalculator $calc,
        private CdnInterface $cdn,
        private ModelRegistry $registry,
        private BillingService $billing,
        private EntityManagerInterface $em,

        #[Inject('option.features.imagine.is_enabled')]
        private bool $isToolEnabled = false,

        #[Inject('option.features.tools.generate_media.is_enabled')]
        ?bool $isChatGenerationEnabled = false,
    ) {
        $models = [];

        // Two doors to the same models. Hiding the standalone Imagine
        // app used to empty this list, which silently took image
        // generation out of chat too -- and only for the providers
        // that read the flag, so OpenAi and xAi kept working and the
        // behaviour looked arbitrary. Either surface being on is
        // reason enough to load them.
        if ($isToolEnabled || $isChatGenerationEnabled) {
            foreach ($this->registry['directory'] as $service) {
                foreach ($service['models'] as $model) {
                    if (
                        $model['type'] === 'image'
                        && ($model['enabled'] ?? false)
                        && in_array($model['key'], $this->models)
                    ) {
                        $models[] = $model['key'];
                    }
                }
            }
        }

        $this->models = $models;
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
    public function generateImage(
        WorkspaceEntity $workspace,
        UserEntity $user,
        Model $model,
        ?array $params = null
    ): ImageEntity {
        if (!$this->supportsModel($model)) {
            throw new ModelNotSupportedException(
                self::class,
                $model
            );
        }

        if (!$params || !array_key_exists('prompt', $params)) {
            throw new DomainException('Missing parameter: prompt');
        }

        // Checked before the credits are reserved, like the xAI adapter.
        $reference = $this->referenceImage($model, $params);
        unset($params['images']);
        if ($reference !== null) {
            $params['strength'] = $this->strength($params['strength'] ?? null);
        } else {
            unset($params['strength']);
        }

        $estimate = $this->calc->estimate($model, params: $params);
        $this->billing->reserve($workspace, $estimate, $model);
        $this->em->flush(); // Save the workspace with the allocated credits

        try {
            if (in_array($model->value, ['sd-ultra', 'sd-core'])) {
                return $this->ultra(
                    $workspace,
                    $user,
                    $model,
                    $params,
                    $reference,
                );
            }

            if (in_array($model->value, ['sd3-large', 'sd3-large-turbo', 'sd3-medium'])) {
                return $this->sd3($workspace, $user, $model, $params);
            }

            return $this->legacy($workspace, $user, $model, $params);
        } finally {
            $this->billing->release($workspace, $estimate, $model);
        }
    }

    /**
     * The one starting image Stable Image Ultra takes (docs read 2026-11-27),
     * or null. Only sd-ultra reads an image; the other models ignore it as
     * they always did.
     */
    private function referenceImage(Model $model, array $params): ?ProviderImageUpload
    {
        if ($model->value !== 'sd-ultra') {
            return null;
        }

        // SD Ultra is not an edit model: a library source image (the Edit
        // action: `source_image_id`, turned into these fields by ImagesApi)
        // would be dropped and a paid text-to-image run instead.
        foreach (['source_image_url', 'source_image_object_key'] as $key) {
            if (($params[$key] ?? '') !== '') {
                throw new DomainException(
                    'SD Ultra cannot edit an existing image; attach it as a reference instead.',
                );
            }
        }

        $images = $params['images'] ?? [];
        if (!is_array($images)) {
            throw new DomainException('Invalid Stability AI image uploads.');
        }

        if (count($images) > self::MAX_REFERENCE_IMAGES) {
            throw new DomainException(
                'Stability AI accepts at most ' . self::MAX_REFERENCE_IMAGES
                    . ' reference image.',
            );
        }

        foreach ($images as $image) {
            if (!$image instanceof UploadedFileInterface) {
                throw new DomainException('Invalid Stability AI image upload.');
            }

            return new ProviderImageUpload($image);
        }

        return null;
    }

    /** `strength` is required with an image, between 0 and 1. */
    private function strength(mixed $value): float
    {
        if ($value === null || $value === '') {
            return self::DEFAULT_STRENGTH;
        }

        if (!is_numeric($value) || $value < 0 || $value > 1) {
            throw new DomainException(
                'The image strength must be between 0 and 1.',
            );
        }

        return (float) $value;
    }

    private function ultra(
        WorkspaceEntity $workspace,
        UserEntity $user,
        Model $model,
        ?array $params = null,
        ?ProviderImageUpload $reference = null,
    ): ImageEntity {
        $data = [
            'prompt' => $params['prompt']
        ];

        if ($reference !== null) {
            $data['image'] = $reference;
            $data['strength'] = (string) $params['strength'];
        }

        if (array_key_exists('negative_prompt', $params)) {
            $data['negative_prompt'] = $params['negative_prompt'];
        }

        if (array_key_exists('aspect_ratio', $params)) {
            $data['aspect_ratio'] = $params['aspect_ratio'];
        }

        if (array_key_exists('style', $params)) {
            $data['style_preset'] = $params['style'];
        }

        $resp = $this->client->sendRequest(
            'POST',
            '/v2beta/stable-image/generate/' . substr($model->value, 3),
            $data,
            headers: [
                'Content-Type' => 'multipart/form-data',
            ]
        );

        $body = json_decode($resp->getBody()->getContents());
        $content = base64_decode($body->image);

        $cost = $this->calc->calculate(1, $model, params: $params);

        $file = $this->saveImage($content, $workspace, $user);

        $entity = new ImageEntity(
            $workspace,
            $user,
            $model,
            RequestParams::fromArray($params),
            $cost
        );

        $entity->setOutputFile($file);
        $entity->markCompleted();

        return $entity;
    }

    private function sd3(
        WorkspaceEntity $workspace,
        UserEntity $user,
        Model $model,
        ?array $params = null
    ): ImageEntity {
        $data = [
            'prompt' => $params['prompt'],
            'model' => $model->value,
        ];

        if (array_key_exists('aspect_ratio', $params)) {
            $data['aspect_ratio'] = $params['aspect_ratio'];
        }

        if (array_key_exists('negative_prompt', $params)) {
            $data['negative_prompt'] = $params['negative_prompt'];
        }

        $resp = $this->client->sendRequest(
            'POST',
            '/v2beta/stable-image/generate/sd3',
            $data,
            headers: [
                'Content-Type' => 'multipart/form-data',
            ]
        );

        $body = json_decode($resp->getBody()->getContents());
        $content = base64_decode($body->image);
        $cost = $this->calc->calculate(1, $model, params: $params);

        $file = $this->saveImage($content, $workspace, $user);

        $entity = new ImageEntity(
            $workspace,
            $user,
            $model,
            RequestParams::fromArray($params),
            $cost
        );

        $entity->setOutputFile($file);
        $entity->markCompleted();

        return $entity;
    }

    private function legacy(
        WorkspaceEntity $workspace,
        UserEntity $user,
        Model $model,
        ?array $params = null
    ): ImageEntity {
        $data = [
            'text_prompts' => [
                [
                    'text' => $params['prompt'],
                    'weight' => 1
                ]
            ]
        ];

        if (array_key_exists('size', $params)) {
            $dimensions = explode('x', $params['size'], 2);

            if (count($dimensions) === 2) {
                $data['width'] = $dimensions[0];
                $data['height'] = $dimensions[1];
            }
        }

        foreach (['sampler', 'clip_guidance_preset', 'style'] as $key) {
            if (array_key_exists($key, $params)) {
                $data[$key] = $params[$key];
            }
        }

        if (array_key_exists('negative_prompt', $params)) {
            $data['text_prompts'][] = [
                'text' => $params['negative_prompt'],
                'weight' => -1
            ];
        }

        $resp = $this->client->sendRequest(
            'POST',
            '/v1/generation/' . $model->value . '/text-to-image',
            $data
        );

        $body = json_decode($resp->getBody()->getContents());
        $artifact = $body->artifacts[0];
        $content = base64_decode($artifact->base64);

        $cost = $this->calc->calculate(1, $model, params: $params);

        $file = $this->saveImage($content, $workspace, $user);

        $entity = new ImageEntity(
            $workspace,
            $user,
            $model,
            RequestParams::fromArray($params),
            $cost
        );

        $entity->setOutputFile($file);
        $entity->markCompleted();

        return $entity;
    }

    /**
     * Save image content to CDN and return ImageFileEntity.
     */
    private function saveImage(
        string $content,
        WorkspaceEntity $workspace,
        UserEntity $user
    ): ImageFileEntity {
        $name = $this->cdn->generatePath('png', $workspace, $user);
        $this->cdn->write($name, $content);

        $img = imagecreatefromstring($content);
        $width = imagesx($img);
        $height = imagesy($img);

        return new ImageFileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($name),
            new Url($this->cdn->getUrl($name)),
            new Size(strlen($content)),
            new Width($width),
            new Height($height),
            BlurhashGenerator::generateBlurHash($img, $width, $height),
        );
    }
}
