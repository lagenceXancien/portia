<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use JsonException;
use RuntimeException;
use Watch\Domain\Services\EvidenceStorageInterface;

final class WatchPipelineArtifactStore
{
    public function __construct(private EvidenceStorageInterface $storage)
    {
    }

    /** @param array<string,mixed> $payload */
    public function put(string $runId, string $stage, array $payload): string
    {
        $key = $this->key($runId, $stage);
        $this->storage->put(
            $key,
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
        return $key;
    }

    /** @return array<string,mixed> */
    public function get(string $runId, string $stage): array
    {
        try {
            $payload = json_decode($this->storage->read($this->key($runId, $stage)), true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('Watch pipeline artifact is invalid.', previous: $error);
        }
        if (!is_array($payload)) {
            throw new RuntimeException('Watch pipeline artifact is invalid.');
        }
        return $payload;
    }

    public function exists(string $runId, string $stage): bool
    {
        return $this->storage->exists($this->key($runId, $stage));
    }

    public function deleteRun(string $runId): void
    {
        $this->storage->deletePrefix($this->prefix($runId));
    }

    public function key(string $runId, string $stage): string
    {
        if (!in_array($stage, WatchPipelineStage::ORDER, true)) {
            throw new RuntimeException('Invalid watch pipeline artifact key.');
        }
        return sprintf('%s/%s.json', $this->prefix($runId), $stage);
    }

    private function prefix(string $runId): string
    {
        if (!preg_match('/^[a-zA-Z0-9-]+$/', $runId)) {
            throw new RuntimeException('Invalid watch pipeline artifact key.');
        }
        return sprintf('_pipeline/%s', $runId);
    }
}
