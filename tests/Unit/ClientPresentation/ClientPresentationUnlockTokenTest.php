<?php

declare(strict_types=1);

namespace Tests\Unit\ClientPresentation;

use ClientPresentation\Application\Services\ClientPresentationUnlockToken;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/**
 * C2-33: the proof that the password of a shared presentation was given
 * expires and dies with the password.
 */
final class ClientPresentationUnlockTokenTest extends TestCase
{
    public function testAnIssuedTokenIsAcceptedUntilItExpires(): void
    {
        $presentation = $this->presentation('secret');
        $tokens = new ClientPresentationUnlockToken();
        $issued = new DateTimeImmutable('2026-10-05 10:00:00');

        $token = $tokens->issue($presentation, $issued);

        self::assertNotNull($token);
        self::assertTrue($tokens->accepts($presentation, $token, $issued));
        self::assertTrue($tokens->accepts($presentation, $token, $issued->modify('+11 hours')));
        self::assertFalse($tokens->accepts($presentation, $token, $issued->modify('+12 hours')), 'expired');
    }

    public function testATokenDiesWithThePasswordItProves(): void
    {
        $presentation = $this->presentation('secret');
        $tokens = new ClientPresentationUnlockToken();
        $token = $tokens->issue($presentation);

        $presentation->setMetadata(['share' => ['password_hash' => password_hash('other', PASSWORD_DEFAULT)]]);

        self::assertFalse($tokens->accepts($presentation, $token));
    }

    public function testATokenOfAnotherPresentationIsRefused(): void
    {
        $tokens = new ClientPresentationUnlockToken();
        $token = $tokens->issue($this->presentation('secret'));

        self::assertFalse($tokens->accepts($this->presentation('secret'), $token));
    }

    /** @dataProvider forgedTokens */
    public function testAForgedTokenIsRefused(?string $token): void
    {
        $presentation = $this->presentation('secret');

        self::assertFalse((new ClientPresentationUnlockToken())->accepts($presentation, $token));
    }

    /** @return iterable<string, array{string|null}> */
    public static function forgedTokens(): iterable
    {
        yield 'absent' => [null];
        yield 'empty' => [''];
        yield 'without signature' => ['9999999999'];
        yield 'garbage' => ['not.a-token'];
        yield 'far future with a wrong signature' => ['9999999999.' . str_repeat('0', 64)];
    }

    public function testATamperedExpiryIsRefused(): void
    {
        $presentation = $this->presentation('secret');
        $tokens = new ClientPresentationUnlockToken();
        [, $signature] = explode('.', (string) $tokens->issue($presentation), 2);

        self::assertFalse($tokens->accepts($presentation, '9999999999.' . $signature));
    }

    public function testAPresentationWithoutPasswordNeedsNoToken(): void
    {
        $presentation = $this->presentation(null);
        $tokens = new ClientPresentationUnlockToken();

        self::assertFalse($tokens->requiresPassword($presentation));
        self::assertNull($tokens->issue($presentation));
        self::assertTrue($tokens->accepts($presentation, null));
    }

    private function presentation(?string $password): ClientPresentationEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $presentation = new ClientPresentationEntity($workspace, $user, $folder, 'Client deck', ['blocks' => []]);
        if ($password !== null) {
            $presentation->setMetadata(['share' => ['password_hash' => password_hash($password, PASSWORD_DEFAULT)]]);
        }
        $presentation->publish();

        return $presentation;
    }
}
