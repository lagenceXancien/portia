<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\ValueObjects\Title;
use Billing\Domain\ValueObjects\CreditCount;

class TitleResult
{
    /**
     * @param Title $title The generated title, or an empty Title when there
     *                     was nothing worth naming.
     * @param CreditCount $cost What the call cost. Zero when the workspace
     *                          brought its own key, or when the operator has
     *                          switched off charging for titles.
     */
    public function __construct(
        public readonly Title $title,
        public readonly CreditCount $cost,
    ) {}
}
