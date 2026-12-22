<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\AiContextAccessService;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\Tools\InternalDocumentText;
use Ai\Infrastructure\Services\Tools\WorkFolderContext;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Rag\Application\Security\ApprovedKnowledgeModelPolicy;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use Tests\Support\InMemoryWorkFolderRepository;
use WorkFolder\Application\Services\WorkFolderContextPackBuilder;
use WorkFolder\Application\Services\WorkFolderContextRetrievalResult;
use WorkFolder\Application\Services\WorkFolderContextRetrievalService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** « Models allowed to read internal documents » holds for a project's documents in the Chat (22/12). */
final class ChatDocumentModelsTest extends TestCase
{
    private const KEY = 'INTERNAL_KNOWLEDGE_MODELS';
    private ?string $env = null;

    protected function setUp(): void
    {
        $this->env = $_ENV[self::KEY] ?? null;
        $_ENV[self::KEY] = 'allowed-model';
    }

    protected function tearDown(): void
    {
        unset($_ENV[self::KEY]);
        if ($this->env !== null) {
            $_ENV[self::KEY] = $this->env;
        }
    }

    public function testAnAllowedModelReadsTheProjectsDocumentsAndTheConversationRemembersIt(): void
    {
        [$message, $tool] = $this->project();
        $answer = $tool->callForMessage($message, new Model('allowed-model'))->content;

        foreach (['SECRET-PAGE', 'SECRET-BLOCK', 'SECRET-EXCERPT', 'Appeler le client'] as $text) {
            self::assertStringContainsString($text, $answer);
        }
        self::assertStringNotContainsString('documents_closed', $answer);
        self::assertTrue($message->getConversation()->getMeta(ApprovedKnowledgeModelPolicy::DOCUMENTS_READ_META));
    }

    public function testAModelOutsideTheListKeepsTheProjectAndTheTitlesAndSaysWhy(): void
    {
        [$message, $tool] = $this->project();
        $answer = $tool->callForMessage($message, new Model('other-model'))->content;

        self::assertStringNotContainsString('SECRET', $answer);
        self::assertStringContainsString('Le brief', $answer);
        self::assertStringContainsString('Appeler le client', $answer);
        self::assertStringContainsString('The selected model can’t read internal documents.', json_decode($answer, true)['documents_closed']);
        self::assertNull($message->getConversation()->getMeta(ApprovedKnowledgeModelPolicy::DOCUMENTS_READ_META));
    }

    public function testACallWithoutAKnownModelReadsNoDocument(): void
    {
        [$message, $tool] = $this->project();
        $conversation = $message->getConversation();
        $answer = $tool->call($conversation, $conversation->getWorkspace(), $conversation->getUser())->content;

        self::assertStringNotContainsString('SECRET', $answer);
    }

    public function testThePageOpenBesideTheChatStaysReadableNotItsProjectsDocuments(): void
    {
        [$message] = $this->project();
        $page = ['title' => 'Ma page', 'blocks' => [['id' => 'b1', 'type' => 'paragraph', 'markdown' => 'OPEN-PAGE']],
            'work_folder_context' => ['tasks' => ['items' => [['title' => 'Relire', 'document_excerpt' => 'SECRET-TASK']]]]];
        $closed = (new InternalDocumentText())->forModel($message->getConversation(), new Model('other-model'), $page);

        self::assertSame($page['blocks'], $closed['blocks']);
        self::assertSame('Relire', $closed['work_folder_context']['tasks']['items'][0]['title']);
        self::assertStringNotContainsString('SECRET', (string) json_encode($closed));
    }

    public function testAProjectWithoutDocumentsSaysNothingAndLocksNothing(): void
    {
        [$message] = $this->project();
        $payload = ['documents' => [], 'relevant_context' => [['type' => 'project_task', 'content' => 'x']]];
        foreach (['allowed-model', 'other-model'] as $model) {
            self::assertSame($payload, (new InternalDocumentText())->forModel($message->getConversation(), new Model($model), $payload));
        }
        self::assertNull($message->getConversation()->getMeta(ApprovedKnowledgeModelPolicy::DOCUMENTS_READ_META));
    }

    /** @return array{0:\Ai\Domain\Entities\MessageEntity,1:WorkFolderContext} */
    private function project(): array
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Prospect', $user);
        $conversation = Fixtures::conversation($workspace, $user);
        $conversation->addMeta('work_folder_id', (string) $folder->getId());
        $page = Fixtures::document($workspace, $user, 'Le brief');
        $page->setContent(new Content('SECRET-PAGE'));
        $page->setWorkFolder($folder);

        $pack = $this->createMock(WorkFolderContextPackBuilder::class);
        $pack->method('compactContext')->willReturn(['object_scopes' => ['project_linked_objects' => [
            'items_preview' => [['title' => 'Devis', 'content_excerpt' => 'SECRET-EXCERPT']]]]]);
        $retrieval = $this->createMock(WorkFolderContextRetrievalService::class);
        $retrieval->method('retrieve')->willReturn(new WorkFolderContextRetrievalResult([
            ['type' => 'linked_library_item', 'content' => 'SECRET-BLOCK'],
            ['type' => 'project_task', 'content' => 'Appeler le client'],
        ], 2, 2, 0, 5000, 'fresh', new CreditCount(0)));

        return [Fixtures::userMessage($conversation, $user, 'Que dit le brief ?'), new WorkFolderContext(
            (new InMemoryWorkFolderRepository())->add($folder),
            $pack,
            $retrieval,
            new AiContextAccessService(new LibraryItemReadPolicy()),
            (new InMemoryLibraryItemRepository())->add($page),
        )];
    }
}
