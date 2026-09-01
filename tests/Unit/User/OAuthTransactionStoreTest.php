<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use User\Infrastructure\SSO\Exceptions\InvalidOAuthTransactionException;
use User\Infrastructure\SSO\OAuthTransactionStore;

final class OAuthTransactionStoreTest extends TestCase
{
    private Connection $connection;
    private OAuthTransactionStore $store;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(<<<'SQL'
CREATE TABLE oauth_transaction (
    state_hash VARCHAR(64) NOT NULL PRIMARY KEY,
    provider VARCHAR(32) NOT NULL,
    code_verifier VARCHAR(128) NOT NULL,
    nonce VARCHAR(128) DEFAULT NULL,
    browser_binding_hash VARCHAR(64) NOT NULL,
    intent VARCHAR(8) NOT NULL,
    link_user_id BLOB DEFAULT NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL
)
SQL);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($this->connection);
        $this->store = new OAuthTransactionStore($em);
    }

    public function testCreatesPkceS256NonceAndConsumesExactlyOnce(): void
    {
        $started = $this->store->begin('google', true);

        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $started->state);
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{86}\z/', $started->codeVerifier);
        self::assertNotNull($started->nonce);
        self::assertSame(
            $this->base64Url(hash('sha256', $started->codeVerifier, true)),
            $started->codeChallenge
        );

        $consumed = $this->store->consume(
            $started->state,
            'google',
            $started->browserBinding,
        );
        self::assertSame($started->codeVerifier, $consumed->codeVerifier);
        self::assertSame($started->nonce, $consumed->nonce);

        $this->expectException(InvalidOAuthTransactionException::class);
        $this->store->consume(
            $started->state,
            'google',
            $started->browserBinding,
        );
    }

    public function testWrongBrowserBindingOrProviderCannotConsumeTransaction(): void
    {
        $started = $this->store->begin('github', false);

        foreach (
            [
            ['github', $this->base64Url(random_bytes(32))],
            ['google', $started->browserBinding],
            ] as [$provider, $binding]
        ) {
            try {
                $this->store->consume($started->state, $provider, $binding);
                self::fail('A mismatched OAuth transaction must be rejected.');
            } catch (InvalidOAuthTransactionException) {
                self::assertSame(1, (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM oauth_transaction'
                ));
            }
        }

        $this->store->consume(
            $started->state,
            'github',
            $started->browserBinding,
        );
        self::assertSame(0, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM oauth_transaction'
        ));
    }

    public function testExpiredTransactionIsRejectedAndDestroyed(): void
    {
        $started = $this->store->begin('google', true);
        $this->connection->executeStatement(
            "UPDATE oauth_transaction SET expires_at = '2000-01-01 00:00:00'"
        );

        try {
            $this->store->consume(
                $started->state,
                'google',
                $started->browserBinding,
            );
            self::fail('An expired OAuth transaction must be rejected.');
        } catch (InvalidOAuthTransactionException) {
            self::assertSame(0, (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM oauth_transaction'
            ));
        }
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
