<?php

declare(strict_types=1);

namespace ClientPresentation\Application\Services;

use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use DateTimeImmutable;

/**
 * Proof that a visitor gave the password of a protected presentation
 * (C2-33). The token expires, and it is bound to the password: changing or
 * removing the password invalidates every token issued before.
 */
final class ClientPresentationUnlockToken
{
    public const VALIDITY_SECONDS = 43_200;

    public function requiresPassword(ClientPresentationEntity $presentation): bool
    {
        return $this->passwordHash($presentation) !== '';
    }

    /** @return string|null Null when the presentation has no password: nothing to unlock. */
    public function issue(ClientPresentationEntity $presentation, ?DateTimeImmutable $now = null): ?string
    {
        if (!$this->requiresPassword($presentation)) {
            return null;
        }

        $expires = ($now ?? new DateTimeImmutable())->getTimestamp() + self::VALIDITY_SECONDS;

        return $expires . '.' . $this->signature($presentation, $expires);
    }

    /** True when the presentation needs no password, or when the token is a valid, unexpired proof. */
    public function accepts(
        ClientPresentationEntity $presentation,
        ?string $token,
        ?DateTimeImmutable $now = null
    ): bool {
        if (!$this->requiresPassword($presentation)) {
            return true;
        }

        $parts = explode('.', trim((string) $token), 2);
        if (count($parts) !== 2 || !ctype_digit($parts[0])) {
            return false;
        }

        $expires = (int) $parts[0];
        if ($expires <= ($now ?? new DateTimeImmutable())->getTimestamp()) {
            return false;
        }

        return hash_equals($this->signature($presentation, $expires), $parts[1]);
    }

    private function signature(ClientPresentationEntity $presentation, int $expires): string
    {
        return hash_hmac(
            'sha256',
            implode('|', [
                (string) $presentation->getPublicToken(),
                (string) $expires,
                $this->passwordHash($presentation),
            ]),
            (string) env('JWT_TOKEN')
        );
    }

    private function passwordHash(ClientPresentationEntity $presentation): string
    {
        $share = $presentation->getMetadata()['share'] ?? null;

        return is_array($share) ? trim((string) ($share['password_hash'] ?? '')) : '';
    }
}
