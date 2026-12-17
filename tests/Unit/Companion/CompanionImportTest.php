<?php

declare(strict_types=1);

namespace Tests\Unit\Companion;

use Companion\Infrastructure\CompanionStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Router\Dispatcher as Router;
use Easy\Router\Mapper\AttributeMapper;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\RequestHandlers\Api\Companion\CompanionImportRequestHandler;
use Presentation\RequestHandlers\Api\Companion\CompanionProjectFoldersRequestHandler;
use Presentation\RequestHandlers\Api\Editor\CreateEditorDocumentRequestHandler;
use Presentation\RequestHandlers\Api\Library\CreateImageRequestHandler;
use Presentation\Response\JsonResponse;
use Presentation\Security\AuthenticationContext;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use ReflectionClass;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Somnambulist\Components\Validation\MimeTypeGuesser;
use Tests\Support\CompanionDatabase;
use Tests\Support\FakePresence;
use Tests\Support\RecordingSignal;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Status;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Application\Commands\ReadWorkspaceCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * PR 3: « Importer » on a file of a computer folder filed in a project. The page asks the computer for it, the
 * computer sends it once to its own route, and it is filed as the person who clicked, the way a dropped file is.
 */
final class CompanionImportTest extends TestCase
{
    use CompanionDatabase;

    private const IMPORT = ['target' => 'document', 'max_bytes' => 1000];

    private Connection $db;
    private CompanionStore $store;
    private RecordingSignal $signal;
    private UserEntity $yves;
    private WorkspaceEntity $workspace;
    private string $token;
    private array $device;
    private string $project;
    private string $local;

    /** @var list<ServerRequestInterface> what reached the handlers that file a document or an image */
    private array $filed = [];
    /** @var list<mixed> PHP's own upload, as the library's checks read it while the file is filed */
    private array $uploads = [];
    private ResponseInterface $answer;
    /** The workspace Portia reads for the person who clicked. */
    private ?WorkspaceEntity $readWorkspace = null;
    /** PHP's own upload once the import is over. */
    private mixed $sentUpload = null;
    /** An import given up by Portia while its file is being filed. */
    private ?string $expireWhileFiling = null;

    protected function setUp(): void
    {
        $this->db = $this->companionDatabase();
        $this->signal = new RecordingSignal();
        $this->store = new CompanionStore($this->db, $this->signal, new FakePresence(), new NullLogger());
        $this->yves = new UserEntity(new Email('yves@example.test'), new FirstName('Yves'), new LastName('Sieni'));
        $this->insertPerson($this->db, $this->yves);
        $this->workspace = new WorkspaceEntity($this->yves, new Name('Agence'));

        [$this->token, $this->device] = $this->linkComputer($this->yves);
        $this->store->hello($this->device, 'PC', '0.7.0', [['path' => 'C:\\Devis', 'label' => 'Devis']]);
        $this->project = Uuid::uuid4()->toString();
        $this->db->insert('work_folder', ['id' => Uuid::fromString($this->project)->getBytes(), 'name' => 'Clients'], ['id' => ParameterType::BINARY]);
        $this->local = $this->store->fileInProject($this->yves, $this->project, Uuid::fromBytes($this->device['id'])->toString(), 'C:\\Devis')['folder']['id'];
        $this->answer = new JsonResponse(['id' => 'doc-1', 'title' => 'Devis'], \Easy\Http\Message\StatusCode::CREATED);
    }

    public function testAFileOfTheFolderFiledInTheProjectIsAskedOfItsComputer(): void
    {
        $asked = $this->store->requestImport($this->workspace, $this->yves, $this->project, $this->local, 'C:\\Devis\\2026\\Devis Martin.pdf', self::IMPORT);

        $this->assertIsArray($asked);
        $row = $this->db->fetchAssociative('SELECT kind, status, device_id, params FROM companion_action');
        $this->assertSame(['import_file', 'pending'], [$row['kind'], $row['status']]);
        $this->assertSame($this->device['id'], $row['device_id']);
        $this->assertSame([
            'path' => 'C:\\Devis\\2026\\Devis Martin.pdf',
            'name' => 'Devis Martin.pdf',
            'work_folder_id' => $this->project,
            'target' => 'document',
            'max_bytes' => 1000,
        ], json_decode($row['params'], true));
    }

