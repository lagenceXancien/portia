<?php

declare(strict_types=1);

namespace Access\Infrastructure\Publishing;

use Access\Domain\Services\ResourcePublication;
use Access\Domain\Services\ResourcePublisherInterface;
use Access\Domain\ValueObjects\ResourceType;
use DateTimeImmutable;
use DateTimeInterface;
use Override;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;

/**
 * A project's read-only share lives in its metadata as `read_only_share`,
 * written here exactly as the project's own endpoints write it so both paths
 * stay interchangeable.
 */
final class VisualStudioProjectPublisher implements ResourcePublisherInterface
{
    private const KEY = 'read_only_share';

    #[Override]
    public function supports(ResourceType $type): bool
    {
        return $type === ResourceType::VISUAL_STUDIO_PROJECT;
    }

    #[Override]
    public function current(object $resource): ResourcePublication
    {
        if (!$resource instanceof VisualStudioProjectEntity) {
            return new ResourcePublication(false);
        }

        $share = $this->share($resource);
        $token = is_string($share['token'] ?? null) ? $share['token'] : '';
        if (($share['enabled'] ?? false) !== true || $token === '') {
            return new ResourcePublication(false);
        }

        return new ResourcePublication(
            true,
            sprintf('/visual-studio/shared/%s/%s', $resource->getId(), $token),
        );
    }

    #[Override]
    public function publish(object $resource, ?DateTimeInterface $expiresAt = null): ResourcePublication
    {
        // Read-only Visual Studio links currently do not support expiration.
        unset($expiresAt);

        if (!$resource instanceof VisualStudioProjectEntity) {
            return new ResourcePublication(false);
        }

        $share = $this->share($resource);
        if (!is_string($share['token'] ?? null) || $share['token'] === '') {
            $share['token'] = bin2hex(random_bytes(24));
        }
        $share['enabled'] = true;
        $share['created_at'] ??= (new DateTimeImmutable())->format(DATE_ATOM);
        $share['updated_at'] = (new DateTimeImmutable())->format(DATE_ATOM);
        $this->store($resource, $share);

        return $this->current($resource);
    }

    #[Override]
    public function unpublish(object $resource): ResourcePublication
    {
        if (!$resource instanceof VisualStudioProjectEntity) {
            return new ResourcePublication(false);
        }

        $share = $this->share($resource);
        unset($share['token']);
        $share['enabled'] = false;
        $share['revoked_at'] = (new DateTimeImmutable())->format(DATE_ATOM);
        $share['updated_at'] = $share['revoked_at'];
        $this->store($resource, $share);

        return new ResourcePublication(false);
    }

    /** @return array<string,mixed> */
    private function share(VisualStudioProjectEntity $project): array
    {
        $metadata = $project->getMetadata() ?? [];

        return is_array($metadata[self::KEY] ?? null) ? $metadata[self::KEY] : [];
    }

    /** @param array<string,mixed> $share */
    private function store(VisualStudioProjectEntity $project, array $share): void
    {
        $metadata = $project->getMetadata() ?? [];
        $metadata[self::KEY] = $share;
        $project->setMetadata($metadata);
    }
}
