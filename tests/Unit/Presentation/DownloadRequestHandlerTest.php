<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use File\Application\Commands\ReadFileCommand;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Infrastructure\FileService;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\StoredFileAccessControl;
use Presentation\RequestHandlers\App\DownloadRequestHandler;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * C2-32: a signed download link is served only to a user who may read the
 * file, and a link dated in the future is refused. Before this correction
 * any logged-in user could follow any valid link, and a future date never
 * expired.
 */
final class DownloadRequestHandlerTest extends TestCase
{
    private const KEY = 'espace/rapport.pdf';

    public function testTheOwnerDownloadsTheFile(): void
    {
        $file = $this->file();
        $time = time() - 60;
        $access = $this->createMock(StoredFileAccessControl::class);
        $access->method('canRead')->with(self::isInstanceOf(UserEntity::class), self::KEY)->willReturn(true);
        $service = $this->createMock(FileService::class);
        $service->method('getFileContents')->with($file)->willReturn('contenu du rapport');

        $response = $this->handler($file, $service, $access)
            ->handle($this->request($file, $time, $this->token($file, $time)));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('contenu du rapport', (string) $response->getBody());
        self::assertStringContainsString('rapport.pdf', $response->getHeaderLine('Content-Disposition'));
    }

    public function testAUserWhoMayNotReadTheFileIsSentBackToTheApp(): void
    {
        $file = $this->file();
        $time = time() - 60;
        $access = $this->createMock(StoredFileAccessControl::class);
        $access->method('canRead')->willReturn(false);
        $service = $this->createMock(FileService::class);
        $service->expects(self::never())->method('getFileContents');

        $response = $this->handler($file, $service, $access)
            ->handle($this->request($file, $time, $this->token($file, $time)));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/app', $response->getHeaderLine('Location'));
        self::assertSame('', (string) $response->getBody());
    }

    public function testARequestWithoutAUserIsSentBackToTheApp(): void
    {
        $file = $this->file();
        $time = time() - 60;
        $access = $this->createMock(StoredFileAccessControl::class);
        $access->expects(self::never())->method('canRead');
        $service = $this->createMock(FileService::class);
        $service->expects(self::never())->method('getFileContents');

        $request = $this->request($file, $time, $this->token($file, $time))->withoutAttribute(UserEntity::class);
        $response = $this->handler($file, $service, $access)->handle($request);

        self::assertSame(302, $response->getStatusCode());
    }

    /** @dataProvider linksOutOfTheirValidity */
    public function testALinkOutsideItsValidityIsRefusedBeforeAnyLookup(int $offset): void
    {
        $file = $this->file();
        $time = time() + $offset;
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $access = $this->createMock(StoredFileAccessControl::class);
        $access->expects(self::never())->method('canRead');
        $handler = new DownloadRequestHandler($this->createStub(FileService::class), $dispatcher, $access);

        $response = $handler->handle($this->request($file, $time, $this->token($file, $time)));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/app', $response->getHeaderLine('Location'));
    }

    /** @return iterable<string, array{int}> */
    public static function linksOutOfTheirValidity(): iterable
    {
        yield 'dated one minute in the future' => [60];
        yield 'dated one year in the future' => [365 * 86400];
        yield 'older than one hour' => [-3601];
    }

    public function testAWrongSignatureIsRefusedBeforeTheOwnerCheck(): void
    {
        $file = $this->file();
        $time = time() - 60;
        $access = $this->createMock(StoredFileAccessControl::class);
        $access->expects(self::never())->method('canRead');

        $response = $this->handler($file, $this->createStub(FileService::class), $access)
            ->handle($this->request($file, $time, str_repeat('0', 64)));

        self::assertSame(302, $response->getStatusCode());
    }

    private function handler(
        FileEntity $file,
        FileService $service,
        StoredFileAccessControl $access,
    ): DownloadRequestHandler {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (object $command) use ($file): FileEntity {
            self::assertInstanceOf(ReadFileCommand::class, $command);
            self::assertTrue($command->id->equals($file->getId()));

            return $file;
        });

        return new DownloadRequestHandler($service, $dispatcher, $access);
    }

    private function request(FileEntity $file, int $time, string $token): ServerRequest
    {
        $user = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('Test'));

        return (new ServerRequest())
            ->withAttribute('id', (string) $file->getId())
            ->withAttribute('time', (string) $time)
            ->withAttribute('token', $token)
            ->withAttribute(UserEntity::class, $user);
    }

    private function token(FileEntity $file, int $time): string
    {
        return hash('sha256', $time . $file->getId() . env('JWT_TOKEN'));
    }

    private function file(): FileEntity
    {
        return new FileEntity(
            new Storage('local'),
            new ObjectKey(self::KEY),
            new Url('https://app.example.test/uploads/' . self::KEY),
            new Size(18),
        );
    }
}
