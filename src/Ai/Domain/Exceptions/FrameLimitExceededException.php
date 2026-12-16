<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

/**
 * More frames were sent than the model's card takes. Raised before anything is
 * reserved, so a refused request holds no credit.
 */
class FrameLimitExceededException extends DomainException
{
    public function __construct(
        public readonly int $sent,
        public readonly int $limit,
    ) {
        parent::__construct(sprintf(
            'This model accepts at most %d image(s); %d were sent.',
            $limit,
            $sent
        ));
    }
}
