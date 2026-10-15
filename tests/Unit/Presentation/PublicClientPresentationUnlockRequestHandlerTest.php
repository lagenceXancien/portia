<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use ClientPresentation\Application\Services\ClientPresentationPublicAccess;
use ClientPresentation\Application\Services\ClientPresentationUnlockToken;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\Api\PublicClientPresentationUnlockRequestHandler;
use Presentation\Security\PublicPresentationUnlockLimiter;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/**
 * C2-33: the password of a shared presentation cannot be guessed without
 * limit, and a correct password yields the proof that unlocks the files.
 * Before this correction the unlock endpoint had no attempt limit.
 */
final class PublicClientPresentationUnlockRequestHandlerTest extends TestCase
{
    private PersistentRateLimiter $rateLimiter;

    protected function setUp(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(
            'CREATE TABLE security_rate_limit ('
            . 'key_hash VARCHAR(64) PRIMARY KEY, '
            . 'attempts INTEGER NOT NULL, '
            . 'window_expires_at BIGINT NOT NULL)'
        );
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $this->rateLimiter = new PersistentRateLimiter($entityManager, 'test-unlock-hmac-key');
    }

    public function testTheRightPasswordUnlocksAndTheFilesCarryTheProof(): void
    {
        $presentation = $this->presentation();
        $response = $this->handler($presentation)->handle($this->request($presentation, 'secret'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $token = $body['unlock_token'];
        self::assertTrue((new ClientPresentationUnlockToken())->accepts($presentation, $token));
        $asset = $body['content']['blocks'][0]['data'];
        self::assertStringContainsString('&u=' . rawurlencode($token), $asset['preview_url']);
        self::assertStringContainsString('&u=' . rawurlencode($token), $asset['download_url']);
        self::assertArrayNotHasKey('metadata', $body);
    }

    public function testAWrongPasswordIsRefused(): void
    {
        $presentation = $this->presentation();
        $response = $this->handler($presentation)->handle($this->request($presentation, 'guess'));

        self::assertSame(403, $response->getStatusCode());
        self::assertStringNotContainsString('unlock_token', (string) $response->getBody());
    }

    public function testTheAttemptsOnALinkAreLimitedEvenFromManyAddresses(): void
    {
        $presentation = $this->presentation();
        $handler = $this->handler($presentation);

        for ($attempt = 1; $attempt <= PublicPresentationUnlockLimiter::PER_LINK; $attempt++) {
            $response = $handler->handle($this->request($presentation, 'guess-' . $attempt, '203.0.113.' . $attempt));
            self::assertSame(403, $response->getStatusCode(), 'attempt ' . $attempt);
        }

        $refused = $handler->handle($this->request($presentation, 'secret', '203.0.113.200'));

        self::assertSame(429, $refused->getStatusCode(), 'the right password no longer unlocks during the window');
        self::assertGreaterThan(0, (int) $refused->getHeaderLine('Retry-After'));
        self::assertSame('no-store', $refused->getHeaderLine('Cache-Control'));
        self::assertStringNotContainsString('unlock_token', (string) $refused->getBody());
    }

    public function testTheAttemptsOfOneAddressAreLimitedAcrossLinks(): void
    {
        $handler = $this->handler($this->presentation());

        for ($attempt = 1; $attempt <= PublicPresentationUnlockLimiter::PER_ADDRESS; $attempt++) {
            $request = (new ServerRequest())
                ->withAttribute('token', 'link-' . $attempt)
                ->withAttribute(ClientIpMiddleware::class, '203.0.113.9')
                ->withParsedBody(['password' => 'guess']);
            $handler->handle($request);
        }

        $refused = $handler->handle($this->request($this->presentation(), 'secret', '203.0.113.9'));

        self::assertSame(429, $refused->getStatusCode());
    }

    public function testTheHandlerKnowsTheClientAddress(): void
    {
        $attributes = (new ReflectionClass(PublicClientPresentationUnlockRequestHandler::class))->getAttributes();
        $middlewares = array_map(
            static fn ($attribute): mixed => $attribute->getArguments()[0] ?? null,
            array_filter(
                $attributes,
                static fn ($attribute): bool => str_ends_with($attribute->getName(), 'Middleware'),
            ),
        );

        self::assertContains(ClientIpMiddleware::class, $middlewares);
    }

    private function handler(ClientPresentationEntity $presentation): PublicClientPresentationUnlockRequestHandler
    {
        $presentations = $this->createMock(ClientPresentationRepositoryInterface::class);
        $presentations->method('ofPublicToken')->willReturn($presentation);
        $comments = $this->createMock(ClientPresentationCommentRepositoryInterface::class);
        $comments->method('filterByPresentation')->willReturnSelf();
        $comments->method('sortByCreated')->willReturnSelf();
        $comments->method('getIterator')->willReturn(new \ArrayIterator([]));

        return new PublicClientPresentationUnlockRequestHandler(
            $this->createStub(Validator::class),
            $presentations,
            $this->createStub(ClientPresentationRecipientRepositoryInterface::class),
            $comments,
            new ClientPresentationPublicAccess(),
            new PublicPresentationUnlockLimiter($this->rateLimiter),
            new ClientPresentationUnlockToken(),
        );
    }

    private function request(
        ClientPresentationEntity $presentation,
        string $password,
        string $address = '203.0.113.9',
    ): ServerRequest {
        return (new ServerRequest())
            ->withAttribute('token', $presentation->getPublicToken())
            ->withAttribute(ClientIpMiddleware::class, $address)
            ->withParsedBody(['password' => $password]);
    }

    private function presentation(): ClientPresentationEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $presentation = new ClientPresentationEntity($workspace, $user, $folder, 'Client deck', [
            'blocks' => [[
                'id' => 'asset-block',
                'type' => 'avataworkAsset',
                'data' => ['block_id' => 'asset-block', 'asset_type' => 'image', 'file_id' => 'file-123'],
            ]],
        ]);
        $presentation->setMetadata(['share' => ['password_hash' => password_hash('secret', PASSWORD_DEFAULT)]]);
        $presentation->publish();

        return $presentation;
    }
}
