<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Image\ImageServiceInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ImageToolModelCatalog
{
    /** @var list<string> */
    private array $models = [];

    public function __construct(
        AiServiceFactoryInterface $aiServiceFactory,
        private ?WorkspaceModelAccessService $modelAccess = null,
    ) {
        foreach ($aiServiceFactory->list(ImageServiceInterface::class) as $service) {
            foreach ($service->getSupportedModels() as $model) {
                $this->models[] = $model->value;
            }
        }
    }

    /** @return list<string> */
    public function all(): array
    {
        return $this->models;
    }

    /** @return list<string> */
    public function accessibleTo(WorkspaceEntity $workspace): array
    {
        return array_values(array_filter(
            $this->models,
            fn(string $model): bool => $this->modelAccess === null
                || $this->modelAccess->isAccessible($workspace, $model, 'image'),
        ));
    }
}
