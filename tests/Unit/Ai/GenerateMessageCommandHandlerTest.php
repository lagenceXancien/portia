<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\GenerateMessageCommandHandler;
use Ai\Application\Commands\GenerateMessageCommand;
use Ai\Application\Services\GenerationRunService;
use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Title\TitleServiceInterface;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\GenerationPhase;
use Ai\Domain\ValueObjects\Token;
use Ai\Domain\ValueObjects\Visibility;
use Ai\Domain\ValueObjects\Stream\FinishPart;
use Ai\Domain\ValueObjects\Stream\ErrorPart;
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\Services\BillingService;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use Tests\Support\Fixtures;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use PHPUnit\Framework\TestCase;

final class GenerateMessageCommandHandlerTest extends TestCase
{
    public function testPrivateConversationIsRejectedBeforeProviderBillingOrMutation(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $colleague = new UserEntity(
            new Email('private-conversation-colleague@example.test'),
            new FirstName('Private'),
            new LastName('Colleague')
        );
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);

        $conversation = Fixtures::conversation($workspace, $owner);
        $conversation->setVisibility(Visibility::PRIVATE);
        $messageCount = iterator_count($conversation->getMessages());

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::never())->method('assertCanConsume');
        $billing->expects(self::never())->method('consume');

        $command = new GenerateMessageCommand(
            $workspace,
            $colleague,
            $conversation,
            'test-chat-model'
        );
        $command->setPrompt('Read a private conversation');

        try {
            iterator_to_array(
                $this->handler($factory, billing: $billing)->handle($command),
                false
            );
            self::fail('A colleague must not mutate a private conversation.');
        } catch (LibraryItemNotFoundException) {
            self::assertSame(
                $messageCount,
                iterator_count($conversation->getMessages())
            );
        }
    }

    public function testTerminalFailedRunIsReplayedWithoutCallingProvider(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $runId = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Do not retry this provider call');
        $cmd->setGenerationRun($runId, $runId, 'failed');

        $parts = iterator_to_array($this->handler($factory)->handle($cmd), false);

        self::assertInstanceOf(ErrorPart::class, $parts[0]);
        self::assertSame('generation_failed', $parts[0]->getAttributes()['code']);
        self::assertInstanceOf(FinishPart::class, $parts[1]);
        self::assertSame('failed', $parts[1]->status);
        self::assertSame($runId, $parts[1]->runId);
    }

    public function testFailedRunReplaysPersistedPartialWithFailedFinish(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $parent = Fixtures::userMessage($conversation, $user, 'Original');
        $partial = \Ai\Domain\Entities\MessageEntity::assistantMessage(
            $conversation,
            new \Ai\Domain\ValueObjects\Content('Partial answer'),
            $parent,
            new CreditCount(1),
            new \Ai\Domain\ValueObjects\Model('test-chat-model')
        );
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $runId = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Do not retry');
        $cmd->setGenerationRun(
            $runId,
            $runId,
            'failed',
            (string) $partial->getId()
        );

        $parts = iterator_to_array($this->handler($factory)->handle($cmd), false);
        $finish = $parts[array_key_last($parts)];

        self::assertSame($partial, $parts[0]);
        self::assertInstanceOf(ErrorPart::class, $parts[1]);
        self::assertInstanceOf(FinishPart::class, $finish);
        self::assertSame('failed', $finish->status);
        self::assertSame((string) $partial->getId(), $finish->messageId);
        self::assertTrue($finish->persisted);
    }

    public function testBillingRejectionKeepsStableStreamCode(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $billing = $this->createMock(BillingService::class);
        $billing->method('assertCanConsume')->willThrowException(
            new InsufficientCreditsException()
        );

        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $connection->executeStatement(<<<'SQL'
CREATE TABLE conversation_generation_run (
 id BLOB PRIMARY KEY, status VARCHAR(16) NOT NULL,
 active_conversation_id BLOB NULL, finished_at DATETIME NULL
)
SQL);
        $runEm = $this->createMock(EntityManagerInterface::class);
        $runEm->method('getConnection')->willReturn($connection);
        $runs = new GenerationRunService($runEm);
        $runId = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Bill this');
        $cmd->setGenerationRun($runId, $runId, 'running');

        $parts = iterator_to_array(
            $this->handler(
                $factory,
                billing: $billing,
                generationRuns: $runs
            )->handle($cmd),
            false
        );

        self::assertInstanceOf(ErrorPart::class, $parts[0]);
        self::assertSame('billing_rejected', $parts[0]->getAttributes()['code']);
        self::assertFalse($parts[0]->getAttributes()['retryable']);
        self::assertSame('failed', $parts[1]->status);
    }

    public function testInternalGenerationWithoutDurableRunStillThrowsFailures(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $billing = $this->createMock(BillingService::class);
        $billing->method('assertCanConsume')->willThrowException(
            new InsufficientCreditsException()
        );
        $runs = new GenerationRunService(
            $this->createMock(EntityManagerInterface::class)
        );
        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Internal coach call');

        $this->expectException(InsufficientCreditsException::class);

        iterator_to_array(
            $this->handler(
                $factory,
                billing: $billing,
                generationRuns: $runs
            )->handle($cmd),
            false
        );
    }

    public function testFailureBeforeProviderStreamStillMarksPersistedAssistant(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::once())
            ->method('create')
            ->willThrowException(new RuntimeException('Provider unavailable'));
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $connection->executeStatement(<<<'SQL'
CREATE TABLE conversation_generation_run (
 id BLOB PRIMARY KEY, status VARCHAR(16) NOT NULL,
 active_conversation_id BLOB NULL, message_id BLOB NULL,
 finished_at DATETIME NULL
)
SQL);
        $runEm = $this->createMock(EntityManagerInterface::class);
        $runEm->method('getConnection')->willReturn($connection);
        $runId = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Persist the failure');
        $cmd->setGenerationRun($runId, $runId, 'running');

        $parts = iterator_to_array(
            $this->handler(
                $factory,
                generationRuns: new GenerationRunService($runEm)
            )->handle($cmd),
            false
        );
        $assistant = $conversation->getLastMessage();

        self::assertNotNull($cmd->partialMessageId);
        self::assertSame((string) $assistant?->getId(), $cmd->partialMessageId);
        self::assertInstanceOf(
            \Ai\Domain\ValueObjects\Parts\ErrorPart::class,
            $assistant?->getParts()->last()
        );
        self::assertSame('failed', $parts[array_key_last($parts)]->status);
        self::assertTrue($parts[array_key_last($parts)]->persisted);
    }

    public function testByokChatStillBillsPlatformServiceCost(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $service = $this->createMock(MessageServiceInterface::class);
        $service->method('generateMessage')
            ->willReturn($this->costedTokenStream('Tool-backed answer', 4));
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($service);
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::once())
            ->method('isBillable')
            ->with($workspace, self::callback(
                static fn(\Ai\Domain\ValueObjects\Model $model): bool =>
                    $model->value === 'test-chat-model'
            ))
            ->willReturn(false);
        $billing->expects(self::once())
            ->method('consume')
            ->with(
                $workspace,
                self::callback(
                    static fn(CreditCount $cost): bool => (float) $cost->value === 4.0
                ),
                self::callback(
                    static fn(\Ai\Domain\ValueObjects\Model $model): bool =>
                        $model->value === 'platform-services'
                )
            );
        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Use a platform tool');

        iterator_to_array(
            $this->handler($factory, billing: $billing)->handle($cmd),
            false
        );

        self::assertSame(4.0, (float) $conversation->getLastMessage()?->getCost()->value);
    }

    public function testNormalChatUsesMessageService(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        $service = $this->createMock(MessageServiceInterface::class);
        $service
            ->expects(self::once())
            ->method('generateMessage')
            ->willReturn($this->tokenStream('Hello back'));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::once())
            ->method('create')
            ->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Hello');

        $chunks = iterator_to_array($this->handler($factory)->handle($cmd), false);

        $assistant = $conversation->getLastMessage();
        self::assertNotNull($assistant);
        self::assertSame('Hello back', $assistant->getContent()->value);
        self::assertSame(
            ['accepted', 'preparing', 'model', 'finalizing'],
            $this->phaseNames($chunks)
        );
    }

    public function testChatRejectsModelWhenRegistryOrPlanAccessFails(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::never())
            ->method('create');

        $modelAccess = $this->createMock(WorkspaceModelAccessService::class);
        $modelAccess
            ->expects(self::once())
            ->method('isAccessible')
            ->with($workspace, self::anything(), 'llm')
            ->willReturn(false);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'disabled-chat-model');
        $cmd->setPrompt('Hello');

        $this->expectException(ModelNotAccessibleException::class);

        iterator_to_array($this->handler($factory, $modelAccess)->handle($cmd), false);
    }

    public function testLongProviderStreamIsPersistedWithoutTruncatingResponse(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        $service = $this->createMock(MessageServiceInterface::class);
        $service
            ->expects(self::once())
            ->method('generateMessage')
            ->willReturn($this->longTokenStream('x', 150));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::once())
            ->method('create')
            ->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Write a long answer');

        iterator_to_array($this->handler($factory)->handle($cmd), false);

        $assistant = $conversation->getLastMessage();
        self::assertNotNull($assistant);
        self::assertSame(str_repeat('x', 150), $assistant->getContent()->value);
    }

    public function testTitleFailureDoesNotHideTheCompletedAssistantResponse(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = new ConversationEntity($workspace, $user);

        $messageService = $this->createMock(MessageServiceInterface::class);
        $messageService
            ->expects(self::once())
            ->method('generateMessage')
            ->willReturn($this->tokenStream('Persisted answer'));

        $titleService = $this->createMock(TitleServiceInterface::class);
        $titleService
            ->expects(self::once())
            ->method('generateTitle')
            ->willThrowException(new RuntimeException('Stale title model'));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::exactly(2))
            ->method('create')
            ->willReturnCallback(static function (string $service) use ($messageService, $titleService) {
                return match ($service) {
                    MessageServiceInterface::class => $messageService,
                    TitleServiceInterface::class => $titleService,
                    default => throw new RuntimeException('Unexpected service ' . $service),
                };
            });

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::once())
            ->method('warning')
            ->with(
                'Conversation title generation failed.',
                self::callback(static fn(array $context): bool =>
                    $context['model'] === 'gpt-3.5-turbo'
                    && $context['exception'] instanceof RuntimeException)
            );

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Hello');

        $chunks = iterator_to_array($this->handler($factory, logger: $logger)->handle($cmd), false);
        $assistant = $conversation->getLastMessage();

        self::assertNotNull($assistant);
        self::assertSame('Persisted answer', $assistant->getContent()->value);
        self::assertNull($conversation->getTitle()->value);
        self::assertInstanceOf(FinishPart::class, $chunks[array_key_last($chunks)]);
        self::assertTrue(in_array($assistant, $chunks, true));
    }

    public function testParentMessageResumesConversationWithoutCreatingAnotherUserMessage(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $parent = Fixtures::userMessage($conversation, $user, 'Original prompt');
        $before = iterator_to_array($conversation->getMessages(), false);

        $service = $this->createMock(MessageServiceInterface::class);
        $service
            ->expects(self::once())
            ->method('generateMessage')
            ->willReturn($this->tokenStream('Regenerated answer'));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::once())
            ->method('create')
            ->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setParent((string) $parent->getId());

        iterator_to_array($this->handler($factory)->handle($cmd), false);

        $after = iterator_to_array($conversation->getMessages(), false);
        $assistant = $conversation->getLastMessage();

        self::assertCount(count($before) + 1, $after);
        self::assertSame('Regenerated answer', $assistant?->getContent()->value);
        self::assertSame($parent, $assistant?->getParent());
    }

    public function testAssistantParentRegeneratesFromItsUserParent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $userMessage = Fixtures::userMessage($conversation, $user, 'Original prompt');
        $oldAssistant = \Ai\Domain\Entities\MessageEntity::assistantMessage(
            $conversation,
            new \Ai\Domain\ValueObjects\Content('Old answer'),
            $userMessage,
            new CreditCount(0),
            new \Ai\Domain\ValueObjects\Model('test-chat-model')
        );

        $service = $this->createMock(MessageServiceInterface::class);
        $service->expects(self::once())
            ->method('generateMessage')
            ->with(self::anything(), $userMessage, self::anything())
            ->willReturn($this->tokenStream('New answer'));
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setParent((string) $oldAssistant->getId());

        iterator_to_array($this->handler($factory)->handle($cmd), false);

        self::assertSame($userMessage, $conversation->getLastMessage()?->getParent());
        self::assertSame('New answer', $conversation->getLastMessage()?->getText());
    }

    public function testGeneratedFileChunkIsAttachedToAssistantMessage(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $generatedFile = $this->file('generated/report.pdf');

        $service = $this->createMock(MessageServiceInterface::class);
        $service
            ->expects(self::once())
            ->method('generateMessage')
            ->willReturn($this->fileThenTokenStream($generatedFile, 'Voici le PDF.'));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::once())
            ->method('create')
            ->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Genere un PDF');

        iterator_to_array($this->handler($factory)->handle($cmd), false);

        $assistant = $conversation->getLastMessage();
        self::assertNotNull($assistant);
        self::assertSame('Voici le PDF.', $assistant->getContent()->value);
        self::assertEquals(3.5, $assistant->getCost()->value);

        $files = iterator_to_array($assistant->getFiles(), false);
        self::assertSame([$generatedFile], $files);
    }

    public function testWorkFolderContextStoresValidFolderOnConversation(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Project context',
            $user
        );

        $workFolders = $this->createMock(WorkFolderRepositoryInterface::class);
        $workFolders
            ->expects(self::once())
            ->method('ofId')
            ->willReturn($folder);

        $service = $this->createMock(MessageServiceInterface::class);
        $service
            ->expects(self::once())
            ->method('generateMessage')
            ->willReturn($this->tokenStream('Using folder context'));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::once())
            ->method('create')
            ->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Use project context');
        $cmd->setWorkFolder((string) $folder->getId());

        iterator_to_array($this->handler($factory, workFolders: $workFolders)->handle($cmd), false);

        self::assertSame((string) $folder->getId(), $conversation->getMeta('work_folder_id'));
    }

    public function testWorkFolderContextEmitsContextPhaseBeforeModelCall(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Project context',
            $user
        );

        $workFolders = $this->createMock(WorkFolderRepositoryInterface::class);
        $workFolders
            ->expects(self::once())
            ->method('ofId')
            ->willReturn($folder);

        $service = $this->createMock(MessageServiceInterface::class);
        $service
            ->expects(self::once())
            ->method('generateMessage')
            ->willReturn($this->tokenStream('Using folder context'));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::once())
            ->method('create')
            ->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Use project context');
        $cmd->setWorkFolder((string) $folder->getId());

        $chunks = iterator_to_array($this->handler($factory, workFolders: $workFolders)->handle($cmd), false);

        self::assertSame(
            ['accepted', 'preparing', 'context', 'model', 'finalizing'],
            $this->phaseNames($chunks)
        );
    }

    public function testWorkFolderContextIgnoresFolderFromAnotherWorkspace(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [$otherUser, $otherWorkspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $foreignFolder = new WorkFolderEntity(
            $otherWorkspace,
            WorkFolderType::PROJECT,
            'Foreign project',
            $otherUser
        );

        $workFolders = $this->createMock(WorkFolderRepositoryInterface::class);
        $workFolders
            ->expects(self::once())
            ->method('ofId')
            ->willReturn($foreignFolder);

        $service = $this->createMock(MessageServiceInterface::class);
        $service
            ->expects(self::once())
            ->method('generateMessage')
            ->willReturn($this->tokenStream('Hello back'));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::once())
            ->method('create')
            ->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Use project context');
        $cmd->setWorkFolder((string) $foreignFolder->getId());

        iterator_to_array($this->handler($factory, workFolders: $workFolders)->handle($cmd), false);

        self::assertFalse($conversation->hasMeta('work_folder_id'));
    }

    public function testCorruptImageUploadIsRejectedBeforeModelCall(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::never())
            ->method('create');

        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')->willReturn('uploads/chat/broken.png');
        $cdn->expects(self::never())->method('write');

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Analyse this image');
        $cmd->files = [$this->uploadedFile('broken.png', 'not-an-image', 12)];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Le fichier image est invalide ou corrompu.');

        iterator_to_array($this->handler($factory, cdn: $cdn)->handle($cmd), false);
    }

    public function testOversizedUploadIsRejectedBeforeCdnWrite(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::never())
            ->method('create');

        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('write');

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Analyse this file');
        $cmd->files = [$this->uploadedFile('large.pdf', 'small-test-body', 25 * 1024 * 1024 + 1)];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Le fichier dépasse la limite de 25 Mo pour le Chat.');

        iterator_to_array($this->handler($factory, cdn: $cdn)->handle($cmd), false);
    }

    private function handler(
        AiServiceFactoryInterface $factory,
        ?WorkspaceModelAccessService $modelAccess = null,
        ?WorkFolderRepositoryInterface $workFolders = null,
        ?CdnInterface $cdn = null,
        ?DocumentReader $reader = null,
        ?LoggerInterface $logger = null,
        ?BillingService $billing = null,
        ?GenerationRunService $generationRuns = null,
    ): GenerateMessageCommandHandler {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('flush');

        return new GenerateMessageCommandHandler(
            $em,
            $this->createMock(UserRepositoryInterface::class),
            $this->createMock(WorkspaceRepositoryInterface::class),
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(AssistantRepositoryInterface::class),
            $workFolders ?: $this->createMock(WorkFolderRepositoryInterface::class),
            $this->createMock(StreamFactoryInterface::class),
            $factory,
            $this->createMock(EventDispatcherInterface::class),
            $cdn ?: $this->createMock(CdnInterface::class),
            $reader ?: $this->createMock(DocumentReader::class),
            $this->createMock(VectorStoreInterface::class),
            $modelAccess ?: $this->accessibleModels(),
            billing: $billing,
            logger: $logger,
            generationRuns: $generationRuns
        );
    }

    private function accessibleModels(): WorkspaceModelAccessService
    {
        $modelAccess = $this->createMock(WorkspaceModelAccessService::class);
        $modelAccess
            ->method('isAccessible')
            ->willReturn(true);

        return $modelAccess;
    }

    /**
     * @param array<int,mixed> $chunks
     * @return string[]
     */
    private function phaseNames(array $chunks): array
    {
        return array_values(array_map(
            static fn(Chunk $chunk): string => $chunk->data->phase,
            array_filter(
                $chunks,
                static fn(mixed $chunk): bool => $chunk instanceof Chunk
                    && $chunk->data instanceof GenerationPhase
            )
        ));
    }

    /**
     * @return \Generator<int,Chunk,null,CreditCount>
     */
    private function tokenStream(string $text): \Generator
    {
        yield new Chunk(new Token($text));

        return new CreditCount(0);
    }

    /**
     * @return \Generator<int,Chunk,null,CreditCount>
     */
    private function longTokenStream(string $token, int $count): \Generator
    {
        for ($i = 0; $i < $count; $i++) {
            yield new Chunk(new Token($token));
        }

        return new CreditCount(0);
    }

    /**
     * @return \Generator<int,Chunk,null,CreditCount>
     */
    private function costedTokenStream(string $text, float $cost): \Generator
    {
        yield new Chunk(new Token($text));

        return new CreditCount($cost);
    }

    /**
     * @return \Generator<int,Chunk,null,CreditCount>
     */
    private function fileThenTokenStream(FileEntity $file, string $text): \Generator
    {
        yield new Chunk($file);
        yield new Chunk(new Token($text));

        return new CreditCount(3.5);
    }

    private function file(string $name): FileEntity
    {
        return new FileEntity(
            new Storage('local'),
            new ObjectKey($name),
            new Url('https://example.test/' . $name),
            new Size(256)
        );
    }

    private function uploadedFile(string $filename, string $contents, int $size): UploadedFileInterface
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('rewind');
        $stream->method('getContents')->willReturn($contents);

        $file = $this->createMock(UploadedFileInterface::class);
        $file->method('getClientFilename')->willReturn($filename);
        $file->method('getStream')->willReturn($stream);
        $file->method('getSize')->willReturn($size);

        return $file;
    }
}
