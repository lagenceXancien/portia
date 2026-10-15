<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\ValueObjects\Transcription;
use Billing\Domain\ValueObjects\CreditCount;
use Closure;
use File\Domain\Entities\FileEntity;

/**
 * Un audio rangé et transcrit : le texte, ce qu'il a coûté, et le fichier.
 *
 * `discard()` efface l'audio pour l'appelant dont la suite échoue — un titre
 * qui ne se génère pas, une entité qui ne s'enregistre pas. L'écriture et
 * l'effacement restent ainsi au même endroit.
 */
final class StoredTranscription
{
    public function __construct(
        public readonly Transcription $transcription,
        public readonly CreditCount $cost,
        public readonly FileEntity $file,
        private readonly Closure $cleanup,
    ) {
    }

    public function discard(): void
    {
        ($this->cleanup)();
    }
}
