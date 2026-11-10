<?php

declare(strict_types=1);

namespace Tests\Integration\S3;

use File\Infrastructure\ObjectStorageMigrationService;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\FileSystem\ObjectStorage\FileCopier;
use Shared\Infrastructure\FileSystem\ObjectStorage\MigrationJournal;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\ObjectStorage\S3ClientFactory;
use Shared\Infrastructure\FileSystem\ObjectStorage\S3StorageFactory;
use Shared\Infrastructure\FileSystem\PrivateEmbeddingStorageInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;

/**
 * US-074 / US-075: existing files move from the local disk to the object
 * storage without loss, the operation can be replayed, and it can be undone.
 */
final class StorageMigrationTest extends ObjectStorageTestCase
{
    private const URL = 'https://app.example.test/uploads/';

    /** A one pixel PNG image. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGA'
        . 'hKmMIQAAAABJRU5ErkJggg==';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/storage-migration-' . bin2hex(random_bytes(6));
        foreach (['uploads', 'private/uploads', 'private/embeddings', 'log'] as $directory) {
            mkdir($this->root . '/' . $directory . '/' . $this->prefix, 0700, true);
        }
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);

        parent::tearDown();
    }

    public function testSimulationWritesNothing(): void
    {
        $key = $this->localUpload('photo.png', 'contenu');
        $this->fileRecord($key);

        $journal = $this->migrate(['execute' => false]);

        self::assertSame([FileCopier::PLANNED => 1], $journal->counts());
        self::assertFalse($this->cdn()->fileExists($key));
        self::assertSame('local', $this->storageOf($key));
    }

    public function testFileIsCopiedProvenAndItsRecordFollows(): void
    {
        // A real image: its type is recognised from its content everywhere.
        $contents = (string) base64_decode(self::PNG, true);
        $key = $this->localUpload('image.png', $contents);
        $this->fileRecord($key);

        $journal = $this->migrate();

        self::assertSame([FileCopier::COPIED => 1], $journal->counts());
        self::assertSame($contents, $this->cdn()->read($key));
        self::assertSame('s3', $this->storageOf($key));
        self::assertSame(self::URL . $key, $this->urlOf($key), 'the URL of the file does not change');
        self::assertFileExists($this->root . '/uploads/' . $key, 'the source is kept');

        $line = $this->journalLines($journal)[0];
        self::assertSame(hash('sha256', $contents), $line['sha256']);
        self::assertSame(strlen($contents), $line['size']);
        self::assertSame(1, $line['records']);
        self::assertFalse($line['source_deleted']);
        self::assertSame('image/png', $line['mime_type']);
    }

    public function testLargeBinaryFileKeepsItsContent(): void
    {
        // Fixed content: the same bytes on every run and on every machine.
        $contents = str_repeat(hash('sha256', 'avatawork-storage-migration', true), 10_000);
        $key = $this->localUpload('archive.bin', $contents);

        $journal = $this->migrate();

        $line = $this->journalLines($journal)[0];
        self::assertSame(FileCopier::COPIED, $line['status']);
        self::assertSame(320_000, $line['size']);
        self::assertSame(hash('sha256', $contents), $line['sha256']);
        self::assertSame(hash('sha256', $contents), hash('sha256', $this->cdn()->read($key)));
    }

    public function testMigrationCanBeReplayed(): void
    {
        $key = $this->localUpload('photo.png', 'contenu');
        $this->fileRecord($key);

        $this->migrate();
        $second = $this->migrate();

        self::assertSame([FileCopier::VERIFIED => 1], $second->counts());
        self::assertSame('contenu', $this->cdn()->read($key));
        self::assertSame('s3', $this->storageOf($key));
    }

    public function testInterruptedMigrationResumes(): void
    {
        $first = $this->localUpload('a.png', 'A');
        $second = $this->localUpload('b.png', 'B');
        $third = $this->localUpload('c.png', 'C');

        $partial = $this->migrate(['limit' => 2]);
        self::assertSame(2, $partial->count(FileCopier::COPIED));
        self::assertFalse($this->cdn()->fileExists($third));

        $resumed = $this->migrate();

        self::assertSame([FileCopier::COPIED => 1, FileCopier::VERIFIED => 2], $resumed->counts());
        self::assertSame(['A', 'B', 'C'], array_map($this->cdn()->read(...), [$first, $second, $third]));
    }

    public function testSourceIsDeletedOnlyOnRequestAndOnceProven(): void
    {
        $key = $this->localUpload('photo.png', 'contenu');

        $this->migrate();
        self::assertFileExists($this->root . '/uploads/' . $key);

        $journal = $this->migrate(['delete_source' => true]);

        self::assertSame([FileCopier::VERIFIED => 1], $journal->counts());
        self::assertTrue($this->journalLines($journal)[0]['source_deleted']);
        self::assertFileDoesNotExist($this->root . '/uploads/' . $key);
        self::assertSame('contenu', $this->cdn()->read($key));
    }

    public function testDifferentFileInTheTargetIsNeverOverwritten(): void
    {
        $key = $this->localUpload('photo.png', 'version locale');
        $this->fileRecord($key);
        $this->cdn()->write($key, 'autre version');
        $this->forget($key);

        $journal = $this->migrate(['delete_source' => true]);

        self::assertSame([FileCopier::CONFLICT => 1], $journal->counts());
        self::assertSame('autre version', $this->cdn()->read($key));
        self::assertFileExists($this->root . '/uploads/' . $key);
        self::assertSame('local', $this->storageOf($key));
    }

    public function testFilesOfTheWebServerAreNotUserFiles(): void
    {
        file_put_contents($this->root . '/uploads/.htaccess', 'Options -Indexes');
        file_put_contents($this->root . '/uploads/' . $this->prefix . '/.gitkeep', '');
        $key = $this->localUpload('photo.png', 'contenu');

        $journal = $this->migrate();

        self::assertSame([FileCopier::COPIED => 1], $journal->counts());
        self::assertSame($key, $this->journalLines($journal)[0]['path']);
        self::assertFalse($this->cdn()->fileExists('.htaccess'));
    }

    public function testPrivateAreasAreMigratedToo(): void
    {
        $name = $this->prefix . '/source.json';
        file_put_contents($this->root . '/private/uploads/' . $name, '{"private":true}');
        file_put_contents($this->root . '/private/embeddings/' . $name, '{"embedding":[1]}');
        $uploads = $this->service(PrivateStorageInterface::class);
        $embeddings = $this->service(PrivateEmbeddingStorageInterface::class);

        try {
            $journal = $this->migrate([], ['private-uploads', 'private-embeddings']);

            self::assertSame([FileCopier::COPIED => 2], $journal->counts());
            self::assertSame('{"private":true}', $uploads->read($name));
            self::assertSame('{"embedding":[1]}', $embeddings->read($name));
        } finally {
            $uploads->delete($name);
            $embeddings->delete($name);
        }
    }

    public function testMigrationCanBeUndone(): void
    {
        $key = $this->localUpload('photo.png', 'contenu');
        $this->fileRecord($key);
        $this->migrate(['delete_source' => true]);
        self::assertFileDoesNotExist($this->root . '/uploads/' . $key);

        $journal = $this->migrate(['direction' => ObjectStorageMigrationService::TO_LOCAL_DISK]);

        self::assertSame(1, $journal->count(FileCopier::COPIED));
        self::assertSame('contenu', file_get_contents($this->root . '/uploads/' . $key));
        self::assertSame('local', $this->storageOf($key));
        self::assertTrue($this->cdn()->fileExists($key), 'the object is kept until it is deleted on request');
    }

    public function testRecordWithoutFileIsReported(): void
    {
        $this->fileRecord($this->prefix . '/perdu.png');
        $key = $this->localUpload('photo.png', 'contenu');
        $this->fileRecord($key);
        $this->migrate();

        $unresolved = $this->migration()->unresolved(
            ObjectStorageMigrationService::TO_OBJECT_STORAGE,
            $this->connection(),
        );

        self::assertSame([$this->prefix . '/perdu.png'], $unresolved);
    }

    public function testJournalHoldsNoFileContent(): void
    {
        $this->localUpload('secret.txt', 'contenu-confidentiel-du-fichier');

        $journal = $this->migrate();

        $raw = (string) file_get_contents($journal->path());
        self::assertStringNotContainsString('contenu-confidentiel-du-fichier', $raw);
        self::assertStringContainsString('"sha256":"' . hash('sha256', 'contenu-confidentiel-du-fichier'), $raw);
        self::assertSame(0600, fileperms($journal->path()) & 0777);
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $areas
     */
    private function migrate(array $options = [], array $areas = ['uploads']): MigrationJournal
    {
        $journal = new MigrationJournal($this->root . '/log/journal-' . bin2hex(random_bytes(4)) . '.jsonl');
        $options += [
            'direction' => ObjectStorageMigrationService::TO_OBJECT_STORAGE,
            'execute' => true,
            'delete_source' => false,
            'limit' => 0,
        ];

        foreach ($areas as $area) {
            $this->migration()->migrate($area, $options, $this->connection(), $journal);
        }

        return $journal;
    }

