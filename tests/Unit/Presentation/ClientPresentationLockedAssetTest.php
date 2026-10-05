<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use ClientPresentation\Application\Services\ClientPresentationPublicAccess;
use ClientPresentation\Application\Services\ClientPresentationUnlockToken;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\Repositories\FileRepositoryInterface;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Infrastructure\FileService;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\StoredFileAccessControl;
use Presentation\RequestHandlers\ClientPresentationPublicAssetRequestHandler;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/**
 * C2-33: a password-protected presentation serves its files only with the
 * proof that the password was given. Before this correction the files were
 * served to whoever held the link, password or not.
 */
final class ClientPresentationLockedAssetTest extends TestCase
{
    private const KEY = 'espace/visuel.png';

    private ?FileEntity $fileFixture = null;

    public function testAProtectedPresentationServesNothingWithoutTheUnlockProof(): void
    {
        $presentation = $this->presentation();
        $file = $this->file();
        $files = $this->createMock(FileRepositoryInterface::class);
        $files->expects(self::never())->method('ofId');
        $access = $this->createMock(StoredFileAccessControl::class);
        $access->expects(self::never())->method('isOwnedByWorkspace');
        $handler = new ClientPresentationPublicAssetRequestHandler(
            $this->presentations($presentation),
            new ClientPresentationPublicAccess(),
            $files,
            $this->createStub(FileService::class),
            $this->cdn(),
            $access,
            new ClientPresentationUnlockToken(),
        );

        foreach ([null, 'forged.token', '9999999999.' . str_repeat('0', 64)] as $proof) {
            $request = $this->request($presentation, $file, 'preview');
            if ($proof !== null) {
                $request = $request->withQueryParams($request->getQueryParams() + ['u' => $proof]);
            }

            $response = $handler->handle($request);

            self::assertSame(403, $response->getStatusCode(), (string) $proof);
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        }
    }

    public function testAProtectedPresentationServesItsFilesWithTheUnlockProof(): void
    {
        $presentation = $this->presentation();
        $file = $this->file();
        $access = $this->createMock(StoredFileAccessControl::class);
        $access->method('isOwnedByWorkspace')->willReturn(true);
        $service = $this->createMock(FileService::class);
        $service->method('getFileContents')->willReturn('image bytes');
        $proof = (new ClientPresentationUnlockToken())->issue($presentation);
        $request = $this->request($presentation, $file, 'preview');

        $response = $this->handler($presentation, $file, $service, $access)
            ->handle($request->withQueryParams($request->getQueryParams() + ['u' => $proof]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('image bytes', (string) $response->getBody());
    }

    private function handler(
        ClientPresentationEntity $presentation,
        FileEntity $file,
        FileService $service,
        StoredFileAccessControl $access,
    ): ClientPresentationPublicAssetRequestHandler {
        $files = $this->createMock(FileRepositoryInterface::class);
        $files->method('ofId')->willReturn($file);

        return new ClientPresentationPublicAssetRequestHandler(
            $this->presentations($presentation),
            new ClientPresentationPublicAccess(),
            $files,
            $service,
            $this->cdn(),
            $access,
            new ClientPresentationUnlockToken(),
        );
    }

    private function presentations(ClientPresentationEntity $presentation): ClientPresentationRepositoryInterface
    {
        $presentations = $this->createMock(ClientPresentationRepositoryInterface::class);
        $presentations->method('ofPublicToken')->with($presentation->getPublicToken())->willReturn($presentation);

        return $presentations;
    }

    private function cdn(): CdnInterface
    {
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('getAdapterLookupKey')->willReturn('s3');

        return $cdn;
    }

    private function request(ClientPresentationEntity $presentation, FileEntity $file, string $kind): ServerRequest
    {
        $signature = (new ClientPresentationPublicAccess())
            ->signature($presentation, 'asset-block', $kind, (string) $file->getId());

        return (new ServerRequest())
            ->withAttribute('token', $presentation->getPublicToken())
            ->withAttribute('block_id', 'asset-block')
            ->withAttribute('kind', $kind)
            ->withQueryParams(['s' => $signature]);
    }

    /** A published presentation protected by the password "secret". */
    private function presentation(): ClientPresentationEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $presentation = new ClientPresentationEntity($workspace, $user, $folder, 'Client deck', [
            'blocks' => [[
                'id' => 'asset-block',
                'type' => 'avataworkAsset',
                'data' => [
                    'block_id' => 'asset-block',
                    'asset_id' => 'library:123',
                    'asset_type' => 'image',
                    'file_id' => (string) $this->file()->getId(),
                ],
            ]],
        ]);
        $presentation->setMetadata(['share' => ['password_hash' => password_hash('secret', PASSWORD_DEFAULT)]]);
        $presentation->publish();

        return $presentation;
    }

    private function file(): FileEntity
    {
        return $this->fileFixture ??= new FileEntity(
            new Storage('local'),
            new ObjectKey(self::KEY),
            new Url('https://app.example.test/uploads/' . self::KEY),
            new Size(11),
        );
    }
}
