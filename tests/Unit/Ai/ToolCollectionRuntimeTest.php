<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\ChatHistory;
use Ai\Infrastructure\Services\Tools\EditorDocumentContext;
use Ai\Infrastructure\Services\Tools\EmbeddingSearch;
use Ai\Infrastructure\Services\Tools\GenerateDocument;
use Ai\Infrastructure\Services\Tools\GeneratePdf;
use Ai\Infrastructure\Services\Tools\GetMemory;
use Ai\Infrastructure\Services\Tools\GoogleSearch;
use Ai\Infrastructure\Services\Tools\KeyFacts;
use Ai\Infrastructure\Services\Tools\KnowledgeBase;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Ai\Infrastructure\Services\Tools\ToolInterface;
use Ai\Infrastructure\Services\Tools\WebExtract;
use Ai\Infrastructure\Services\Tools\WebRead;
use Ai\Infrastructure\Services\Tools\WebScrap;
use Ai\Infrastructure\Services\Tools\WebSearch;
use Ai\Infrastructure\Services\Tools\WorkFolderContext;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\ValueObjects\Name;
use Billing\Domain\Entities\PlanSnapshotEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\PlanConfig;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use DateTimeImmutable;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ToolCollectionRuntimeTest extends TestCase
{
    public function testPlanEnabledToolsAreExposedWithoutRuntimeFiltering(): void
    {
        [$message] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'tools' => [
                GoogleSearch::LOOKUP_KEY => true,
                'memory' => true,
            ],
        ]);

        $collection = $this->toolCollection([
            GoogleSearch::LOOKUP_KEY => new RuntimeFakeTool('google'),
            GenerateDocument::LOOKUP_KEY => new RuntimeFakeTool('document'),
            GetMemory::LOOKUP_KEY => new RuntimeFakeTool('memory'),
            ChatHistory::LOOKUP_KEY => new RuntimeFakeTool('history'),
        ]);

        $keys = array_keys(iterator_to_array($collection->getToolsForMessage($message)));

        self::assertContains(GoogleSearch::LOOKUP_KEY, $keys);
        self::assertContains(GenerateDocument::LOOKUP_KEY, $keys);
        self::assertContains(GetMemory::LOOKUP_KEY, $keys);
        self::assertContains(ChatHistory::LOOKUP_KEY, $keys);
    }

    public function testUserDisabledToolsStillHidePlanTools(): void
    {
        [$message] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'tools' => [
                GoogleSearch::LOOKUP_KEY => true,
                'memory' => true,
            ],
        ]);
        $message->getUser()?->setPreferences([
            'disabled_tools' => [GoogleSearch::LOOKUP_KEY],
        ]);

        $collection = $this->toolCollection([
            GoogleSearch::LOOKUP_KEY => new RuntimeFakeTool('google'),
            GenerateDocument::LOOKUP_KEY => new RuntimeFakeTool('document'),
            GetMemory::LOOKUP_KEY => new RuntimeFakeTool('memory'),
        ]);

        $keys = array_keys(iterator_to_array($collection->getToolsForMessage($message)));

        self::assertContains(GenerateDocument::LOOKUP_KEY, $keys);
        self::assertContains(GetMemory::LOOKUP_KEY, $keys);
        self::assertNotContains(GoogleSearch::LOOKUP_KEY, $keys);
    }

    public function testPlanDisabledToolsAreNotExposed(): void
    {
        [$message] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'tools' => [
                GoogleSearch::LOOKUP_KEY => false,
                GeneratePdf::LOOKUP_KEY => false,
            ],
        ]);

        $collection = $this->toolCollection([
            GoogleSearch::LOOKUP_KEY => new RuntimeFakeTool('google'),
            GeneratePdf::LOOKUP_KEY => new RuntimeFakeTool('pdf'),
        ]);

        $keys = array_keys(iterator_to_array($collection->getToolsForMessage($message)));

        self::assertNotContains(GoogleSearch::LOOKUP_KEY, $keys);
        self::assertNotContains(GeneratePdf::LOOKUP_KEY, $keys);
    }

    public function testWebSearchTakesPriorityOverLegacyGoogleSearch(): void
    {
        [$message] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'tools' => [
                WebSearch::LOOKUP_KEY => true,
                GoogleSearch::LOOKUP_KEY => true,
            ],
        ]);

        $collection = $this->toolCollection([
            WebSearch::LOOKUP_KEY => new RuntimeFakeTool('web search'),
            GoogleSearch::LOOKUP_KEY => new RuntimeFakeTool('google'),
        ]);

        $keys = array_keys(iterator_to_array($collection->getToolsForMessage($message)));

        self::assertContains(WebSearch::LOOKUP_KEY, $keys);
        self::assertNotContains(GoogleSearch::LOOKUP_KEY, $keys);
    }

    public function testLegacyGoogleSearchRemainsFallbackWhenWebSearchIsUnavailable(): void
    {
        [$message] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'tools' => [
                WebSearch::LOOKUP_KEY => true,
                GoogleSearch::LOOKUP_KEY => true,
            ],
        ]);

        $collection = $this->toolCollection([
            WebSearch::LOOKUP_KEY => new RuntimeFakeTool('web search', enabled: false),
            GoogleSearch::LOOKUP_KEY => new RuntimeFakeTool('google'),
        ]);

        $keys = array_keys(iterator_to_array($collection->getToolsForMessage($message)));

        self::assertNotContains(WebSearch::LOOKUP_KEY, $keys);
        self::assertContains(GoogleSearch::LOOKUP_KEY, $keys);
    }

    public function testLegacyGoogleSearchRemainsFallbackWhenWebResearchModelIsNotGranted(): void
    {
        [$message] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'models' => [
                'web_research' => false,
            ],
            'tools' => [
                WebSearch::LOOKUP_KEY => true,
                GoogleSearch::LOOKUP_KEY => true,
            ],
        ]);

        $collection = $this->toolCollection([
            WebSearch::LOOKUP_KEY => new RuntimeFakeTool('web search'),
            GoogleSearch::LOOKUP_KEY => new RuntimeFakeTool('google'),
        ]);

        $keys = array_keys(iterator_to_array($collection->getToolsForMessage($message)));

        self::assertNotContains(WebSearch::LOOKUP_KEY, $keys);
        self::assertContains(GoogleSearch::LOOKUP_KEY, $keys);
    }

    public function testLegacyGoogleSearchRemainsFallbackWhenWebResearchCapabilityIsDisabledInRegistry(): void
    {
        [$message] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'tools' => [
                WebSearch::LOOKUP_KEY => true,
                GoogleSearch::LOOKUP_KEY => true,
            ],
        ]);

        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([
            [
                'key' => 'capabilities',
                'models' => [
                    [
                        'key' => 'web_research',
                        'enabled' => false,
                    ],
                ],
            ],
        ]);

        $collection = $this->toolCollection([
            WebSearch::LOOKUP_KEY => new RuntimeFakeTool('web search'),
            GoogleSearch::LOOKUP_KEY => new RuntimeFakeTool('google'),
        ], $registry);

        $keys = array_keys(iterator_to_array($collection->getToolsForMessage($message)));

        self::assertNotContains(WebSearch::LOOKUP_KEY, $keys);
        self::assertContains(GoogleSearch::LOOKUP_KEY, $keys);
    }

    public function testWebReadTakesPriorityOverLegacyWebScrap(): void
    {
        [$message] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'tools' => [
                WebRead::LOOKUP_KEY => true,
                WebScrap::LOOKUP_KEY => true,
            ],
        ]);

        $collection = $this->toolCollection([
            WebRead::LOOKUP_KEY => new RuntimeFakeTool('web read'),
            WebScrap::LOOKUP_KEY => new RuntimeFakeTool('web scrap'),
        ]);

        $keys = array_keys(iterator_to_array($collection->getToolsForMessage($message)));

        self::assertContains(WebRead::LOOKUP_KEY, $keys);
        self::assertNotContains(WebScrap::LOOKUP_KEY, $keys);
    }

    public function testWebExtractRequiresWebResearchCapability(): void
    {
        [$message] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'tools' => [
                WebExtract::LOOKUP_KEY => true,
            ],
        ]);

        $enabled = $this->toolCollection([
            WebExtract::LOOKUP_KEY => new RuntimeFakeTool('web extract'),
        ]);

        self::assertContains(
            WebExtract::LOOKUP_KEY,
            array_keys(iterator_to_array($enabled->getToolsForMessage($message)))
        );

        [$notGranted] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'models' => [
                'web_research' => false,
            ],
            'tools' => [
                WebExtract::LOOKUP_KEY => true,
            ],
        ]);

        $disabled = $this->toolCollection([
            WebExtract::LOOKUP_KEY => new RuntimeFakeTool('web extract'),
        ]);

        self::assertNotContains(
            WebExtract::LOOKUP_KEY,
            array_keys(iterator_to_array($disabled->getToolsForMessage($notGranted)))
        );
    }

    public function testAdminDisabledToolIsNotExposedEvenWhenPlanAllowsIt(): void
    {
        [$message] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'tools' => [
                GoogleSearch::LOOKUP_KEY => true,
            ],
        ]);

        $collection = $this->toolCollection([
            GoogleSearch::LOOKUP_KEY => new RuntimeFakeTool('google', enabled: false),
        ]);

        $keys = array_keys(iterator_to_array($collection->getToolsForMessage($message)));

        self::assertNotContains(GoogleSearch::LOOKUP_KEY, $keys);
    }

    public function testEmbeddingSearchRequiresAFileInMessageThread(): void
    {
        [$message] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'tools' => [
                EmbeddingSearch::LOOKUP_KEY => true,
            ],
        ]);

        $collection = $this->toolCollection([
            EmbeddingSearch::LOOKUP_KEY => new RuntimeFakeTool('embedding'),
        ]);

        $withoutFile = array_keys(iterator_to_array($collection->getToolsForMessage($message)));
        $message->addFile($this->file('source.pdf'));
        $withFile = array_keys(iterator_to_array($collection->getToolsForMessage($message)));

        self::assertNotContains(EmbeddingSearch::LOOKUP_KEY, $withoutFile);
        self::assertContains(EmbeddingSearch::LOOKUP_KEY, $withFile);
    }

    public function testContextualToolsAreExposedOnlyWhenTheirContextExists(): void
    {
        [$message] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'tools' => [],
        ]);

        $collection = $this->toolCollection([
            WorkFolderContext::LOOKUP_KEY => new RuntimeFakeTool('folder'),
            EditorDocumentContext::LOOKUP_KEY => new RuntimeFakeTool('document'),
        ]);

        $withoutContext = array_keys(iterator_to_array($collection->getToolsForMessage($message)));

        $message->getConversation()->addMeta('work_folder_id', '019e83d8-bd16-7058-9b6b-127134288b4e');
        $message->getConversation()->addMeta('editor_document_id', '019e83d8-bd16-7058-9b6b-127134288b4f');
        $message->getConversation()->addMeta('editor_document_context_enabled', true);
        $withContext = array_keys(iterator_to_array($collection->getToolsForMessage($message)));

        $message->getConversation()->addMeta('editor_document_context_enabled', false);
        $documentDisabled = array_keys(iterator_to_array($collection->getToolsForMessage($message)));

        self::assertNotContains(WorkFolderContext::LOOKUP_KEY, $withoutContext);
        self::assertNotContains(EditorDocumentContext::LOOKUP_KEY, $withoutContext);
        self::assertContains(WorkFolderContext::LOOKUP_KEY, $withContext);
        self::assertContains(EditorDocumentContext::LOOKUP_KEY, $withContext);
        self::assertContains(WorkFolderContext::LOOKUP_KEY, $documentDisabled);
        self::assertNotContains(EditorDocumentContext::LOOKUP_KEY, $documentDisabled);
    }

    public function testKnowledgeBaseRequiresAssistantContext(): void
    {
        [$message, $workspace] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'tools' => [],
        ]);
        $user = $message->getConversation()->getUser();
        $assistant = new AssistantEntity(new Name('Knowledge assistant'));
        $assistantMessage = \Ai\Domain\Entities\MessageEntity::userMessage(
            $message->getConversation(),
            new Content('Ask the assistant'),
            $user,
            new Model('test-chat-model'),
            new CreditCount(0),
            assistant: $assistant
        );

        $collection = $this->toolCollection([
            KnowledgeBase::LOOKUP_KEY => new RuntimeFakeTool('knowledge'),
        ]);

        $withoutAssistant = array_keys(iterator_to_array($collection->getToolsForMessage($message)));
        $withAssistant = array_keys(iterator_to_array($collection->getToolsForMessage($assistantMessage)));

        self::assertSame($workspace, $assistantMessage->getConversation()->getWorkspace());
        self::assertNotContains(KnowledgeBase::LOOKUP_KEY, $withoutAssistant);
        self::assertContains(KnowledgeBase::LOOKUP_KEY, $withAssistant);
    }

    public function testGeneratePdfAndDocumentAreStandardPlanTools(): void
    {
        [$message] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'tools' => [
                GeneratePdf::LOOKUP_KEY => true,
                GenerateDocument::LOOKUP_KEY => true,
            ],
        ]);

        $collection = $this->toolCollection([
            GeneratePdf::LOOKUP_KEY => new RuntimeFakeTool('pdf'),
            GenerateDocument::LOOKUP_KEY => new RuntimeFakeTool('document'),
        ]);

        $keys = array_keys(iterator_to_array($collection->getToolsForMessage($message)));

        self::assertContains(GeneratePdf::LOOKUP_KEY, $keys);
        self::assertContains(GenerateDocument::LOOKUP_KEY, $keys);
    }

    public function testAssistantAllowedToolsRestrictsOptionalToolsButKeepsKnowledgeBase(): void
    {
        [$message] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'tools' => [GoogleSearch::LOOKUP_KEY => true],
        ]);
        $assistant = new AssistantEntity(new Name('Restricted assistant'));
        $assistant->setAllowedTools([]);
        $restricted = MessageEntity::userMessage(
            $message->getConversation(),
            new Content('Hello'),
            $message->getUser(),
            new Model('test-chat-model'),
            new CreditCount(0),
            assistant: $assistant
        );
        $collection = $this->toolCollection([
            GoogleSearch::LOOKUP_KEY => new RuntimeFakeTool('google'),
            KnowledgeBase::LOOKUP_KEY => new RuntimeFakeTool('knowledge'),
        ]);

        $keys = array_keys(iterator_to_array($collection->getToolsForMessage($restricted)));

        self::assertNotContains(GoogleSearch::LOOKUP_KEY, $keys);
        self::assertContains(KnowledgeBase::LOOKUP_KEY, $keys);
    }

    public function testTemporaryChatBlocksPersistentContextButKeepsAssistantKnowledge(): void
    {
        [$message] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'tools' => ['memory' => true],
        ]);
        $conversation = $message->getConversation();
        $conversation->setExpiresAt(new DateTimeImmutable('+1 hour'));
        $conversation->addMeta('work_folder_id', (string) new \Shared\Domain\ValueObjects\Id());
        $conversation->addMeta('editor_document_id', (string) new \Shared\Domain\ValueObjects\Id());
        $assistant = new AssistantEntity(new Name('Temporary assistant'));
        $temporary = MessageEntity::userMessage(
            $conversation,
            new Content('Hello'),
            $message->getUser(),
            new Model('test-chat-model'),
            new CreditCount(0),
            assistant: $assistant
        );
        $collection = $this->toolCollection([
            KeyFacts::LOOKUP_KEY => new RuntimeFakeTool('facts'),
            GetMemory::LOOKUP_KEY => new RuntimeFakeTool('memory'),
            ChatHistory::LOOKUP_KEY => new RuntimeFakeTool('history'),
            WorkFolderContext::LOOKUP_KEY => new RuntimeFakeTool('folder'),
            EditorDocumentContext::LOOKUP_KEY => new RuntimeFakeTool('editor'),
            KnowledgeBase::LOOKUP_KEY => new RuntimeFakeTool('knowledge'),
        ]);

        $keys = array_keys(iterator_to_array($collection->getToolsForMessage($temporary)));

        self::assertSame([KnowledgeBase::LOOKUP_KEY], $keys);
    }

    public function testEditorDocumentContextIsEmbeddedInSystemInstructions(): void
    {
        [$message] = $this->messageWithPlan([
            'chat' => ['is_enabled' => true],
            'tools' => [],
        ]);
        $message->getConversation()->addMeta('editor_document_id', '019e83d8-bd16-7058-9b6b-127134288b4e');
        $message->getConversation()->addMeta('editor_document_context_enabled', true);

        $collection = $this->toolCollection([
            EditorDocumentContext::LOOKUP_KEY => new RuntimeFakeTool('{"markdown":"Le document parle de souverainete numerique."}'),
            KeyFacts::LOOKUP_KEY => new RuntimeFakeTool('facts'),
        ]);

        $instructions = $collection->getSystemInstructionsForMessage($message);

        self::assertNotEmpty($instructions);
        self::assertStringContainsString('Linked editor document context', implode("\n", $instructions));
        self::assertStringContainsString('souverainete numerique', implode("\n", $instructions));
    }

    /**
     * @param array<string,mixed> $config
     * @return array{0:MessageEntity,1:WorkspaceEntity}
     */
    private function messageWithPlan(array $config): array
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->attachSubscription($workspace, new PlanConfig($config));

        $conversation = Fixtures::conversation($workspace, $user);
        $message = MessageEntity::userMessage(
            $conversation,
            new Content('Hello'),
            $user,
            new Model('test-chat-model'),
            new CreditCount(0)
        );

        return [$message, $workspace];
    }

    /**
     * @param array<string,ToolInterface> $tools
     */
    private function toolCollection(array $tools, ?ModelRegistry $registry = null): ToolCollection
    {
        $container = $this->createMock(ContainerInterface::class);
        $collection = new ToolCollection($container, $registry);

        foreach ($tools as $key => $tool) {
            $collection->add($key, $tool);
        }

        return $collection;
    }

    private function attachSubscription(
        WorkspaceEntity $workspace,
        PlanConfig $config
    ): void {
        $plan = $this->createMock(PlanSnapshotEntity::class);
        $plan->method('getConfig')->willReturn($config);

        $subscription = $this->createMock(SubscriptionEntity::class);
        $subscription->method('getPlan')->willReturn($plan);

        $property = new ReflectionProperty($workspace, 'subscription');
        $property->setAccessible(true);
        $property->setValue($workspace, $subscription);
    }

    private function file(string $name): FileEntity
    {
        return new FileEntity(
            new Storage('local'),
            new ObjectKey($name),
            new Url('https://example.test/' . $name),
            new Size(128)
        );
    }
}

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses
final class RuntimeFakeTool implements ToolInterface
{
    public function __construct(
        private string $name,
        private bool $enabled = true
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getDescription(): string
    {
        return $this->name;
    }

    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [],
        ];
    }

    public function call(
        \Ai\Domain\Entities\ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        \User\Domain\Entities\UserEntity $user,
        ?\Ai\Domain\Embedding\VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        return new CallResponse($this->name, new CreditCount(0));
    }

    public function getSystemInstructions(): ?string
    {
        return $this->name . ' instructions';
    }
}
