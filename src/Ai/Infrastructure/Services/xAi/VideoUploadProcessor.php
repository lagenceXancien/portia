<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\xAi;

use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\CostCalculator;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Throwable;

class VideoUploadProcessor
{
    private VideoOutputFileFactory $files;

    public function __construct(
        private CdnInterface $cdn,
        private CostCalculator $calc,
        private BillingService $billing,
    ) {
        $this->files = new VideoOutputFileFactory($cdn);
    }

    public function __invoke(VideoEntity $entity, string $videoContent): void
    {
        if ($this->wasProcessed($entity)) {
            return;
        }
        $this->assertProcessable($entity);

        $user = $entity->getUser();
        $workspace = $entity->getWorkspace();

        $key = $this->cdn->generatePath('mp4', $workspace, $user);
        $written = false;
        try {
            $this->cdn->write($key, $videoContent);
            $written = true;

            $this->settleCost($entity);
            $entity->addMeta('xai_upload_processed', true);
            $entity->setOutputFile($this->files->create($key, $videoContent));
            $entity->markCompleted();
        } catch (Throwable $error) {
            if ($written) {
                $this->deleteFailedUpload($key);
            }
            throw $error;
        }
    }

    private function wasProcessed(VideoEntity $entity): bool
    {
        return $entity->getState()->isSuccess()
            || $entity->hasMeta('xai_upload_processed');
    }

    private function assertProcessable(VideoEntity $entity): void
    {
        if (
            $entity->getState() !== State::PROCESSING
            && $entity->getState() !== State::QUEUED
        ) {
            throw new DomainException('xAI video upload state is invalid.');
        }
    }

    private function settleCost(VideoEntity $entity): void
    {
        if ($entity->hasMeta('xai_cost_calculated')) {
            return;
        }

        $model = $entity->getModel();
        $requestParams = $entity->getRequestParams();
        $duration = $requestParams->duration ?? 8;
        $duration = is_numeric($duration) ? (int) $duration : 8;
        $duration = max(1, min(15, $duration));
        $cost = $this->calc->calculate($duration, $model, params: (array) $requestParams);

        $imageCount = (int) ($entity->getMeta('input_image_count') ?: 0);
        if ($imageCount > 0) {
            $imageCost = $this->calc->calculate(
                $imageCount,
                $model,
                CostCalculator::IMAGE,
            );
            $cost = new CreditCount(
                (float) ($cost->value ?? 0)
                + (float) ($imageCost->value ?? 0),
            );
        }

        $workspace = $entity->getWorkspace();
        $reserved = new CreditCount(
            (float) ($entity->getMeta('reserved_credit') ?: 0),
        );
        $this->billing->release($workspace, $reserved, $model);
        $this->billing->consume($workspace, $cost, $model);
        $entity->addCost($cost);
        $entity->addMeta('xai_cost_calculated', true);
    }

    private function deleteFailedUpload(string $key): void
    {
        try {
            $this->cdn->delete($key);
        } catch (Throwable) {
            // Preserve the processing failure; orphan cleanup can retry.
        }
    }
}
