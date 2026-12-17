<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use Access\Application\Services\{ResourceMoveService, WorkFolderLinkAccessService};
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\{AccessDecisionService, AccessResourceDescriptorFactory};
use AgentWork\Application\ProjectDocuments;
use AgentWork\Infrastructure\Chat\ProjectFilesTool;
use Ai\Application\Services\EditorDocumentRevisionService;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Doctrine\ORM\{EntityManagerInterface, EntityRepository, Query, QueryBuilder};
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\Services\TaskNotices;
use Tests\Support\Fixtures;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\{WorkFolderEntity, WorkFolderTaskEntity};
use WorkFolder\Domain\Repositories\{WorkFolderLinkRepositoryInterface, WorkFolderRepositoryInterface, WorkFolderTaskRepositoryInterface};
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** Essai 17/12: the chat brings a document up to date in place and gives a task, in its own project only. */
final class ProjectFilesToolTest extends TestCase
{
    public function testItUpdatesInPlaceAndNeverTouchesAnotherProject(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Savana', $owner);
        $other = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Autre', $owner);
        $sheet = Fixtures::document($workspace, $owner, 'Fiche')->setWorkFolder($project);
        $sheet->setContent(new Content('avant'));
        $foreign = Fixtures::document($workspace, $owner, 'Fiche')->setWorkFolder($other);

        $library = $this->createMock(LibraryItemRepositoryInterface::class);
        foreach (['filterByWorkspace', 'filterByMetaValue', 'excludeMetaKey', 'filterByType', 'setMaxResults', 'add'] as $method) {
            $library->method($method)->willReturnSelf();
        }
        $library->method('getIterator')->willReturnCallback(static fn () => new \ArrayIterator([$sheet]));
        $library->method('ofId')->willReturnCallback(static fn ($id) => (string) $id === (string) $sheet->getId() ? $sheet : $foreign);
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        foreach (['filterByParent', 'filterNotTrashed'] as $method) {
            $folders->method($method)->willReturnSelf();
        }
        $folders->method('getIterator')->willReturnCallback(static fn () => new \ArrayIterator([]));
        $query = $this->createMock(Query::class);
        $builder = $this->createMock(QueryBuilder::class);
        foreach (['where', 'setParameter', 'orderBy', 'setMaxResults'] as $method) {
            $builder->method($method)->willReturnSelf();
        }
        $builder->method('getQuery')->willReturn($query);
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('createQueryBuilder')->willReturn($builder);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $em->expects(self::once())->method('persist'); // the former version
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([]);
        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('candidates')->willReturn([$owner]);
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->expects(self::once())->method('add')->with(self::callback(
            static fn (WorkFolderTaskEntity $task): bool => $task->getAssignee() === $owner && $task->getDueAt()?->format('Y-m-d') === '2027-01-29',
        ))->willReturnSelf();
        $notices = $this->createMock(TaskNotices::class);
        $notices->expects(self::once())->method('assigned');
        $bare = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $documents = new ProjectDocuments(
            $library, $folders, $this->createMock(WorkFolderService::class), $this->createMock(WorkFolderLinkRepositoryInterface::class),
            new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $bare(ResourceMoveService::class),
            $bare(WorkFolderLinkAccessService::class), new EditorDocumentRevisionService($em), $em, $assignees, $notices, $tasks,
        );
        $tool = new ProjectFilesTool($documents, $em, static fn (): bool => true);
        $conversation = new ConversationEntity($workspace, $owner);
        $call = static fn (array $params): array => json_decode($tool->call($conversation, $workspace, $owner, null, $params)->content, true);

        self::assertStringContainsString('in no project', $call(['action' => 'list'])['error']);
        $conversation->setWorkFolder($project);
        self::assertSame(['Fiche'], array_column($call(['action' => 'list'])['documents'], 'title'));
        self::assertSame('updated', $call(['action' => 'update', 'document_ids' => [(string) $sheet->getId()], 'content' => 'après'])['status'] ?? null);
        self::assertSame('après', $sheet->getContent()->value);
        self::assertArrayHasKey('error', $call(['action' => 'update', 'document_ids' => [(string) $foreign->getId()], 'content' => 'x']));
        self::assertSame($sheet, $documents->named(' fiche ', $project, $owner));
        self::assertNull($documents->named('Brief', $project, $owner));
        self::assertArrayHasKey('error', $call(['action' => 'create_task', 'name' => 'Relancer', 'due_date' => 'bientôt']));
        self::assertSame('task_created', $call(['action' => 'create_task', 'name' => 'Relancer', 'due_date' => '2027-01-29'])['status'] ?? null);
    }
}
