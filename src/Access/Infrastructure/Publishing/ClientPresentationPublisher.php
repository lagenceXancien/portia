<?php

declare(strict_types=1);

namespace Access\Infrastructure\Publishing;

use Access\Domain\Services\ResourcePublication;
use Access\Domain\Services\ResourcePublisherInterface;
use Access\Domain\ValueObjects\ResourceType;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use DateTimeInterface;
use Override;

final class ClientPresentationPublisher implements ResourcePublisherInterface
{
    #[Override]
    public function supports(ResourceType $type): bool
    {
        return $type === ResourceType::CLIENT_PRESENTATION;
    }

    #[Override]
    public function current(object $resource): ResourcePublication
    {
        if (!$resource instanceof ClientPresentationEntity || !$resource->isPubliclyReadable()) {
            return new ResourcePublication(false);
        }

        return new ResourcePublication(true, $this->path($resource), $resource->getExpiresAt());
    }

    #[Override]
    public function publish(object $resource, ?DateTimeInterface $expiresAt = null): ResourcePublication
    {
        if (!$resource instanceof ClientPresentationEntity) {
            return new ResourcePublication(false);
        }

        // Re-publishing without an expiry must not silently drop a deadline the
        // owner set earlier through the presentation's own panel.
        $resource->publish($expiresAt ?? $resource->getExpiresAt());

        return $this->current($resource);
    }

    #[Override]
    public function unpublish(object $resource): ResourcePublication
    {
        if ($resource instanceof ClientPresentationEntity) {
            // Moves to DISABLED and keeps the token, which is the entity's own
            // semantic: revoking a link is not the same as sending the
            // presentation back to draft.
            $resource->disableShare();
        }

        return new ResourcePublication(false);
    }

    private function path(ClientPresentationEntity $presentation): ?string
    {
        $token = $presentation->getPublicToken();

        return $token === null || $token === '' ? null : '/p/' . $token;
    }
}
