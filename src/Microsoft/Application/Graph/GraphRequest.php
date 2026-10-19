<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

use DomainException;

final readonly class GraphRequest
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $method,
        public string $pathOrNextLink,
        public ?string $body = null,
        public array $headers = [],
        public ?string $idempotencyKey = null,
    ) {
        if (!in_array($method, ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new DomainException('Unsupported Graph HTTP method.');
        }
        if ($pathOrNextLink === '' || strlen($pathOrNextLink) > 4096) {
            throw new DomainException('Invalid Graph request target.');
        }
        foreach ($headers as $name => $value) {
            if (strtolower($name) === 'authorization' || preg_match('/[\r\n]/', $name . $value) === 1) {
                throw new DomainException('Invalid Graph request headers.');
            }
        }
        if ($idempotencyKey !== null && preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $idempotencyKey) !== 1) {
            throw new DomainException('Invalid Graph idempotency key.');
        }
    }

    public function isSafeOrIdempotent(): bool
    {
        return in_array($this->method, ['GET', 'HEAD', 'PUT', 'DELETE'], true)
            || $this->idempotencyKey !== null;
    }
}
