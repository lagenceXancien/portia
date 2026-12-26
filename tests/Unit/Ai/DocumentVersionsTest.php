<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\DeleteLibraryItemCommandHandler;
use Ai\Application\Commands\DeleteLibraryItemCommand;
use Ai\Application\Services\EditorDocumentMergeService;
use Ai\Application\Services\EditorDocumentRevisionService;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\ValueObjects\{Content, Model, Title};
use Ai\Infrastructure\Repositories\DoctrineOrm\LibraryItemRepository;
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\{EntityManager, ORMSetup};
use Doctrine\ORM\Proxy\ProxyFactory;
use Doctrine\ORM\Tools\SchemaTool;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\{ObjectKey, Size, Storage, Url};
use File\Infrastructure\FileService;
use Laminas\Diactoros\{ServerRequest, Uri};
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Editor\{ListEditorRevisionsRequestHandler, ReadEditorRevisionRequestHandler};
use Presentation\RequestHandlers\Api\Editor\{RestoreEditorRevisionRequestHandler, UpdateEditorDocumentRequestHandler};
use Presentation\RequestHandlers\Api\Library\DownloadLibraryFileRequestHandler;
use Presentation\Resources\Api\DocumentResource;
use Presentation\Services\{EditorAssetAccess, PortiaApi};
use Presentation\Validation\{ValidationException, Validator};
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Somnambulist\Components\Validation\Factory;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName};
use Workspace\Domain\Entities\WorkspaceEntity;

/** The history of a document an Agent hands over: its versions are listed, read, restored and downloaded, files included. */
final class DocumentVersionsTest extends TestCase
{
    private EntityManager $em;
    private UserEntity $owner;
    /** @var array<string,string> what each stored file holds, by its key */
    private array $stored = [];
    /** @var FileService&\PHPUnit\Framework\MockObject\MockObject */
    private FileService $files;

