<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\ValueObjects\Call;
use Exception;
use Throwable;

class CallException extends Exception
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?Call $call = null,
        private readonly bool $handledInUi = false,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getCall(): ?Call
    {
        return $this->call;
    }

    public function isHandledInUi(): bool
    {
        return $this->handledInUi;
    }
}
