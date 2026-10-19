<?php

declare(strict_types=1);

namespace Access\Application\Services;

use Access\Domain\Services\ResourcePublication;
use Access\Domain\Services\ResourcePublisherInterface;
use Access\Domain\ValueObjects\ResourceType;

/**
 * Finds the adapter that knows how to publish a given resource, and answers
 * "nothing to publish here" for every type that has no public link at all —
 * which is most of them. A folder or an assistant is not shareable by link,
 * and the interface must be able to say so rather than offer a dead switch.
 */
final class ResourcePublisherRegistry
{
    /** @var list<ResourcePublisherInterface> */
    private array $publishers;

    public function __construct(ResourcePublisherInterface ...$publishers)
    {
        $this->publishers = array_values($publishers);
    }

    public function supports(ResourceType $type): bool
    {
        return $this->for($type) !== null;
    }

    public function for(ResourceType $type): ?ResourcePublisherInterface
    {
        foreach ($this->publishers as $publisher) {
            if ($publisher->supports($type)) {
                return $publisher;
            }
        }

        return null;
    }

    public function current(ResourceType $type, object $resource): ResourcePublication
    {
        return $this->for($type)?->current($resource) ?? new ResourcePublication(false);
    }
}
