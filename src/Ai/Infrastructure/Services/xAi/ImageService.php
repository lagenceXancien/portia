<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\xAi;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Exceptions\ModelNotSupportedException;
use Ai\Domain\Image\ImageServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderImageUpload;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderSourceImage;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\BlurhashGenerator;
use JsonException;
use Override;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class ImageService extends AbstractBaseService implements ImageServiceInterface
{
    /**
     * xAI docs: up to 5 source images for one image edit (read 2026-11-27),
     * the image to edit included.
     */
    private const MAX_REFERENCE_IMAGES = 5;

    public function __construct(
        private Client $client,
        private ProviderMediaFetcher $mediaFetcher,
        private ProviderResponseReader $responseReader,
        private CostCalculator $calc,
        private CdnInterface $cdn,
        ModelRegistry $registry,
        private BillingService $billing,
        private EntityManagerInterface $em,
    ) {
        parent::__construct($registry, 'xai', 'image');
    }

    /** @SuppressWarnings(PHPMD.StaticAccess) a stateless reader shared by the three adapters */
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
            throw new DomainException('A prompt is required.');
        }

        // « Edit » (#701): the image to edit leads the source images, read
        // and counted in the provider's limit before the credits are reserved.
        $source = ProviderSourceImage::upload($this->cdn, $params);
        if ($source !== null && is_array($params['images'] ?? [])) {
            $params['images'] = [$source, ...array_values($params['images'] ?? [])];
        }

        $endpoint = '/v1/images/generations';

        $data = [
            'prompt' => $params['prompt'],
            'model' => $model->value
        ];

        if (array_key_exists('aspect_ratio', $params)) {
            $data['aspect_ratio'] = $params['aspect_ratio'];
        }

        if (array_key_exists('quality', $params)) {
            $data['quality'] = $params['quality'];
        }

        if (array_key_exists('resolution', $params)) {
            $data['resolution'] = $params['resolution'];
        }

        $images = $params['images'] ?? [];
        if (!is_array($images)) {
            throw new DomainException('Invalid xAI image uploads.');
        }
        if (count($images) > self::MAX_REFERENCE_IMAGES) {
            throw new DomainException(
                'xAI accepts at most ' . self::MAX_REFERENCE_IMAGES
                    . ' reference images.',
            );
        }

        $imageInputs = [];
        foreach ($images as $image) {
            if (!$image instanceof UploadedFileInterface) {
                throw new DomainException('Invalid xAI image upload.');
            }

            $validated = new ProviderImageUpload($image);
            $dataUri = 'data:' . $validated->contentType . ';base64,'
                . base64_encode($validated->contents);
            $imageInputs[] = ['url' => $dataUri, 'type' => 'image_url'];
        }

        if ($imageInputs !== []) {
            $endpoint = '/v1/images/edits';
            $data[count($imageInputs) === 1 ? 'image' : 'images']
                = count($imageInputs) === 1
                ? $imageInputs[0]
                : $imageInputs;
        }

        $imageCount = count($imageInputs);
        $storedParams = $params;
        unset($storedParams['images']);

        $estimate = $this->calc->estimate($model, params: $params);
        $this->billing->reserve($workspace, $estimate, $model);
        try {
            $this->em->flush(); // Persist the credit reservation.
            $response = $this->client->sendRequest('POST', $endpoint, $data);
            try {
                $payload = json_decode(
                    $this->responseReader->read($response),
                    true,
                    64,
                    JSON_THROW_ON_ERROR,
                );
            } catch (JsonException $error) {
                throw new DomainException(
                    'xAI returned an invalid image response.',
                    previous: $error,
                );
            }

            $url = is_array($payload)
                && isset($payload['data'])
                && is_array($payload['data'])
                && isset($payload['data'][0])
                && is_array($payload['data'][0])
                && is_string($payload['data'][0]['url'] ?? null)
                ? trim($payload['data'][0]['url'])
                : '';
            if ($url === '') {
                throw new DomainException(
                    'xAI returned an invalid image URL.',
                );
            }
        } finally {
            $this->billing->release($workspace, $estimate, $model);
        }

        $media = $this->mediaFetcher->fetchXaiImage($url);
        $content = $media->body;
        $extension = match ($media->contentType) {
            'image/gif' => 'gif',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => 'png',
        };

        if ($imageCount > 0) {
            $inputCost = $this->calc->calculate(
                $imageCount,
                $model,
                CostCalculator::IMAGE,
            );
            $outputCost = $this->calc->calculate(
                1,
                $model,
                CostCalculator::OUTPUT,
            );
            $cost = new CreditCount(
                (float) $inputCost->value + (float) $outputCost->value,
            );
        } else {
            $cost = $this->calc->calculate(1, $model, params: $params);
        }

        $img = imagecreatefromstring($content);
        if (!$img) {
            throw new DomainException('xAI returned an invalid image.');
        }
        try {
            $width = imagesx($img);
            $height = imagesy($img);
            $blurHash = BlurhashGenerator::generateBlurHash(
                $img,
                $width,
                $height,
            );
        } finally {
            imagedestroy($img);
        }

        $name = $this->cdn->generatePath($extension, $workspace, $user);
        $file = new ImageFileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($name),
            new Url($this->cdn->getUrl($name)),
            new Size(strlen($content)),
            new Width($width),
            new Height($height),
            $blurHash,
        );

        $entity = new ImageEntity(
            $workspace,
            $user,
            $model,
            RequestParams::fromArray($storedParams),
            $cost
        );

        $entity->setOutputFile($file);
        $entity->markCompleted();

        try {
            $this->cdn->write($name, $content);
        } catch (Throwable $error) {
            try {
                $this->cdn->delete($name);
            } catch (Throwable) {
                // Preserve the storage error; orphan cleanup can retry.
            }
            throw $error;
        }

        return $entity;
    }
}