    public function testNothingOutsideTheFiledFolderCanBeAsked(): void
    {
        foreach (['C:\\Autre\\a.pdf', 'C:\\Devis2\\a.pdf', 'C:\\Devis\\..\\Secret\\a.pdf', 'C:\\Devis\\.\\a.pdf', 'C:\\Devis', 'C:\\Devis\\', ''] as $path) {
            $this->assertSame('outside', $this->store->requestImport($this->workspace, $this->yves, $this->project, $this->local, $path, self::IMPORT), $path);
        }
        $this->assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM companion_action'));
    }

    public function testAFolderFiledOnSomeoneElsesComputerAsksNothing(): void
    {
        $lea = new UserEntity(new Email('lea@example.test'), new FirstName('Léa'), new LastName('Roux'));
        $this->insertPerson($this->db, $lea);
        [, $theirs] = $this->linkComputer($lea);
        $this->store->hello($theirs, 'PC-LEA', '0.7.0', [['path' => 'C:\\Devis', 'label' => 'Devis']]);
        $row = Uuid::uuid4();
        $this->db->insert('companion_project_folder', [
            'id' => $row->getBytes(),
            'work_folder_id' => Uuid::fromString($this->project)->getBytes(),
            'device_id' => $theirs['id'],
            'user_id' => $this->yves->getId()->getValue()->getBytes(),
            'path' => 'C:\\Devis',
            'label' => 'Devis',
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ], ['id' => ParameterType::BINARY, 'work_folder_id' => ParameterType::BINARY, 'device_id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY]);

        $this->assertSame('not_found', $this->store->requestImport($this->workspace, $this->yves, $this->project, $row->toString(), 'C:\\Devis\\a.pdf', self::IMPORT));
    }

    public function testAFolderNoLongerAuthorizedOnTheComputerIsRefusedHere(): void
    {
        $this->store->hello($this->device, 'PC', '0.7.0', [['path' => 'C:\\Autre', 'label' => 'Autre']]);

        $this->assertSame('outside', $this->store->requestImport($this->workspace, $this->yves, $this->project, $this->local, 'C:\\Devis\\a.pdf', self::IMPORT));
    }

    public function testOnlyItsOwnerCanAskThroughAFiledFolderAndOnlyInItsProject(): void
    {
        $lea = new UserEntity(new Email('lea@example.test'), new FirstName('Léa'), new LastName('Roux'));
        $this->insertPerson($this->db, $lea);
        $elsewhere = Uuid::uuid4()->toString();

        $this->assertSame('not_found', $this->store->requestImport($this->workspace, $lea, $this->project, $this->local, 'C:\\Devis\\a.pdf', self::IMPORT));
        $this->assertSame('not_found', $this->store->requestImport($this->workspace, $this->yves, $elsewhere, $this->local, 'C:\\Devis\\a.pdf', self::IMPORT));
        $this->assertSame('not_found', $this->store->requestImport($this->workspace, $this->yves, $this->project, 'nope', 'C:\\Devis\\a.pdf', self::IMPORT));
        $this->assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM companion_action'));
    }

    public function testTheFileIsTakenOnceByItsComputerOnceItTookTheAction(): void
    {
        $id = $this->askAndClaim('C:\\Devis\\a.pdf', claim: false);
        $this->assertSame('not_waiting', $this->store->takeImport($this->device, $id, 'a.pdf'), 'not taken by the computer yet');
        $this->store->claimNext($this->device);

        [, $other] = $this->linkComputer($this->yves);
        $this->assertSame('not_found', $this->store->takeImport($other, $id, 'a.pdf'), 'another computer');
        $this->assertSame('wrong_name', $this->store->takeImport($this->device, $id, 'b.pdf'));
        $this->assertIsArray($this->store->takeImport($this->device, $id, 'A.PDF'), 'Windows names: case does not count');
        $this->assertSame('not_waiting', $this->store->takeImport($this->device, $id, 'a.pdf'), 'sent already');

        $write = $this->store->enqueue($this->device, $this->workspace, $this->yves, 'Chat', 'write_file', ['path' => 'C:\\Devis\\a.pdf']);
        $this->assertSame('not_found', $this->store->takeImport($this->device, $write, 'a.pdf'), 'not an import');
    }

    public function testADocumentSentByTheComputerBecomesAPageOfTheProjectAsThePersonWhoClicked(): void
    {
        $id = $this->askAndClaim('C:\\Devis\\Devis Martin.pdf');

        $response = $this->send($id, 'Devis Martin.pdf', 'contenu');

        $this->assertSame(201, $response->getStatusCode());
        $this->assertCount(1, $this->filed);
        $request = $this->filed[0];
        $this->assertSame($this->yves, $request->getAttribute(UserEntity::class));
        $this->assertSame($this->workspace, $request->getAttribute(WorkspaceEntity::class));
        $this->assertSame(['title' => 'Devis Martin', 'work_folder_id' => $this->project], $request->getParsedBody());
        $this->assertSame('contenu', (string) $request->getUploadedFiles()['file']->getStream());
        $this->assertSame(['status' => 'done', 'output' => ['target' => 'document', 'id' => 'doc-1', 'name' => 'Devis Martin.pdf'], 'error' => null], $this->outcome($id));

        $again = $this->send($id, 'Devis Martin.pdf', 'contenu');
        $this->assertSame(409, $again->getStatusCode());
        $this->assertCount(1, $this->filed, 'one file per import');
    }

    public function testAnImageGoesToTheProjectsLibrary(): void
    {
        $id = $this->askAndClaim('C:\\Devis\\logo.png', ['target' => 'images', 'max_bytes' => 1000]);

        $this->assertSame(201, $this->send($id, 'logo.png', 'png')->getStatusCode());
        $this->assertSame('images', $this->filed[0]->getAttribute('type'));
        $this->assertSame('image/png', $this->filed[0]->getUploadedFiles()['file']->getClientMediaType(), 'said by Portia, not by the computer');
        $this->assertSame(['work_folder_id' => $this->project], $this->filed[0]->getParsedBody());
    }

    /**
     * The library's checks read PHP's own upload, where the computer named no type: a PNG was refused (16/12). Each
     * image and video a project takes passes the `mimes` rule of its library route, and the upload is left as sent.
     */
    public function testTheLibrarysChecksReadTheTypePortiaSays(): void
    {
        $rules = ['images' => CreateImageRequestHandler::IMAGE_RULE_TYPES, 'videos' => CreateImageRequestHandler::VIDEO_RULE_TYPES];
        $media = ['images' => CompanionImportRequestHandler::IMAGES, 'videos' => CompanionImportRequestHandler::VIDEOS];
        $guesser = new MimeTypeGuesser();
        foreach ($media as $target => $extensions) {
            foreach ($extensions as $extension) {
                $this->uploads = [];
                $id = $this->askAndClaim("C:\Devis\a.{$extension}", ['target' => $target, 'max_bytes' => 1000]);

                $this->assertSame(201, $this->send($id, "a.{$extension}", 'x')->getStatusCode(), $extension);
                $upload = $this->uploads[0];
                $this->assertSame("a.{$extension}", $upload['name']);
                $this->assertContains($guesser->getExtension($upload['type']), $rules[$target], "a .{$extension} passes its library's check");
                $this->assertSame('/tmp/phpUpload', $upload['tmp_name'], 'the file itself is the one sent');
                $this->assertSame('application/octet-stream', $this->sentUpload['type'], 'left as sent once filed');
            }
        }
    }

    public function testAFileOverItsCapIsRefusedAndNothingIsFiled(): void
    {
        $id = $this->askAndClaim('C:\\Devis\\a.pdf', ['target' => 'document', 'max_bytes' => 5]);

        $response = $this->send($id, 'a.pdf', 'six b.');

        $this->assertSame(413, $response->getStatusCode());
        $this->assertSame([], $this->filed);
        $this->assertSame('failed', $this->outcome($id)['status']);
    }

    public function testWhatTheProjectRefusesEndsTheImportWithItsReason(): void
    {
        $id = $this->askAndClaim('C:\\Devis\\a.pdf');
        $this->answer = new JsonResponse(['message' => 'Interdit.'], \Easy\Http\Message\StatusCode::FORBIDDEN);

        $response = $this->send($id, 'a.pdf', 'x');

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(['status' => 'failed', 'output' => null, 'error' => 'Interdit.'], $this->outcome($id));
    }

    public function testWhoLeftTheWorkspaceSinceTheClickImportsNothing(): void
    {
        $id = $this->askAndClaim('C:\\Devis\\a.pdf');
        $lea = new UserEntity(new Email('lea@example.test'), new FirstName('Léa'), new LastName('Roux'));
        $this->readWorkspace = new WorkspaceEntity($lea, new Name('Autre agence'));

        $this->assertSame(403, $this->send($id, 'a.pdf', 'x')->getStatusCode());
        $this->assertSame([], $this->filed);
        $this->assertSame('failed', $this->outcome($id)['status']);
    }

    public function testAFileOfExactlyItsCapIsTakenAndOneByteMoreIsNot(): void
    {
        $id = $this->askAndClaim('C:\\Devis\\a.pdf', ['target' => 'document', 'max_bytes' => 5]);
        $this->assertSame(201, $this->send($id, 'a.pdf', 'cinq.')->getStatusCode());

        $over = $this->askAndClaim('C:\\Devis\\b.pdf', ['target' => 'document', 'max_bytes' => 5]);
        $this->assertSame(413, $this->send($over, 'b.pdf', 'six b.')->getStatusCode());
    }

    public function testAnImportWithoutACapTakesNothing(): void
    {
        $id = $this->store->enqueue($this->device, $this->workspace, $this->yves, 'Portia', 'import_file', [
            'path' => 'C:\\Devis\\a.pdf', 'name' => 'a.pdf', 'work_folder_id' => $this->project, 'target' => 'document',
        ]);
        $this->store->claimNext($this->device);

        $this->assertSame(413, $this->send($id, 'a.pdf', 'x')->getStatusCode());
        $this->assertSame([], $this->filed);
    }

    public function testWhoWasSuspendedSinceTheClickImportsNothing(): void
    {
        $id = $this->askAndClaim('C:\\Devis\\a.pdf');
        $this->yves->setStatus(Status::INACTIVE);

        $this->assertSame(403, $this->send($id, 'a.pdf', 'x')->getStatusCode());
        $this->assertSame([], $this->filed);
        $this->assertSame('failed', $this->outcome($id)['status']);
    }

    public function testAnotherFileOrNoTokenIsRefused(): void
    {
        $id = $this->askAndClaim('C:\\Devis\\a.pdf');

        $this->assertSame(401, $this->send($id, 'a.pdf', 'x', 'pc_' . str_repeat('0', 64))->getStatusCode());
        $this->assertSame('claimed', $this->outcome($id)['status'], 'a stranger ends nothing');
        $this->assertSame(422, $this->send($id, 'b.pdf', 'x')->getStatusCode());
        $this->assertSame([], $this->filed);
    }

    /** An import's file may be on its way before Portia sees it: a cut-off pass leaves it, only the 7 minutes end it. */
    public function testAnImportIsNotCutOffWhileItsComputerSeemsAway(): void
    {
        $sending = $this->askAndClaim('C:\\Devis\\a.pdf');
        $waiting = $this->store->enqueue($this->device, $this->workspace, $this->yves, 'Chat', 'list_folder', ['path' => 'C:\\Devis']);
        $this->store->claimNext($this->device);
        $this->db->executeStatement('UPDATE companion_action SET claimed_at = ?', [(new \DateTimeImmutable('-3 minutes'))->format('Y-m-d H:i:s')]);
        $this->db->executeStatement('UPDATE companion_device SET last_seen_at = ?', [(new \DateTimeImmutable('-3 minutes'))->format('Y-m-d H:i:s')]);

        $this->assertSame(1, $this->store->expireStale());
        $this->assertSame('claimed', $this->store->outcome($sending)['status']);
        $this->assertSame('expired', $this->store->outcome($waiting)['status'], 'another action is cut as before');
    }

    public function testAFileFiledAfterItsImportWasGivenUpIsSaid(): void
    {
        $id = $this->askAndClaim('C:\\Devis\\a.pdf');
        $this->answer = new JsonResponse(['id' => 'doc-1'], \Easy\Http\Message\StatusCode::CREATED);
        $this->expireWhileFiling = $id;

        $this->assertSame(409, $this->send($id, 'a.pdf', 'x')->getStatusCode());
        $this->assertSame('expired', $this->outcome($id)['status']);
    }

    public function testNoFileAtAllSaysTheServerMayNotTakeItsSize(): void
    {
        $id = $this->askAndClaim('C:\\Devis\\a.pdf');

        $this->assertSame(413, $this->send($id, null, '')->getStatusCode());
        $this->assertSame('failed', $this->outcome($id)['status']);
    }

    /** The page follows its import on the event server: it is rung when the import ends, however it ends. */
    public function testThePageIsRungWhenItsImportEnds(): void
    {
        $person = 'user:' . $this->yves->getId()->getValue()->toString();
        $rings = fn (): array => array_values(array_filter($this->signal->calls, fn (array $call): bool => $call[0] === 'ring' && $call[1] === $person));

        $sent = $this->askAndClaim('C:\\Devis\\a.pdf');
        $this->signal->calls = [];
        $this->send($sent, 'a.pdf', 'x');
        $this->assertCount(1, $rings(), 'filed');

        $refused = $this->askAndClaim('C:\\Devis\\b.pdf');
        $this->signal->calls = [];
        $this->assertTrue($this->store->finish($this->device, $refused, 'failed', null, 'Trop gros.'));
        $this->assertCount(1, $rings(), 'refused by the computer');

        $lost = $this->askAndClaim('C:\\Devis\\c.pdf', claim: false);
        $this->db->executeStatement('UPDATE companion_action SET created_at = ? WHERE id = ?', [
            (new \DateTimeImmutable('-10 minutes'))->format('Y-m-d H:i:s'),
            Uuid::fromString($lost)->getBytes(),
        ], [ParameterType::STRING, ParameterType::BINARY]);
        $this->signal->calls = [];
        $this->assertSame(1, $this->store->expireStale());
        $this->assertCount(1, $rings(), 'never taken by the computer');

        $listing = $this->store->request($this->device, $this->workspace, $this->yves, 'list_folder', ['path' => 'C:\\Devis']);
        $this->store->claimNext($this->device);
        $this->signal->calls = [];
        $this->store->finish($this->device, $listing, 'done', [], null);
        $this->assertSame([], $rings(), 'a listing the page reads at once rings nobody, as before');
    }

    public function testADocumentKeepsThePagesCapAndMediaTakeWhatTheServerAccepts(): void
    {
        $this->assertSame(['target' => 'document', 'max_bytes' => 10 * 1024 * 1024], CompanionImportRequestHandler::import('C:\\a\\Devis.PDF', 7));
        $this->assertSame(['target' => 'images', 'max_bytes' => 7], CompanionImportRequestHandler::import('logo.webp', 7));
        $this->assertSame(['target' => 'videos', 'max_bytes' => 7], CompanionImportRequestHandler::import('film.mov', 7));
        $this->assertNull(CompanionImportRequestHandler::import('setup.exe', 7));
        $this->assertNull(CompanionImportRequestHandler::import('sans-extension', 7));

        $envelope = 64 * 1024;
        $this->assertSame(100 * 1024 ** 2 - $envelope, CompanionImportRequestHandler::serverLimit('100M', '100M'));
        $this->assertSame(200 * 1024 ** 2 - $envelope, CompanionImportRequestHandler::serverLimit('1G', '200M'));
        $this->assertSame(512 * 1024, CompanionImportRequestHandler::serverLimit('512K', '2G'));
        $this->assertSame(100 * 1024 ** 2, CompanionImportRequestHandler::serverLimit('100M', '0'), 'post_max_size 0: no limit of its own');
        $this->assertSame(100 * 1024 ** 2 - $envelope, CompanionImportRequestHandler::serverLimit('-1', '100M'));
        $this->assertSame(200 * 1024 ** 2 - $envelope, CompanionImportRequestHandler::serverLimit('0', '0'), 'never unbounded');
    }

    public function testThePageAsksOnlyForAProjectItMayAddTo(): void
    {
        $folder = $this->createMock(WorkFolderEntity::class);
        $folder->method('getWorkspace')->willReturn($this->workspace);
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('ofId')->willReturn($folder);
        $access = $this->createMock(WorkFolderAccessControl::class);
        $denied = [];
        $access->method('denyUnlessGranted')->willReturnCallback(function (Permission $permission) use (&$denied): void {
            if ($permission === Permission::WORK_FOLDER_EDIT) {
                $denied[] = $permission;
                throw new HttpException('No.', \Easy\Http\Message\StatusCode::FORBIDDEN);
            }
        });
        $handler = new CompanionProjectFoldersRequestHandler($this->store, $folders, $access);

        try {
            $handler->handle($this->pageRequest('C:\\Devis\\a.pdf'));
            $this->fail('a reader of the project imports nothing');
        } catch (HttpException) {
            $this->assertSame([Permission::WORK_FOLDER_EDIT], $denied);
        }
        $this->assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM companion_action'));
    }

    public function testThePageAsksNothingForAProjectOfAnotherWorkspace(): void
    {
        $folder = $this->createMock(WorkFolderEntity::class);
        $folder->method('getWorkspace')->willReturn(new WorkspaceEntity($this->yves, new Name('Autre')));
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('ofId')->willReturn($folder);
        $handler = new CompanionProjectFoldersRequestHandler($this->store, $folders, $this->createMock(WorkFolderAccessControl::class));

        $this->assertSame(404, $handler->handle($this->pageRequest('C:\\Devis\\a.pdf'))->getStatusCode());
        $this->assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM companion_action'));
    }

    /** Sana, 17/12: a stolen API key must not copy whole files of the person's folders into a project. */
    public function testAnImportIsStartedFromThePageOnlyNeverWithAKey(): void
    {
        $folder = $this->createMock(WorkFolderEntity::class);
        $folder->method('getWorkspace')->willReturn($this->workspace);
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('ofId')->willReturn($folder);
        $handler = new CompanionProjectFoldersRequestHandler($this->store, $folders, $this->createMock(WorkFolderAccessControl::class));

        foreach ([AuthenticationContext::API_KEY, AuthenticationContext::BEARER] as $method) {
            $refused = $handler->handle($this->pageRequest('C:\Devis\a.pdf', $method));
            $this->assertSame(403, $refused->getStatusCode(), $method);
            $this->assertSame('session_required', json_decode((string) $refused->getBody(), true)['code']);
        }
        $this->assertSame(403, $handler->handle($this->pageRequest('C:\Devis\a.pdf')->withoutAttribute(AuthenticationContext::class))->getStatusCode());
        $this->assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM companion_action'), 'nothing asked of the computer');

        $this->assertSame(201, $handler->handle($this->pageRequest('C:\Devis\a.pdf'))->getStatusCode(), 'from the page');
    }

    public function testThePageAsksForAFileTheProjectTakes(): void
    {
        $folder = $this->createMock(WorkFolderEntity::class);
        $folder->method('getWorkspace')->willReturn($this->workspace);
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('ofId')->willReturn($folder);
        $handler = new CompanionProjectFoldersRequestHandler($this->store, $folders, $this->createMock(WorkFolderAccessControl::class));

        $refused = $handler->handle($this->pageRequest('C:\\Devis\\setup.exe'));
        $asked = $handler->handle($this->pageRequest('C:\\Devis\\a.pdf'));
        $outside = $handler->handle($this->pageRequest('C:\\Autre\\a.pdf'));

        $this->assertSame(422, $refused->getStatusCode());
        $this->assertSame(201, $asked->getStatusCode());
        $this->assertSame(10 * 1024 * 1024, json_decode((string) $asked->getBody(), true)['max_bytes']);
        $this->assertSame(422, $outside->getStatusCode());
        $this->assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM companion_action'));
    }

    /** The addresses the app and the page really call, through the router. */
    public function testTheRouterLeadsTheImportAddressesToTheirHandlers(): void
    {
        $router = new Router(new class implements ContainerInterface {
            public function get(string $id): object
            {
                return (new ReflectionClass($id))->newInstanceWithoutConstructor();
            }

            public function has(string $id): bool
            {
                return class_exists($id);
            }
        });
        $mapper = new AttributeMapper();
        $mapper->addPath(dirname(__DIR__, 3) . '/src/Presentation/RequestHandlers/Api/Companion');
        $mapper->disableCaching();
        $router->pushMapper($mapper);
        $id = Uuid::uuid4()->toString();

        $file = $router->dispatch(new ServerRequest([], [], "https://portia.test/api/companion/actions/{$id}/file", 'POST'));
        $page = $router->dispatch(new ServerRequest([], [], "https://portia.test/api/companion/projects/{$this->project}/local-folders/{$this->local}/imports", 'POST'));

        $this->assertInstanceOf(CompanionImportRequestHandler::class, $file->getRequestHandler());
        $this->assertInstanceOf(CompanionProjectFoldersRequestHandler::class, $page->getRequestHandler());
    }

    /** @param array{target:string,max_bytes:int} $import */
    private function askAndClaim(string $path, array $import = self::IMPORT, bool $claim = true): string
    {
        $asked = $this->store->requestImport($this->workspace, $this->yves, $this->project, $this->local, $path, $import);
        $this->assertIsArray($asked);
        if ($claim) {
            $this->assertNotNull($this->store->claimNext($this->device));
        }

        return $asked['id'];
    }

    private function send(string $id, ?string $name, string $content, ?string $token = null): ResponseInterface
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(fn (object $command): object => match (true) {
            $command instanceof ReadUserCommand => $this->yves,
            $command instanceof ReadWorkspaceCommand => $this->readWorkspace ?? $this->workspace,
        });
        $recorder = function (ServerRequestInterface $request): ResponseInterface {
            $this->filed[] = $request;
            $this->uploads[] = $_FILES['file'] ?? null;
            if ($this->expireWhileFiling !== null) {
                $this->db->executeStatement("UPDATE companion_action SET status = 'expired'");
            }

            return $this->answer;
        };
        $documents = $this->createMock(CreateEditorDocumentRequestHandler::class);
        $documents->method('handle')->willReturnCallback($recorder);
        $media = $this->createMock(CreateImageRequestHandler::class);
        $media->method('handle')->willReturnCallback($recorder);
        $errors = $this->createMock(ExceptionMiddleware::class);
        $errors->method('process')->willReturnCallback(
            fn (ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface => $handler->handle($request)
        );
        $handler = new CompanionImportRequestHandler($this->store, $dispatcher, $documents, $media, $errors, $this->createMock(EntityManagerInterface::class), new NullLogger());

        $stream = new Stream('php://memory', 'w+');
        $stream->write($content);
        $stream->rewind();
        $files = $name === null ? [] : ['file' => new UploadedFile($stream, strlen($content), UPLOAD_ERR_OK, $name, 'application/x-msdownload')];
        $request = (new ServerRequest([], $files, "https://portia.test/api/companion/actions/{$id}/file", 'POST'))
            ->withHeader('Authorization', 'Bearer ' . ($token ?? $this->token))
            ->withAttribute('id', $id);
        // What PHP keeps of the computer's upload: the app names no type.
        $_FILES = $name === null ? [] : ['file' => ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => '/tmp/phpUpload', 'error' => UPLOAD_ERR_OK, 'size' => strlen($content)]];
        try {
            return $handler->handle($request);
        } finally {
            $this->sentUpload = $_FILES['file'] ?? null;
            $_FILES = [];
        }
    }

    private function pageRequest(string $path, string $signedInBy = AuthenticationContext::COOKIE): ServerRequestInterface
    {
        return (new ServerRequest([], [], "https://portia.test/api/companion/projects/{$this->project}/local-folders/{$this->local}/imports", 'POST'))
            ->withAttribute(UserEntity::class, $this->yves)
            ->withAttribute(AuthenticationContext::class, new AuthenticationContext($signedInBy, null))
            ->withAttribute(WorkspaceEntity::class, $this->workspace)
            ->withAttribute('folder', $this->project)
            ->withAttribute('id', $this->local)
            ->withParsedBody(['path' => $path]);
    }

    /** @return array{status:string,output:?array,error:?string} */
    private function outcome(string $id): array
    {
        $outcome = $this->store->outcome($id);
        unset($outcome['taken']);

        return $outcome;
    }

    /** @return array{0:string,1:array} the computer's token and its row */
    private function linkComputer(UserEntity $user): array
    {
        $pairing = $this->store->createPairing('PC', 'windows', '0.7.0');
        $this->store->decidePairing($pairing['code'], $user, true);
        $token = $this->store->claimPairing($pairing['id'], $pairing['secret'])['token'];

        return [$token, $this->store->deviceByToken($token)];
    }
}
