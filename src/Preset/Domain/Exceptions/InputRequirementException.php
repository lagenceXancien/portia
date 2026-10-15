<?php

declare(strict_types=1);

namespace Preset\Domain\Exceptions;

use Exception;
use Preset\Domain\ValueObjects\InputRequirements;
use Throwable;

class InputRequirementException extends Exception
{
    public function __construct(
        public readonly InputRequirements $requirements,
        public readonly int $given,
        ?Throwable $previous = null
    ) {
        parent::__construct($this->describe(), 0, $previous);
    }

    /**
     * Built only from the template's own limits, so it is safe to show the
     * user as is.
     */
    public function describe(): string
    {
        $min = $this->requirements->min;
        $max = $this->requirements->max;

        if ($this->given < $min) {
            return sprintf(
                'This template needs at least %d input image%s.',
                $min,
                $min === 1 ? '' : 's'
            );
        }

        return sprintf(
            'This template accepts at most %d input image%s.',
            (int) $max,
            $max === 1 ? '' : 's'
        );
    }
}
