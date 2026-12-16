<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\StoredFileRequestHandler;
use Presentation\Services\StoredFileDelivery;
use Presentation\Services\StoredFileUrlRewriter;
use Shared\Infrastructure\FileSystem\CdnInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * US-072: a stored file is reached through a redirection to a storage URL
 * signed for a short time; a refusal looks like a missing file.
 */
final class StoredFileRequestHandlerTest extends TestCase
{
    public function testAuthorizedCallerIsRedirectedToTheSignedStorageUrl(): void
    {
        $user = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('Test'));
        $delivery = $this->createMock(StoredFileDelivery::class);
        $delivery->method('validity')->willReturn(300);
        $delivery->expects(self::once())
            ->method('storageUrl')
            ->with('dossier/image.png', ['expires' => '1', 'signature' => 'abc'], $user)
            ->willReturn('https://storage.example.test/bucket/uploads/dossier/image.png?X-Amz-Signature=1');

        $response = (new StoredFileRequestHandler($delivery))->handle(
            (new ServerRequest())
                ->withAttribute('path', 'dossier/image.png')
                ->withAttribute(UserEntity::class, $user)
                ->withQueryParams(['expires' => '1', 'signature' => 'abc']),
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertStringStartsWith('https://storage.example.test/', $response->getHeaderLine('Location'));
        self::assertSame('private, max-age=270', $response->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
    }

    public function testRefusalAndMissingFileAreTheSameAnswer(): void
    {
        $delivery = $this->createMock(StoredFileDelivery::class);
        $delivery->expects(self::once())
            ->method('storageUrl')
            ->with('dossier/image.png', [], null)
            ->willReturn(null);

        $response = (new StoredFileRequestHandler($delivery))->handle(
            (new ServerRequest())->withAttribute('path', 'dossier/image.png'),
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('', $response->getHeaderLine('Location'));
        self::assertStringNotContainsString('storage', (string) $response->getBody());
    }

    public function testRedirectionIsNotCachedLongerThanItIsValid(): void
    {
        $delivery = $this->createMock(StoredFileDelivery::class);
        $delivery->method('validity')->willReturn(30);
        $delivery->method('storageUrl')->willReturn('https://storage.example.test/x');

        $response = (new StoredFileRequestHandler($delivery))->handle(
            (new ServerRequest())->withAttribute('path', 'x'),
        );

        self::assertSame('private, max-age=0', $response->getHeaderLine('Cache-Control'));
    }

    public function testPublicPageContentGetsSignedUrlsForStoredFilesOnly(): void
    {
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('getUrl')->willReturnCallback(
            static fn (string $path): string => 'https://app.example.test/uploads/' . $path,
        );
        $cdn->method('getTemporaryUrl')->willReturnCallback(
            static fn (string $path, ?int $ttl): string => 'https://app.example.test/uploads/'
                . $path . '?signed=' . $ttl,
        );

        $content = (new StoredFileUrlRewriter($cdn))->sign([
            'nodes' => [
                ['data' => ['image' => ['url' => 'https://app.example.test/uploads/ws/u/a.png']]],
                ['data' => ['video' => ['url' => 'https://app.example.test/uploads/b.mp4?expires=1&signature=old']]],
            ],
            'title' => 'See https://app.example.test/uploads/ws/u/a.png in the text',
            'external' => 'https://cdn.example.org/uploads/c.png',
            'traversal' => 'https://app.example.test/uploads/../private/uploads/secret.txt',
            'count' => 3,
            'enabled' => true,
            'nothing' => null,
        ]);

        self::assertSame(
            'https://app.example.test/uploads/ws/u/a.png?signed=3600',
            $content['nodes'][0]['data']['image']['url'],
        );
        self::assertSame(
            'https://app.example.test/uploads/b.mp4?signed=3600',
            $content['nodes'][1]['data']['video']['url'],
            'an expired signature is replaced',
        );
        self::assertSame('See https://app.example.test/uploads/ws/u/a.png in the text', $content['title']);
        self::assertSame('https://cdn.example.org/uploads/c.png', $content['external']);
        self::assertSame(
            'https://app.example.test/uploads/../private/uploads/secret.txt',
            $content['traversal'],
        );
        self::assertSame([3, true, null], [$content['count'], $content['enabled'], $content['nothing']]);
    }
}