    private function migration(): ObjectStorageMigrationService
    {
        return new ObjectStorageMigrationService(
            $this->service(ObjectStorageConfiguration::class),
            new S3StorageFactory(new S3ClientFactory()),
            new FileCopier(),
            [
                'uploads' => $this->root . '/uploads',
                'private_uploads' => $this->root . '/private/uploads',
                'private_embeddings' => $this->root . '/private/embeddings',
            ],
        );
    }

    private function localUpload(string $name, string $contents): string
    {
        $key = $this->prefix . '/' . $name;
        file_put_contents($this->root . '/uploads/' . $key, $contents);
        $this->forget($key);

        return $key;
    }

    private function fileRecord(string $key): void
    {
        $this->connection()->insert('file', [
            'id' => Uuid::uuid4()->getBytes(),
            'created_at' => '2026-09-01 10:00:00',
            'storage' => 'local',
            'object_key' => $key,
            'url' => self::URL . $key,
            'size' => 7,
            'discr' => 'file',
        ]);
    }

    private function storageOf(string $key): string
    {
        return (string) $this->connection()->fetchOne('SELECT storage FROM file WHERE object_key = ?', [$key]);
    }

    private function urlOf(string $key): string
    {
        return (string) $this->connection()->fetchOne('SELECT url FROM file WHERE object_key = ?', [$key]);
    }

    /** @return list<array<string, mixed>> */
    private function journalLines(MigrationJournal $journal): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($journal->path())));

        return array_values(array_map(
            static fn (string $line): array => json_decode($line, true, 8, JSON_THROW_ON_ERROR),
            $lines,
        ));
    }

    private function removeDirectory(string $directory): void
    {
        foreach (glob($directory . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $entry) {
            is_dir($entry) ? $this->removeDirectory($entry) : unlink($entry);
        }

        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
}