    protected function setUp(): void
    {
        if (!Type::getTypeRegistry()->has('uuid_binary')) {
            Type::getTypeRegistry()->register('uuid_binary', new UuidBinaryType());
        }
        // The entities alone: read from the whole of src/, it loads thousands of files.
        $entities = glob(dirname(__DIR__, 3) . '/src/*/Domain/Entities', GLOB_ONLYDIR);
        $config = ORMSetup::createAttributeMetadataConfiguration(paths: $entities, isDevMode: true);
        $config->setAutoGenerateProxyClasses(ProxyFactory::AUTOGENERATE_EVAL);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $connection->getDatabasePlatform()->registerDoctrineTypeMapping('uuid_binary', 'binary');
        $this->em = new EntityManager($connection, $config);
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->owner = new UserEntity(new Email('owner@example.test'), new FirstName('Alice'), new LastName('Owner'));
        $this->em->persist($this->owner);
        $this->em->persist($this->owner->getCurrentWorkspace());
        $this->files = $this->createMock(FileService::class);
        $this->files->method('getFileStream')->willReturnCallback(function (FileEntity $file): mixed {
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $this->stored[$file->getObjectKey()->value]);
            rewind($stream);

            return $stream;
        });
        $this->files->method('getFileContents')->willReturnCallback(
            fn (FileEntity $file): string => $this->stored[$file->getObjectKey()->value],
        );
        $this->files->method('delete')->willReturnCallback(function (FileEntity $file): void {
            unset($this->stored[$file->getObjectKey()->value]);
        });
    }

    public function testTheVersionsOfATextAreListedReadRestoredAndDownloaded(): void
    {
        $document = $this->handedOver('lettre.md', ['Bonjour Paul', 'Bonjour Paul et Marc'], true);
        // Then the person corrects it.
        $document->setContent(new Content('Bonjour Pauline'));
        $document->setEditorValue(['blocks' => [['id' => 'b1', 'type' => 'paragraph', 'data' => ['text' => 'Bonjour Pauline']]]]);
        $this->recordAndForget($document, 'autosave');
        $document = $this->reload($document);
        // Before the Agent corrects it, the application keeps the document as it is: it has it already.
        $this->recordAndForget($document, 'agent');

        $listed = $this->answer(new ListEditorRevisionsRequestHandler($this->access(), $this->reads($document), $this->em), $document);
        self::assertSame(['autosave', 'agent', 'agent'], array_column($listed['data'], 'reason'), 'an Agent’s versions are listed too');
        self::assertSame(['added' => 0, 'removed' => 0, 'changed' => 1], $listed['data'][1]['changes']);

        // Two made in the same second keep their order: the first one comes before the second.
        $second = $listed['data'][1]['id'];
        $read = $this->answer(
            new ReadEditorRevisionRequestHandler($this->access(), $this->reads($document), $this->em, $this->assets()),
            $document,
            ['revisionId' => $second],
        );
        self::assertSame('Bonjour Paul et Marc', $read['value']['blocks'][0]['data']['text']);
        self::assertSame('Bonjour Paul', $read['previous']['value']['blocks'][0]['data']['text']);

        $this->restore($document, $second);
        $document = $this->reload($document);
        self::assertSame('Bonjour Paul et Marc', $document->getContent()->value);
        self::assertSame('Bonjour Paul et Marc', $document->getEditorValue()['blocks'][0]['data']['text'], 'never an empty page');
        self::assertNull($document->getSourceFile());

        // The document's own file says what the document says today; the first version stays as it was handed over.
        $document->setContent(new Content('Bonjour Pauline et Marc'));
        self::assertSame('Bonjour Pauline et Marc', $this->download($document, (string) $document->getAttachment()->getId()));
        $former = array_key_first($document->getFormerFiles());
        self::assertSame('Bonjour Paul', $this->download($document, $former));
    }

    public function testADocumentIsCorrectedByItsPassages(): void
    {
        $text = "# Mémo\n\nDeux jours.\n\nLa banque répond.";
        $document = $this->handedOver('memo.md', [$text], true);
        $document->setEditorValue(['blocks' => [
            ['id' => 'a', 'type' => 'header', 'data' => ['text' => 'Mémo', 'level' => 1]],
            ['id' => 'b', 'type' => 'paragraph', 'data' => ['text' => 'Deux jours.']],
            ['id' => 'c', 'type' => 'paragraph', 'data' => ['text' => 'La banque répond.']],
        ]]);
        $document = $this->reload($document);
        $corrects = fn (array $edits): array => $this->corrected($document, ['edits' => $edits]);

        // What it read a moment ago may have changed since: nothing is written.
        try {
            $corrects([['old_string' => 'Trois jours.', 'new_string' => 'Un jour.']]);
            self::fail('A passage that is not there is not replaced.');
        } catch (ValidationException $refused) {
            self::assertSame('edits', $refused->getParam());
        }

        $answer = $corrects([
            ['old_string' => 'Deux jours.', 'new_string' => 'Trois jours.'],
            ['old_string' => "\n\nLa banque répond.", 'new_string' => ''],
        ]);
        self::assertSame("# Mémo\n\nTrois jours.", $answer['content']);
        self::assertSame(
            [['a', 'Mémo'], ['b', 'Trois jours.']],
            array_map(
                static fn (array $block): array => [$block['id'], $block['data']['text']],
                $answer['editor']['value']['blocks'],
            ),
            'its page shows the correction, in the blocks it had',
        );
        self::assertSame(['b'], array_keys($answer['editor']['authors']));
        self::assertSame('agent', $answer['editor']['authors']['b']['kind']);
        $corrects([['old_string' => 'Trois', 'new_string' => 'Quatre']]);

        $listed = $this->answer(
            new ListEditorRevisionsRequestHandler($this->access(), $this->reads($document), $this->em),
            $document,
        );
        self::assertSame(['agent', 'agent', 'agent'], array_column($listed['data'], 'reason'), 'one version each time');
    }

    public function testTheVersionsOfAFileComeBackAndLeaveWithTheDocument(): void
    {
        $document = $this->handedOver('facture.docx', ['PK 100 000', 'PK 120 000'], false);
        $listed = $this->answer(new ListEditorRevisionsRequestHandler($this->access(), $this->reads($document), $this->em), $document);
        self::assertCount(2, $listed['data'], 'the text is the same, not the file');
        // Its page shows each version's file, and what that file says.
        self::assertStringEndsWith('/content', $listed['data'][1]['file']['url']);
        $first = $listed['data'][1]['file']['id'];
        self::assertSame(['text' => 'PK 100 000', 'more' => false], $this->words($document, $first));
        self::assertTrue((new DocumentResource($document))->jsonSerialize()['is_file']);

        $this->restore($document, $listed['data'][1]['id']);
        $document = $this->reload($document);
        self::assertSame('PK 100 000', $this->download($document, (string) $document->getAttachment()->getId()));
        self::assertNull($document->getEditorValue());
        [$former] = array_keys($document->getFormerFiles());
        self::assertSame('PK 120 000', $this->download($document, $former));

        $elsewhere = $this->handedOver('autre.docx', ['PK autre'], false);
        try {
            $this->download($elsewhere, $former);
            self::fail('A file is only read with its own document.');
        } catch (NotFoundException) {
        }
        try {
            $this->words($elsewhere, $former);
            self::fail('Nor are its words.');
        } catch (NotFoundException) {
        }

        (new DeleteLibraryItemCommandHandler(
            new LibraryItemRepository($this->em),
            $this->createMock(VectorStoreInterface::class),
            $this->files,
        ))->handle(new DeleteLibraryItemCommand($this->reload($document)));
        self::assertSame(['PK autre'], array_values($this->stored), 'nothing of the invoice is left on the storage');
    }

    // ---- Helpers ---------------------------------------------------------------------------------------------------

    /**
     * An Agent's deliverable, handed over then corrected, as MissionArtifacts keeps it.
     *
     * @param list<string> $versions
     */
    private function handedOver(string $name, array $versions, bool $text): DocumentEntity
    {
        $document = new DocumentEntity($this->owner->getCurrentWorkspace(), $this->owner, new Model('claude'), new Title($name));
        $document->addMeta('agent_mission_id', 'work');
        foreach ($versions as $index => $version) {
            $key = $index . '/' . $name;
            $this->stored[$key] = $version;
            $file = new FileEntity(new Storage('test'), new ObjectKey($key), new Url(), new Size(strlen($version)));
            $document->setContent(new Content($text ? $version : DocumentEntity::DELIVERABLE . $name));
            $document->attachFile($file);
            $this->em->persist($file);
            $this->em->persist($document);
            $this->recordAndForget($document, 'agent');
        }

        return $this->reload($document);
    }

    /**
     * As an Agent changes it, through Portia's own address.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private function corrected(DocumentEntity $document, array $body): array
    {
        $handler = new UpdateEditorDocumentRequestHandler(
            $this->access(),
            $this->reads($document),
            new Validator(new Factory()),
            $this->em,
            new EditorDocumentMergeService(),
            new EditorDocumentRevisionService($this->em),
        );
        $asked = $this->request($document, [])->getAttributes();
        $request = (new ServerRequest([PortiaApi::AGENT => 'work']))->withParsedBody((object) json_decode(json_encode($body)));
        foreach ($asked as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }

        return json_decode((string) $handler->handle($request)->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function recordAndForget(DocumentEntity $document, string $reason): void
    {
        (new EditorDocumentRevisionService($this->em))->record($document, $document->getUser(), $reason);
        $this->em->flush();
    }

    /** As the next request reads it. */
    private function reload(DocumentEntity $document): DocumentEntity
    {
        $id = $document->getId();
        $this->em->flush();
        $this->em->clear();
        $this->owner = $this->em->find(UserEntity::class, $this->owner->getId());

        return $this->em->find(DocumentEntity::class, $id);
    }

    private function restore(DocumentEntity $document, string $revision): void
    {
        $this->answer(new RestoreEditorRevisionRequestHandler(
            $this->access(),
            $this->reads($document),
            $this->em,
            new EditorDocumentRevisionService($this->em),
            assets: $this->assets(),
        ), $document, ['revisionId' => $revision]);
    }

    private function download(DocumentEntity $document, string $file): string
    {
        $handler = new DownloadLibraryFileRequestHandler($this->reads($document), $this->access(), $this->files, $this->assets());
        $response = $handler->handle($this->request($document, ['type' => 'documents', 'fileId' => $file]));

        return (string) $response->getBody();
    }

    /** @return array{text:string,more:bool} */
    private function words(DocumentEntity $document, string $file): array
    {
        $readers = $this->createStub(ContainerInterface::class);
        $readers->method('get')->willReturnCallback(static fn (string $reader): object => new $reader());
        $fetcher = (new \ReflectionClass(PublicHttpFetcher::class))->newInstanceWithoutConstructor();
        $handler = new DownloadLibraryFileRequestHandler(
            $this->reads($document),
            $this->access(),
            $this->files,
            $this->assets(),
            new DocumentReader($fetcher, $readers),
        );
        $request = $this->request($document, ['fileId' => $file])
            ->withUri(new Uri('https://portia.test/api/library/documents/id/files/id/text'));

        return json_decode((string) $handler->handle($request)->getBody(), true)['data'];
    }

    private function access(): LibraryItemAccessControl
    {
        return new LibraryItemAccessControl($this->createStub(Dispatcher::class));
    }

    private function assets(): EditorAssetAccess
    {
        return (new \ReflectionClass(EditorAssetAccess::class))->newInstanceWithoutConstructor();
    }

    private function reads(DocumentEntity $document): Dispatcher
    {
        $dispatcher = $this->createStub(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn($document);

        return $dispatcher;
    }

    /** @param array<string,string> $more */
    private function request(DocumentEntity $document, array $more): ServerRequest
    {
        $request = (new ServerRequest())
            ->withAttribute('id', (string) $document->getId())
            ->withAttribute('itemId', (string) $document->getId())
            ->withAttribute(UserEntity::class, $document->getUser())
            ->withAttribute(WorkspaceEntity::class, $document->getWorkspace());
        foreach ($more as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }

        return $request;
    }

    /**
     * @param array<string,string> $more
     * @return array<string,mixed>
     */
    private function answer(RequestHandlerInterface $handler, DocumentEntity $document, array $more = []): array
    {
        /** @var ResponseInterface $response */
        $response = $handler->handle($this->request($document, $more));

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
