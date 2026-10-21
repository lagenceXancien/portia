<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use Ai\Domain\ValueObjects\ExternalId;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use Import\Domain\Entities\ImportJobEntity;
use Import\Domain\ValueObjects\ImportJobStatus;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptExportArchive;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptExportFiles;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptExportReader;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptImportPackager;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptImportPlanner;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Presentation\Commands\ImportConversationsCommand;
use Shared\Infrastructure\FileSystem\PrivateStorage;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryImportJobRepository;
use Tests\Support\InMemoryLibraryItemRepository;
use Tests\Support\TemporaryDirectory;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use ZipArchive;

/**
 * Import des conversations ChatGPT : la commande liste sans rien écrire,
 * puis met en file un travail d'import avec l'archive des conversations
 * nouvelles ; relancée sur le même dossier, elle n'a plus rien à importer.
 */
final class ImportConversationsCommandTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../Fixtures/import/chatgpt';

    private const OWNER = 'preset-tests@example.test';

    private string $root = '';

    private PrivateStorage $storage;

    private InMemoryLibraryItemRepository $library;

    /** @var list<ImportJobEntity> */
    private array $jobs = [];

    /** @var list<object> */
    private array $persisted = [];

    private UserEntity $user;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/avatawork-chatgpt-command-' . bin2hex(random_bytes(5));
        mkdir($this->root, 0700, true);
        $this->storage = new PrivateStorage(new LocalFilesystemAdapter($this->root));
        $this->library = new InMemoryLibraryItemRepository();
        [$this->user] = Fixtures::userAndWorkspace();
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->root);
    }

    public function testSansApplyLaCommandeListeEtNEcritRien(): void
    {
        $tester = $this->runCommand(['path' => self::FIXTURES, '--user' => 'preset-tests@example.test']);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $display = $tester->getDisplay();
        self::assertStringContainsString('Plan marketing Exemple', $display);
        self::assertStringContainsString("Atelier d'idées", $display);
        self::assertStringContainsString('ChatGPT-Export-report.json): not a ChatGPT conversation export', $display);
        self::assertStringContainsString('3 file(s): 2 to import, 0 already imported, 1 invalid.', $display);
        self::assertStringContainsString('Dry run: nothing was written.', $display);
        self::assertSame([], $this->jobs);
        self::assertSame([], $this->storage->listContents('/', true)->toArray());
    }

    public function testAvecApplyUnTravailDImportEstMisEnFileAvecLArchive(): void
    {
        $tester = $this->runCommand(['path' => self::FIXTURES, '--user' => self::OWNER, '--apply' => true]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('with 2 conversation(s) for preset-tests@example.test', $tester->getDisplay());
        self::assertCount(1, $this->jobs);
        $job = $this->jobs[0];
        self::assertSame(ImportJobStatus::PENDING, $job->getStatus());
        self::assertSame('chatgpt', $job->getSource()->value);
        self::assertSame(2, $job->getTotalCount());
        self::assertSame($this->user, $job->getUser());
        self::assertContains($job->getFile(), $this->persisted, 'the archive file entity is persisted with the job');

        $key = $job->getFile()->getObjectKey()->value;
        self::assertStringStartsWith('imports/chatgpt/', $key);
        self::assertTrue($this->storage->fileExists($key));
        $archivePath = $this->root . '/archive-copy.zip';
        file_put_contents($archivePath, $this->storage->read($key));
        $archive = new ZipArchive();
        self::assertTrue($archive->open($archivePath));
        $entries = [];
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $entries[] = (string) $archive->getNameIndex($index);
        }
        sort($entries);
        self::assertSame([
            '0001-atelier-idees/Atelier-idees.json',
            '0002-plan-marketing/Plan-marketing.json',
            '0002-plan-marketing/assets/logo-file-abc.png',
            '0002-plan-marketing/assets/utm_source=chatgpt&id=7.png',
        ], $entries, 'the conversations and the images present in the export, nothing else');
        $archive->close();
    }

    public function testUneConversationDejaDansLEspaceNEstPasReimportee(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $existing = Fixtures::conversation($this->user->getCurrentWorkspace() ?? $workspace, $this->user);
        $existing->setExternalId(new ExternalId('chatgpt:0a1b2c3d-1111-4222-8333-444455556666'));
        $this->library->add($existing);

        $tester = $this->runCommand(['path' => self::FIXTURES, '--user' => self::OWNER, '--apply' => true]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString(
            '3 file(s): 1 to import, 1 already imported, 1 invalid.',
            $tester->getDisplay(),
        );
        self::assertCount(1, $this->jobs);
        self::assertSame(1, $this->jobs[0]->getTotalCount());
    }

    public function testUnCompteInconnuOuUnCheminVideArretentLaCommande(): void
    {
        $unknown = $this->runCommand(['path' => self::FIXTURES, '--user' => 'nobody@example.test']);
        self::assertSame(1, $unknown->getStatusCode());
        self::assertSame([], $this->jobs);

        $empty = $this->runCommand(['path' => $this->root, '--user' => 'preset-tests@example.test', '--apply' => true]);
        self::assertSame(1, $empty->getStatusCode());
        self::assertStringContainsString('No conversation file found', $empty->getDisplay());
        self::assertSame([], $this->jobs);
    }

    /** @param array<string, mixed> $input */
    private function runCommand(array $input): CommandTester
    {
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofEmail')->willReturnCallback(function (Email $email): UserEntity {
            if ($email->value !== 'preset-tests@example.test') {
                throw new UserNotFoundException($email);
            }

            return $this->user;
        });
        $entities = $this->createMock(EntityManagerInterface::class);
        $entities->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });
        $reader = new ChatGptExportReader();
        $remover = new SafeFileRemover(temporaryDir: $this->root . '/work');
        $command = new ImportConversationsCommand(
            $users,
            new ChatGptImportPlanner($reader, new ChatGptExportFiles($reader, $remover), $this->library),
            new ChatGptImportPackager(
                new ChatGptExportArchive($this->storage, $remover),
                new InMemoryImportJobRepository($this->jobs),
                $entities,
            ),
        );
        $tester = new CommandTester($command);
        $tester->execute($input);

        return $tester;
    }
}
