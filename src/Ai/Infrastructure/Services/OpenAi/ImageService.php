<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Exceptions\ModelNotSupportedException;
use Ai\Domain\Image\ImageServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\InputMediaStore;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderSourceImage;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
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
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class ImageService extends AbstractBaseService implements ImageServiceInterface
{
    /** OpenAI docs: « For GPT image models, you can provide up to 16 images » (read 2026-12-01). */
    private const MAX_INPUT_IMAGES = 16;

    public function __construct(
        private Client $client,
        private CostCalculator $calc,
        private CdnInterface $cdn,
        private InputMediaStore $inputs,
        private ModelRegistry $registry,
        private BillingService $billing,
        private EntityManagerInterface $em,

        #[Inject('option.features.is_safety_enabled')]
        private bool $checkSafety = true
    ) {
        parent::__construct($registry, 'openai', 'image');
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

        // « Edit » (#701): the image to edit goes first of the `image[]`
        // parts; checked before the credits are reserved.
        $sourceKey = ProviderSourceImage::objectKey($params);
        $uploadCount = isset($params['images']) && is_array($params['images'])
            ? count($params['images'])
            : 0;
        if ($uploadCount + ($sourceKey !== null ? 1 : 0) > self::MAX_INPUT_IMAGES) {
            throw new DomainException(
                'OpenAI accepts at most ' . self::MAX_INPUT_IMAGES . ' reference images.',
            );
        }

        $estimate = $this->calc->estimate($model, CostCalculator::OUTPUT);

        $this->billing->reserve($workspace, $estimate, $model);
        $this->em->flush(); // Save the workspace with the allocated credits

        $endpoint = '/v1/images/generations';
        $headers = [];

        $data = [
            'prompt' => $params['prompt'],
            'model' => $model->value
        ];

        if (array_key_exists('size', $params)) {
            $data['size'] = $params['size'];
        }

        if (array_key_exists('quality', $params)) {
            $data['quality'] = $params['quality'];
        }

        if (array_key_exists('style', $params)) {
            $data['style'] = $params['style'];
        }

        if (str_starts_with($model->value, 'gpt-image-')) {
            $data['moderation'] = $this->checkSafety ? 'auto' : 'low';
        }

        $resources = [];
        // A file the provider cannot take, or a storage read that fails, is
        // a failure like the request itself: the reservation goes back.
        try {
            if ($sourceKey !== null) {
                $source = $this->cdn->readStream($sourceKey);
                $resources[] = $source;
                $data['image[]'][] = $source;
            }

            if (
                isset($params['images'])
                && is_array($params['images'])
                && count($params['images']) > 0
            ) {
                /** @var UploadedFileInterface $image */
                foreach ($params['images'] as $image) {
                    // Read back off the CDN rather than moveTo()-ing the upload
                    // into a temp file: the move is destructive, and the copy the
                    // command handler already made is right there.
                    $key = $this->inputs
                        ->store($image, $workspace, $user)
                        ->getObjectKey()
                        ->value;

                    $resource = $this->cdn->readStream($key);
                    $resources[] = $resource;

                    // One `image[]` part per reference: a plain key would keep
                    // only the last image.
                    $data['image[]'][] = $resource;
                }
            }

            if (count($resources) > 0) {
                $endpoint = '/v1/images/edits';
                $headers['Content-Type'] = 'multipart/form-data';
            }

            // The image comes back in one block, once it is drawn.
            $resp = $this->client->sendRequest(
                'POST',
                $endpoint,
                $data,
                headers: $headers,
                timeout: Client::BLOCK_ANSWER_TIMEOUT,
            );
        } finally {
            $this->billing->release($workspace, $estimate, $model);
        }

        $resp = json_decode($resp->getBody()->getContents());

        foreach ($resources as $resource) {
            try {
                fclose($resource);
            } catch (Throwable $th) {
                // Failed to close the handle, this is not a big deal, so we
                // can ignore it
            }
        }

        if (!isset($resp->data) || !is_array($resp->data) || count($resp->data) === 0) {
            throw new DomainException('Image generation failed.');
        }

        $content = base64_decode($resp->data[0]->b64_json);

        if ($this->client->hasCustomKey()) {
            // Cost is not calculated for custom keys,
            $cost = new CreditCount(0);
        } else {
            $tc = $this->calc->calculate($resp->usage->input_tokens_details->text_tokens, $model, CostCalculator::INPUT);
            $ic = $this->calc->calculate($resp->usage->input_tokens_details->image_tokens, $model, CostCalculator::IMAGE);
            $oc = $this->calc->calculate($resp->usage->output_tokens, $model, CostCalculator::OUTPUT);
            $cost = new CreditCount($tc->value + $ic->value + $oc->value);
        }

        // Save image to CDN
        $name = $this->cdn->generatePath('png', $workspace, $user);
        $this->cdn->write($name, $content);

        $img = imagecreatefromstring($content);
        $width = imagesx($img);
        $height = imagesy($img);

        $file = new ImageFileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($name),
            new Url($this->cdn->getUrl($name)),
            new Size(strlen($content)),
            new Width($width),
            new Height($height),
            BlurhashGenerator::generateBlurHash($img, $width, $height),
        );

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
}
