<?php

declare(strict_types=1);

namespace Ai\Domain\Services;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ItemType;
use Shared\Domain\ValueObjects\MaxResults;

/**
 * The place of an image or a video in the Studio batch it was launched with
 * (#718): « 4 times » makes 4 creations, one request each, which share a mark
 * kept with their settings (`params.batch`, studio-batch.js).
 *
 * Its rank is its place among that batch's creations still in the Library,
 * in launch order: the order of the Créations row (creation time to the
 * second, then the id, a UUIDv7). Only the author's own creations of the
 * workspace count, so a mark repeated elsewhere changes nothing.
 */
final class BatchRank
{
    /** Far more than a batch holds (16): a forged mark keeps the lookup bounded. */
    private const MAX_SIBLINGS = 64;

    public function __construct(private LibraryItemRepositoryInterface $items)
    {
    }

    /** The batch's mark, or null for a creation made on its own. */
    public static function mark(AbstractLibraryItemEntity $item): ?string
    {
        $mark = $item->getRequestParams()->batch ?? null;

        return is_string($mark) && trim($mark) !== '' ? $mark : null;
    }

    /** From 1; null outside a batch. */
    public function of(AbstractLibraryItemEntity $item): ?int
    {
        $mark = self::mark($item);
        $type = match (true) {
            $item instanceof ImageEntity => ItemType::IMAGE,
            $item instanceof VideoEntity => ItemType::VIDEO,
            default => null,
        };
        if ($mark === null || $type === null) {
            return null;
        }

        // The creation itself counts even before it is stored: the answer to
        // its own request is written before the flush.
        $batch = [(string) $item->getId() => $item];
        $found = $this->items
            ->filterByWorkspace($item->getWorkspace())
            ->filterByType($type)
            ->filterByRequestParam('batch', $mark)
            ->setMaxResults(new MaxResults(self::MAX_SIBLINGS));

        foreach ($found as $other) {
            if (
                ($type === ItemType::IMAGE ? $other instanceof ImageEntity : $other instanceof VideoEntity)
                && $other->getWorkspace()->getId()->equals($item->getWorkspace()->getId())
                && $other->getUser()->getId()->equals($item->getUser()->getId())
                && self::mark($other) === $mark
            ) {
                $batch[(string) $other->getId()] = $other;
            }
        }

        $order = array_values($batch);
        usort($order, static fn (AbstractLibraryItemEntity $a, AbstractLibraryItemEntity $b): int => [
            $a->getCreatedAt()->format('Y-m-d H:i:s'),
            (string) $a->getId(),
        ] <=> [
            $b->getCreatedAt()->format('Y-m-d H:i:s'),
            (string) $b->getId(),
        ]);

        foreach ($order as $index => $other) {
            if ($other->getId()->equals($item->getId())) {
                return $index + 1;
            }
        }

        return null;
    }
}
