<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Luma;

use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Progress;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\BlurhashGenerator;
use Shared\Infrastructure\FileSystem\CdnInterface;
use stdClass;
use Throwable;

class VideoWebhookProcessor
{
    public function __construct(
        private ProviderMediaFetcher $mediaFetcher,
        private CdnInterface $cdn,
        private CostCalculator $calc,
        private BillingService $billing,
    ) {
    }

    public function __invoke(
        VideoEntity $entity,
        stdClass $data
    ): void {
        $user = $entity->getUser();
        $ws = $entity->getWorkspace();

        if ($entity->getMeta('generation_stopped')) {
            $this->cleanupProviderInputs($entity);
            return;
        }

        // Update state
        $state = $data->state ?? null;
        match ($state) {
            'failed' => $entity->setState(State::FAILED),
            'queued' => $entity->setState(State::QUEUED),
            'dreaming' => $entity->setState(State::PROCESSING),
            'completed' => $entity->setState(State::COMPLETED),
            default => null,
        };

        if ($entity->getState() == State::FAILED) {
            if (isset($data->failure_reason) && $data->failure_reason !== null) {
                $entity->addMeta('failure_reason', $data->failure_reason);
            }

            $reserved = new CreditCount(
                (float) ($entity->getMeta('reserved_credit') ?: 0)
            );
            $this->billing->release($ws, $reserved, $entity->getModel());
            $this->cleanupProviderInputs($entity);

            return;
        }


        // Update progress
        $progress = null;
        if (
            $entity->getState() == State::PROCESSING
            && isset($data->assets->progress_video)
            && $data->assets->progress_video !== null
        ) {
            // Extract progress percentage from URL
            if (preg_match('/\/(\d+)\.mp4$/', $data->assets->progress_video, $matches)) {
                $progress = (int) $matches[1];
            }
        }

        $entity->setProgress(new Progress($progress));


        // Update cover image
        if (
            !$entity->getCoverImage()
            && isset($data->assets->image)
            && filter_var($data->assets->image, FILTER_VALIDATE_URL)
        ) {
            $resp = $this->mediaFetcher->fetchLumaImage($data->assets->image);
            $content = $resp->body;

            $img = imagecreatefromstring($content);
            if (!$img) {
                throw new ApiException('Luma returned an unsupported cover image.');
            }

            $width = imagesx($img);
            $height = imagesy($img);
            $blurHash = BlurhashGenerator::generateBlurHash($img, $width, $height);
            imagedestroy($img);

            $key = $this->cdn->generatePath(
                $this->imageExtensionForContentType($resp->contentType),
                $ws,
                $user,
            );
            $this->cdn->write($key, $content);

            $imgFile = new ImageFileEntity(
                new Storage($this->cdn->getAdapterLookupKey()),
                new ObjectKey($key),
                new Url($this->cdn->getUrl($key)),
                new Size(strlen($content)),
                new Width($width),
                new Height($height),
                $blurHash,
            );

            $entity->setCoverImage($imgFile);

            if (!$entity->hasMeta('luma_cost_calculated')) {
                $cost = $this->calculateCost(
                    $entity->getModel(),
                    $data,
                    $width,
                    $height
                );

                $entity->addCost($cost);
                $entity->addMeta('luma_cost_calculated', true);

                $reserved = new CreditCount(
                    (float) ($entity->getMeta('reserved_credit') ?: 0)
                );
                $this->billing->release($ws, $reserved, $entity->getModel());
                $this->billing->consume($ws, $cost, $entity->getModel());
            }
        }

        if (
            !$entity->getOutputFile()
            && isset($data->assets->video)
            && filter_var($data->assets->video, FILTER_VALIDATE_URL)
        ) {
            $resp = $this->mediaFetcher->fetchLumaVideo($data->assets->video);
            $content = $resp->body;

            $ext = $this->extensionForContentType($resp->contentType);
            $key = $this->cdn->generatePath($ext, $ws, $user);
            $this->cdn->write($key, $content);

            $file = new FileEntity(
                new Storage($this->cdn->getAdapterLookupKey()),
                new ObjectKey($key),
                new Url($this->cdn->getUrl($key)),
                new Size(strlen($content)),
            );

            $entity->setOutputFile($file);
        }

        if ($entity->getState() === State::COMPLETED) {
            $this->cleanupProviderInputs($entity);
        }
    }

    public function cleanupProviderInputs(VideoEntity $entity): void
    {
        $keys = $entity->getMeta('provider_input_object_keys');
        if (!is_array($keys)) {
            return;
        }

        $remaining = [];
        foreach ($keys as $key) {
            if (!is_string($key) || trim($key) === '') {
                continue;
            }

            try {
                $this->cdn->delete($key);
            } catch (Throwable) {
                $remaining[] = $key;
            }
        }

        if ($remaining === []) {
            $entity->removeMeta('provider_input_object_keys');
        } else {
            $entity->addMeta('provider_input_object_keys', $remaining);
        }
    }

    private function extensionForContentType(string $type): string
    {
        return match (strtolower(trim(explode(';', $type)[0]))) {
            'video/quicktime' => 'mov',
            'video/webm' => 'webm',
            'video/x-m4v' => 'm4v',
            default => 'mp4',
        };
    }

    private function imageExtensionForContentType(string $type): string
    {
        return match (strtolower(trim(explode(';', $type)[0]))) {
            'image/avif' => 'avif',
            'image/gif' => 'gif',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => 'png',
        };
    }

    private function calculateCost(
        Model $model,
        stdClass $data,
        int $width,
        int $height
    ): CreditCount {
        $fps = 24;
        $duration = (int)($data->request->duration ?: 5);
        $ppf =  $width * $height;

        $total = $ppf * $duration * $fps + $ppf;

        return $this->calc->calculate(
            $total,
            $model
        );
    }
}
