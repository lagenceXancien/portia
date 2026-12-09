<?php

declare(strict_types=1);

namespace Presentation\Services;

use RuntimeException;

/**
 * A step whose target person(s) exist in the workspace but cannot see the project folder.
 * Carries their identities so the launcher is alerted with a Share / Reassign choice rather
 * than a generic "no_one" block or silent omission.
 */
final class ProcessAccessException extends RuntimeException
{
    /** @param list<array{id: string, name: string}> $people */
    public function __construct(private array $people)
    {
        parent::__construct('no_folder_access');
    }

    /** @return list<array{id: string, name: string}> */
    public function people(): array
    {
        return $this->people;
    }
}
