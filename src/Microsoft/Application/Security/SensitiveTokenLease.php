<?php

declare(strict_types=1);

namespace Microsoft\Application\Security;

use LogicException;

final class SensitiveTokenLease
{
    private bool $consumed = false;

    private ?string $token;

    public function __construct(string $token)
    {
        if ($token === '') {
            throw new LogicException('A token lease cannot be empty.');
        }
        $this->token = $token;
    }

    /**
     * @template T
     * @param callable(string): T $consumer
     * @return T
     */
    public function use(callable $consumer): mixed
    {
        if ($this->consumed) {
            throw new LogicException('The token lease has already been consumed.');
        }
        $this->consumed = true;
        $token = $this->token;
        $this->token = null;
        if ($token === null) {
            throw new LogicException('The token lease is unavailable.');
        }
        try {
            return $consumer($token);
        } finally {
            sodium_memzero($token);
        }
    }

    public function __toString(): string
    {
        throw new LogicException('Sensitive tokens cannot be converted to strings.');
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('Sensitive tokens cannot be serialized.');
    }

    /** @return array{token:string,consumed:bool} */
    public function __debugInfo(): array
    {
        return ['token' => '[redacted]', 'consumed' => $this->consumed];
    }
}
