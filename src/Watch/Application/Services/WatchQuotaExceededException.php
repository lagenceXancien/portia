<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;

final class WatchQuotaExceededException extends \RuntimeException
{
    public function __construct(
        public readonly string $quotaCode,
        public readonly ?float $required = null,
        public readonly ?float $remaining = null,
        public readonly ?DateTimeImmutable $resetsAt = null,
    ) {
        parent::__construct('The watch quota for this plan has been reached.');
    }

    /** @return array{required?:float,remaining?:float,resets_at?:string} */
    public function details(): array
    {
        $details = [];
        if ($this->required !== null) {
            $details['required'] = $this->required;
        }
        if ($this->remaining !== null) {
            $details['remaining'] = $this->remaining;
        }
        if ($this->resetsAt !== null) {
            $details['resets_at'] = $this->resetsAt->format(DATE_ATOM);
        }
        return $details;
    }
}
