<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\GenerateMessageCommand;
use Ai\Domain\ValueObjects\Visibility;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\AssistantAccessControl;
use Presentation\EventStream\Streamer;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Ai\MessageApi;
use Presentation\Validation\Validator;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

final class MessageApiContractTest extends TestCase
{
    public function testPrivateConversationReturnsNotFoundBeforeGenerationDispatch(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $colleague = new UserEntity(
            new Email('message-api-colleague@example.test'),
            new FirstName('Message'),
            new LastName('Colleague')
        );
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);

        $conversation = Fixtures::conversation($workspace, $owner);
        $conversation->setVisibility(Visibility::PRIVATE);

        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        try {
            $this->api($validator, $dispatcher, $conversation)->handle(
                $this->request(
                    $workspace,
                    $colleague,
                    (string) $conversation->getId()
                )->withParsedBody((object) [
                    'model' => 'test-chat-model',
                    'content' => 'Read private data',
                ])
            );
            self::fail('A private conversation must not reach generation.');
        } catch (NotFoundException $error) {
            self::assertSame('cid', $error->param);
            self::assertSame('resource_not_found', $error->errorCode);
        }
    }

    public function testMessageApiPayloadDoesNotExposeRemovedRuntimeFields(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        $validator = $this->createMock(Validator::class);
        $validator
            ->expects(self::once())
            ->method('validateRequest')
            ->with(
                self::anything(),
                self::callback(function (array $rules): bool {
                    self::assertArrayHasKey('work_folder_id', $rules);
                    self::assertArrayNotHasKey('assistant' . '_skill_ids', $rules);
                    self::assertArrayNotHasKey('assistant' . '_runtime', $rules);

                    return true;
                })
            );

        $dispatcher = $this->dispatcher(function (GenerateMessageCommand $cmd) use ($conversation): void {
            self::assertFalse(property_exists($cmd, 'assistantSkillIds'));
            self::assertFalse(property_exists($cmd, 'assistantRuntime'));
            $conversationId = $cmd->conversation instanceof \Ai\Domain\Entities\ConversationEntity
                ? (string) $cmd->conversation->getId()
                : (string) $cmd->conversation;
            self::assertSame((string) $conversation->getId(), $conversationId);
            self::assertSame('Hello', $cmd->prompt?->value);
        });

        $response = $this->api($validator, $dispatcher, $conversation)->handle(
            $this->request($workspace, $user, (string) $conversation->getId())
            ->withParsedBody((object) [
                'model' => 'test-chat-model',
                'content' => 'Hello',
                'assistant' . '_skill_ids' => ['019e83d8-bd16-7058-9b6b-127134288b4e'],
            ])
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
    }

    public function testMessageApiKeepsWorkFolderIdInCommand(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $folderId = '019e83d8-bd16-7058-9b6b-127134288b4e';

        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        $dispatcher = $this->dispatcher(function (GenerateMessageCommand $cmd) use ($folderId): void {
            self::assertSame($folderId, (string) $cmd->workFolderId);
        });

        $response = $this->api($validator, $dispatcher, $conversation)->handle(
            $this->request($workspace, $user, (string) $conversation->getId())
                ->withParsedBody((object) [
                    'model' => 'test-chat-model',
                    'content' => 'Hello',
                    'work_folder_id' => $folderId,
                ])
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testReasoningFalseRemainsDisabled(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $validator = $this->createMock(Validator::class);
        $dispatcher = $this->dispatcher(function (GenerateMessageCommand $cmd): void {
            self::assertFalse($cmd->reasoning);
            self::assertNotEmpty($cmd->idempotencyKey);
        });

        $response = $this->api($validator, $dispatcher, $conversation)->handle(
            $this->request($workspace, $user, (string) $conversation->getId())
                ->withParsedBody((object) [
                    'model' => 'test-chat-model',
                    'content' => 'Hello',
                    'reasoning' => false,
                ])
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue(\Ramsey\Uuid\Uuid::isValid(
            $response->getHeaderLine('Idempotency-Key')
        ));
    }

    public function testReasoningTrueFromMultipartFormDataIsNormalized(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $validator = $this->createMock(Validator::class);
        $dispatcher = $this->dispatcher(function (GenerateMessageCommand $cmd): void {
            self::assertTrue($cmd->reasoning);
        });

        $response = $this->api($validator, $dispatcher, $conversation)->handle(
            $this->request($workspace, $user, (string) $conversation->getId())
                ->withParsedBody((object) [
                    'model' => 'test-chat-model',
                    'content' => 'Hello',
                    'reasoning' => 'true',
                ])
        );

        self::assertSame(200, $response->getStatusCode());
    }

    private function api(
        Validator $validator,
        Dispatcher $dispatcher,
        \Ai\Domain\Entities\ConversationEntity $conversation,
    ): MessageApi {
        $repository = new InMemoryLibraryItemRepository();
        $repository->add($conversation);

        return new MessageApi(
            $this->createMock(AssistantAccessControl::class),
            $validator,
            $dispatcher,
            $this->createMock(Streamer::class),
            $repository
        );
    }

    private function request($workspace, $user, string $conversationId): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(\Workspace\Domain\Entities\WorkspaceEntity::class, $workspace)
            ->withAttribute(\User\Domain\Entities\UserEntity::class, $user)
            ->withAttribute('cid', $conversationId);
    }

    private function dispatcher(callable $assertCommand): Dispatcher
    {
        $dispatcher = $this
            ->getMockBuilder(Dispatcher::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['dispatch'])
            ->getMock();

        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(function (GenerateMessageCommand $cmd) use ($assertCommand): bool {
                $assertCommand($cmd);

                return true;
            }))
            ->willReturn($this->emptyGenerator());

        return $dispatcher;
    }

    private function emptyGenerator(): \Generator
    {
        if (false) {
            yield null;
        }
    }
}
