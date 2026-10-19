<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Entities\MemoryEntity;
use Billing\Domain\ValueObjects\CreditCount;

/**
 * Issue d'une tentative d'enregistrement.
 *
 * `similar` porte les voisins de la bande basse : ni assez proches pour etre
 * fusionnes, ni assez lointains pour etre ignores. Les exposer au modele est ce
 * qui lui permet de decider d'un `replaces` de suivi — et a nous d'observer la
 * distribution reelle des similarites avant de toucher au seuil.
 */
final class MemorySaveResult
{
    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const DUPLICATE = 'duplicate';
    public const REJECTED = 'rejected';
    public const QUOTA_REACHED = 'quota_reached';

    /**
     * @param list<array{id: string, content: string, similarity: float}> $similar
     * @param list<string> $replaced
     */
    public function __construct(
        public readonly string $status,
        public readonly ?MemoryEntity $memory = null,
        public readonly array $replaced = [],
        public readonly array $similar = [],
        public readonly CreditCount $cost = new CreditCount(0),
        public readonly ?string $reason = null,
        public readonly ?MemoryUsage $usage = null,
    ) {
    }

    public function isPersisted(): bool
    {
        return in_array($this->status, [self::CREATED, self::UPDATED], true);
    }
}
