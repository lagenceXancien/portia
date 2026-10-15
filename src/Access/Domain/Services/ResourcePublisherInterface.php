<?php

declare(strict_types=1);

namespace Access\Domain\Services;

use Access\Domain\ValueObjects\ResourceType;
use DateTimeInterface;

/**
 * Turns a resource's public link on and off.
 *
 * One adapter per module, because the modules genuinely differ: a Visual Studio
 * project stores a switch in its metadata, a client presentation runs a
 * lifecycle with an expiry. The shared part is the question being asked, not
 * the way each answers it.
 */
interface ResourcePublisherInterface
{
    public function supports(ResourceType $type): bool;

    public function current(object $resource): ResourcePublication;

    public function publish(object $resource, ?DateTimeInterface $expiresAt = null): ResourcePublication;

    /** Revokes the link. Whether the token survives is the module's business. */
    public function unpublish(object $resource): ResourcePublication;
}
