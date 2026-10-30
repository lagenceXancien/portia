<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessRole;
use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Application\Services\MeetingReportService;
use Ai\Application\Services\TranscriptionActionDocumentFactory;
use Ai\Application\Services\TranscriptionActionDocumentIdentity;
use Ai\Application\Services\TranscriptionActionDocumentWriter;
use Ai\Application\Services\TranscriptionActionPromptBuilder;
use Ai\Application\Services\TranscriptionAiGenerator;
use Ai\Application\Services\TranscriptionContentContextBuilder;
use Ai\Application\Services\WorkspaceCreditRecorder;
use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Transcription;
use Ai\Domain\ValueObjects\Visibility;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Generator;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\Library\MeetingReportRequestHandler;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/** The meeting's one shared report (lot 2, 29/10). */
final class MeetingReportTest extends TestCase
{
    private const REPORT = "## En bref\n\nSpeaker A présente le budget, Koffi valide. [00:04]\n\n"
        . "<!-- speakers: {\"A\": {\"name\": \"Awa\", \"at\": \"00:04\"}, \"B\": {\"name\": \"Kofi\", \"at\": \"00:09\"}} -->";

    public function testWrittenOnceThenRenamedWithoutBeingWrittenAgain(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $meeting = $this->meeting($workspace, $user);
        $handler = $this->handler($meeting, new InMemoryLibraryItemRepository(), completions: 1);

        $created = $handler->handle($this->request($workspace, $user, $meeting, 'POST'));
        $payload = json_decode((string) $created->getBody(), true);

        self::assertSame(201, $created->getStatusCode());
        self::assertStringNotContainsString('speakers:', $payload['markdown']);
        self::assertStringContainsString('Speaker A présente', $payload['markdown']);
        // Only the voice nobody named gets a suggestion.
        self::assertSame(['A' => ['name' => 'Awa', 'at' => '00:04']], $meeting->getMeta('speaker_suggestions'));

        $meeting->addMeta('speakers', ['A' => 'Awa Diop', 'B' => 'Koffi']);
        $read = $handler->handle($this->request($workspace, $user, $meeting, 'GET'));
        $payload = json_decode((string) $read->getBody(), true);

        self::assertSame(200, $read->getStatusCode());
        self::assertStringContainsString('Awa Diop présente le budget, Koffi valide. [00:04]', $payload['markdown']);
    }

    public function testTheReportFollowsTheMeetingsRights(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $colleague = new UserEntity(new Email('colleague@example.test'), new FirstName('Col'), new LastName('League'));
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);

        $meeting = $this->meeting($workspace, $owner);
        $report = Fixtures::document($workspace, $owner, 'Report');
        $report->setVisibility(Visibility::WORKSPACE);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn($meeting);
        $access = new LibraryItemAccessControl($dispatcher);

        self::assertTrue($access->isGranted(Permission::LIBRARY_ITEM_READ, $colleague, $report));

        $report->addMeta(MeetingReportService::META, (string) $meeting->getId());
        self::assertFalse($access->isGranted(Permission::LIBRARY_ITEM_READ, $colleague, $report));

        $meeting->setVisibility(Visibility::WORKSPACE);
        self::assertTrue($access->isGranted(Permission::LIBRARY_ITEM_READ, $colleague, $report));
    }

    public function testEveryAccessDecisionOnTheReportIsTheMeetingsOne(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $writer = new UserEntity(new Email('writer@example.test'), new FirstName('Wri'), new LastName('Ter'));
        $workspace->addUser($writer);
        $meeting = $this->meeting($workspace, $owner);
        $report = Fixtures::document($workspace, $writer, 'Report');

        $items = $this->createMock(LibraryItemRepositoryInterface::class);
        $items->method('ofId')->willReturn($meeting);
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([]);
        $grants->method('ofWorkspace')->willReturn([]);
        $access = new AccessDecisionService($grants, new AccessResourceDescriptorFactory(), items: $items);

        self::assertFalse($access->isGranted(AccessCapability::EDIT, $owner, $report));

        $report->addMeta(MeetingReportService::META, (string) $meeting->getId());
        self::assertSame(AccessRole::OWNER, $access->decide($owner, $report)->role);
    }

    private function handler(
        TranscriptionEntity $meeting,
        InMemoryLibraryItemRepository $repo,
        int $completions,
    ): MeetingReportRequestHandler {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')
            ->with(self::isInstanceOf(ReadLibraryItemCommand::class))
            ->willReturn($meeting);

        $completion = $this->createMock(CompletionServiceInterface::class);
        $completion->expects(self::exactly($completions))->method('generateCompletion')
            ->willReturnCallback(fn (): Generator => $this->completion(self::REPORT));
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($completion);

        $formatter = new EditorDocumentFormatter();
        $identity = new TranscriptionActionDocumentIdentity();
        $prompts = new TranscriptionActionPromptBuilder(new TranscriptionContentContextBuilder());
        $em = $this->createMock(EntityManagerInterface::class);

        return new MeetingReportRequestHandler(
            new LibraryItemAccessControl($dispatcher),
            $dispatcher,
            new MeetingReportService(
                $repo,
                new TranscriptionAiGenerator($factory),
                $prompts,
                new TranscriptionActionDocumentFactory($formatter, $identity, $prompts),
                new TranscriptionActionDocumentWriter(
                    $repo,
                    $em,
                    new WorkspaceCreditRecorder($this->createMock(EventDispatcherInterface::class))
                ),
                $formatter,
                $em,
            ),
        );
    }

    private function meeting(WorkspaceEntity $workspace, UserEntity $user): TranscriptionEntity
    {
        $meeting = new TranscriptionEntity(
            $workspace,
            $user,
            new FileEntity(
                new Storage('local'),
                new ObjectKey('tests/audio.wav'),
                new Url('https://example.test/audio.wav'),
                new Size(128)
            ),
            new Title('Budget'),
            new Transcription('Bonjour. Merci Koffi.', 'fr', 12.0, [
                ['text' => 'Bonjour.', 'start' => 0.0, 'end' => 6.0, 'speaker' => 'A'],
                ['text' => 'Merci Koffi.', 'start' => 6.0, 'end' => 12.0, 'speaker' => 'B'],
            ]),
            new Model('whisper-1')
        );
        $meeting->addMeta('speakers', ['B' => 'Koffi']);

        return $meeting;
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user, TranscriptionEntity $meeting, string $method): ServerRequest
    {
        return (new ServerRequest(method: $method))
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute('id', (string) $meeting->getId());
    }

    /** @return Generator<int,TextDeltaPart,null,CreditCount> */
    private function completion(string $text): Generator
    {
        yield new TextDeltaPart($text);

        return new CreditCount(1.25);
    }
}
