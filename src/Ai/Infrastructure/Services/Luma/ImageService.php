<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Luma;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Image\ImageServiceInterface;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderImageUpload;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderSourceImage;
use Billing\Domain\Services\BillingService;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Easy\Container\Attributes\Inject;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\BlurhashGenerator;
use League\Flysystem\Visibility;
use Override;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Throwable;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class ImageService implements ImageServiceInterface
{
    /**
     * Luma: "You can use up to 4 images as references."
     * (https://docs.lumalabs.ai/docs/image-generation, 29/11/2026). Mirrors
     * `config.images.limit` of the Photon cards in config/registry/base.json.
     */
    public const MAX_REFERENCES = 4;

    /**
     * The docs' own `image_ref` example uses 0.85 and give no default; the
     * weight tunes how much the references steer the result.
     */
    private const REFERENCE_WEIGHT = 0.85;

    private array $models = [
        'luma/photon-1',
        'luma/photon-flash-1'
    ];

    public function __construct(
        private Client $client,
        private ProviderMediaFetcher $mediaFetcher,
        private CostCalculator $calc,
        private CdnInterface $cdn,
        private BillingService $billing,
        private EntityManagerInterface $em,
        #[Inject('option.features.imagine.is_enabled')]
        private bool $isToolEnabled = false,

        #[Inject('option.features.tools.generate_media.is_enabled')]
        private ?bool $isChatGenerationEnabled = false,
    ) {
        // Two doors to the same models. Hiding the standalone Imagine
        // app used to empty this list, which silently took image
        // generation out of chat too -- and only for the providers
        // that read the flag, so OpenAi and xAi kept working and the
        // behaviour looked arbitrary. Either surface being on is
        // reason enough to load them.
        if (!$this->isToolEnabled && !$this->isChatGenerationEnabled) {
            $this->models = [];
        }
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

    public function generateImage(
        WorkspaceEntity $workspace,
        UserEntity $user,
        Model $model,
        ?array $params = null
    ): ImageEntity {
        if (!$params || !array_key_exists('prompt', $params)) {
            throw new DomainException('A prompt is required.');
        }

        // Refused before any credit is reserved or any file written.
        // « Edit » (#701): the image to edit is the one Luma modifies
        // (`modify_image_ref`, a single image), read before the credits are
        // reserved. A reference beside it would not be sent: refused.
        $source = ProviderSourceImage::upload($this->cdn, $params);
        $images = $params['images'] ?? [];
        if (!is_array($images)) {
            throw new DomainException('Invalid Luma image uploads.');
        }
        $images = array_values($images);
        if ($source !== null && $images !== []) {
            throw new DomainException('Luma accepts at most one reference image.');
        }
        if (count($images) > self::MAX_REFERENCES) {
            throw new DomainException(
                'Luma accepts at most ' . self::MAX_REFERENCES
                . ' reference images.',
            );
        }

        $estimate = $this->calc->estimate($model, params: $params);
        $this->billing->reserve($workspace, $estimate, $model);
        $this->em->flush(); // Save the workspace with the allocated credits

        $body = [
            'generation_type' => 'image',
            'prompt' => $params['prompt'],
            'sync' => true,
            'aspect_ratio' => '16:9', // default
            'model' => preg_replace('/^luma\//', '', $model->value),
        ];

        // aspect ratio
        $allowed = ['1:1', '16:9', '9:16', '4:3', '3:4', '21:9', '9:21'];
        if (
            isset($params['aspect_ratio'])
            && in_array($params['aspect_ratio'], $allowed)
        ) {
            $body['aspect_ratio'] = $params['aspect_ratio'];
        }

        $temporaryInputKeys = [];
        try {
            $references = [];
            // With an image to edit, it alone is sent (`modify_image_ref`);
            // otherwise the references go in `image_ref`.
            foreach ($source !== null ? [$source] : $images as $upload) {
                $image = ProviderImageUpload::fromUploadedFile($upload);

                $key = LumaTemporaryInputSweeper::temporaryPath(
                    $this->cdn->generatePath(
                        $image->extension,
                        $workspace,
                        $user,
                    ),
                );
                $temporaryInputKeys[] = $key;
                $this->cdn->write($key, $image->contents, [
                    // Luma currently accepts only publicly reachable inputs.
                    'visibility' => Visibility::PUBLIC,
                ]);

                $references[] = [
                    'url' => $this->cdn->getUrl($key),
                    'weight' => self::REFERENCE_WEIGHT,
                ];
            }

            if ($source !== null && $references !== []) {
                $body['modify_image_ref'] = [
                    'url' => $references[0]['url'],
                    'weight' => 1,
                ];
            } elseif ($references !== []) {
                $body['image_ref'] = $references;
            }

            $resp = $this->client->sendRequest(
                'POST',
                '/dream-machine/v1/generations/image',
                $body,
            );
        } finally {
            $this->billing->release($workspace, $estimate, $model);
            foreach ($temporaryInputKeys as $temporaryInputKey) {
                try {
                    $this->cdn->delete($temporaryInputKey);
                } catch (Throwable) {
                    // A failed cleanup must not hide the provider response,
                    // nor stop the other inputs from being deleted.
                }
            }
        }

        $payload = json_decode(ProviderResponseReader::read($resp));
        $url = is_object($payload)
            && isset($payload->assets)
            && is_object($payload->assets)
            ? trim((string) ($payload->assets->image ?? ''))
            : '';
        if ($url === '') {
            throw new ApiException('Luma did not return a usable image URL.');
        }

        $resp = $this->mediaFetcher->fetchLumaImage($url);
        $content = $resp->body;

        $cost = $this->calc->calculate(1, $model, params: $params);

        $img = imagecreatefromstring($content);
        if (!$img) {
            throw new ApiException('Luma returned an unsupported image output.');
        }

        $width = imagesx($img);
        $height = imagesy($img);
        $blurHash = BlurhashGenerator::generateBlurHash($img, $width, $height);
        imagedestroy($img);

        // Validate the decoded bitmap before it is made publicly available.
        $name = $this->cdn->generatePath(
            $this->extensionForContentType($resp->contentType),
            $workspace,
            $user,
        );
        $this->cdn->write($name, $content);

        $file = new ImageFileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($name),
            new Url($this->cdn->getUrl($name)),
            new Size(strlen($content)),
            new Width($width),
            new Height($height),
            $blurHash,
        );

        $storedRequest = $body;
        // The temporary input URLs are gone once the call returns.
        unset($storedRequest['image_ref']);
        unset($storedRequest['modify_image_ref']);

        $entity = new ImageEntity(
            $workspace,
            $user,
            $model,
            RequestParams::fromArray($storedRequest),
            $cost
        );

        $entity->setOutputFile($file);
        $entity->markCompleted();

        return $entity;
    }

    private function extensionForContentType(string $type): string
    {
        return match (strtolower(trim(explode(';', $type)[0]))) {
            'image/avif' => 'avif',
            'image/gif' => 'gif',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => 'png',
        };
    }
}
