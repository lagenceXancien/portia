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
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

class ImageService extends AbstractBaseService implements ImageServiceInterface
{
    public function __construct(
        private Client $client,
        private CostCalculator $calc,
        private CdnInterface $cdn,
        private ModelRegistry $registry,
        private BillingService $billing,
        private EntityManagerInterface $em,
        private SafeFileRemover $files,
        #[Inject('option.features.is_safety_enabled')]
        private bool $checkSafety = true
    ) {
        parent::__construct($registry, 'openai', 'image');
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

        if ($model->value === 'gpt-image-1') {
            $data['moderation'] = $this->checkSafety ? 'auto' : 'low';
        }

        $resources = [];
        $temporaryPaths = [];
        if (
            isset($params['images'])
            && is_array($params['images'])
            && count($params['images']) > 0
        ) {
            /** @var UploadedFileInterface $image */
            foreach ($params['images'] as $image) {
                $filename = (string) $image->getClientFilename();
                $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
                // The extension comes from the client: keep it out of the
                // temporary path unless it is a plain short token.
                if (preg_match('/\A[a-z0-9]{1,8}\z/', $ext) !== 1) {
                    $ext = 'bin';
                }
                $path = $this->files->temporaryDirectory() . '/' . uniqid('openai-input-', true) . '.' . $ext;
                $image->moveTo($path);
                $temporaryPaths[] = $path;

                $resource = fopen($path, 'r');
                $resources[] = $resource;

                $data['image[]'] = $resource;
            }

            if (count($resources) > 0) {
                $endpoint = '/v1/images/edits';
                $headers['Content-Type'] = 'multipart/form-data';
            }
        }

        try {
            $resp = $this->client->sendRequest('POST', $endpoint, $data, headers: $headers);
        } finally {
            $this->billing->release($workspace, $estimate, $model);
        }

        $resp = json_decode($resp->getBody()->getContents());

        foreach ($resources as $resource) {
            try {
                fclose($resource);
            } catch (Throwable $th) {
                // Failed to close the resource; the file is removed below anyway.
            }
        }
        foreach ($temporaryPaths as $temporaryPath) {
            $this->files->removeFile(
                $temporaryPath,
                FileRemovalPurpose::TEMPORARY,
                (string) $user->getId()->getValue(),
                (string) $workspace->getId()->getValue(),
            );
        }

        if (!isset($resp->data) || !is_array($resp->data) || count($resp->data) === 0) {
            throw new DomainException('Failed to generate image');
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
        $entity->setState(State::COMPLETED);

        return $entity;
    }
}
