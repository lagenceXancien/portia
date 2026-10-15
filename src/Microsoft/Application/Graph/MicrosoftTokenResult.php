<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

use DateTimeImmutable;
use DomainException;

final readonly class MicrosoftTokenResult
{
    /** @param list<string> $scopes */
    public function __construct(
        public string $accessToken,
        public ?string $refreshToken,
        public DateTimeImmutable $expiresAt,
        public array $scopes,
        public ?string $idToken = null,
    ) {
        if ($accessToken === '' || $expiresAt <= new DateTimeImmutable()) {
            throw new DomainException('Microsoft token result is invalid.');
        }
    }

    /** @return array{access_token:string,refresh_token:string,expires_at:string,scopes:list<string>} */
    public function __debugInfo(): array
    {
        return [
            'access_token' => '[redacted]',
            'refresh_token' => $this->refreshToken === null ? '[absent]' : '[redacted]',
            'expires_at' => $this->expiresAt->format(DATE_ATOM),
            'scopes' => $this->scopes,
            'id_token' => $this->idToken === null ? '[absent]' : '[redacted]',
        ];
    }
}
