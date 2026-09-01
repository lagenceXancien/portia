<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

use Adbar\Dot;
use Ai\Domain\Services\AiServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Shared\Infrastructure\Services\ModelRegistry;
use Override;
use Traversable;

abstract class AbstractBaseService implements AiServiceInterface
{
    protected ?array $models = null;

    public function __construct(
        private ModelRegistry $registry,
        private ?string $service = null,
        private ?string $type = null,
        private ?array $filters = null,
    ) {}

    #[Override]
    public function supportsModel(Model $model): bool
    {
        $this->parseDirectory();
        return array_key_exists($model->value, $this->models);
    }

    #[Override]
    public function getSupportedModels(): Traversable
    {
        $this->parseDirectory();

        foreach ($this->models as $key => $model) {
            yield new Model($key);
        }
    }

    protected function getModelConfig(Model $model): ?array
    {
        $this->parseDirectory();
        return $this->models[$model->value] ?? null;
    }

    protected function supportsStreaming(Model $model): bool
    {
        $config = $this->getModelConfig($model);

        return (bool) ($config['capabilities']['streaming'] ?? true);
    }

    /**
     * Parses and caches the available models from the registry.
     *
     * This method:
     * 1. Checks if models are already cached (returns early if they are)
     * 2. Filters the registry directory for the specified service
     * 3. Extracts and caches models of the specified type
     *
     * The cached models are stored in the $models property as an associative
     * array where the keys are model identifiers and the values are the model
     * configurations.
     *
     * @return void
     */
    private function parseDirectory(): void
    {
        if ($this->models !== null) {
            return;
        }

        $services = $this->registry['directory'] ?? [];
        $models = [];

        if ($this->service) {
            $services = array_filter(
                $services,
                fn($service) => $service['key'] === $this->service
            );
        }

        // Split filters: keys starting with "model." apply to the model config
        // (prefix stripped); all other keys apply to the service config.
        $serviceFilters = [];
        $modelFilters = [];

        foreach ($this->filters ?? [] as $path => $expected) {
            if (str_starts_with($path, 'model.')) {
                $modelFilters[substr($path, 6)] = $expected;
            } else {
                $serviceFilters[$path] = $expected;
            }
        }

        if ($serviceFilters) {
            $services = array_filter(
                $services,
                fn(array $service) => $this->matchesFilters($service, $serviceFilters)
            );
        }

        if (count($services) === 0) {
            $this->models = [];
            return;
        }

        foreach ($services as $service) {
            $models = array_merge(
                $models,
                array_filter(
                    $service['models'],
                    fn($model) => (!$this->type || $model['type'] === $this->type)
                        && ($model['enabled'] ?? false)
                        && (!$modelFilters || $this->matchesFilters($model, $modelFilters))
                )
            );
        }

        $this->models = array_reduce($models, function ($carry, $model) {
            $carry[$model['key']] = $model;
            return $carry;
        }, []);
    }

    private function matchesFilters(array $data, array $filters): bool
    {
        $dot = new Dot($data);

        foreach ($filters as $path => $expected) {
            // Normalise accidental double-dots (e.g. "capabilities..function_calling")
            $path = (string) preg_replace('/\.{2,}/', '.', $path);

            if (!$dot->has($path)) {
                return false;
            }

            if ($dot->get($path) != $expected) {
                return false;
            }
        }

        return true;
    }
}
