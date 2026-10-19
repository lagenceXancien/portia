<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Entities\MemoryEntity;
use Billing\Domain\ValueObjects\CreditCount;

/**
 * Issue d'un rappel. `strategy` dit lequel des deux etages a servi, ce qui est
 * la seule facon d'observer en production que le cas gratuit couvre bien la
 * longue traine des utilisateurs.
 */
final class MemoryRetrievalResult
{
    /** Tous les souvenirs injectes tels quels, sans embedding ni credit. */
    public const VERBATIM = 'verbatim';

    /** Classement semantique + lexical, un embedding par tour. */
    public const HYBRID = 'hybrid';

    /** Le fournisseur d'embeddings a echoue : on retombe sur le lexical seul. */
    public const LEXICAL = 'lexical';

    /**
     * @param list<MemoryEntity> $memories
     */
    public function __construct(
        public readonly array $memories,
        public readonly int $totalCount,
        public readonly string $strategy,
        public readonly CreditCount $cost,
    ) {
    }

    public static function empty(): self
    {
        return new self([], 0, self::VERBATIM, new CreditCount(0));
    }

    public function returnedCount(): int
    {
        return count($this->memories);
    }

    public function isEmpty(): bool
    {
        return $this->memories === [];
    }
}
