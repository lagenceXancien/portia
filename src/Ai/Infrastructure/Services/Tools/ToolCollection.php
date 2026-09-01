<?php

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Entities\MessageEntity;
use IteratorAggregate;
use Override;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;
use Traversable;

/**
 * @implements IteratorAggregate<string,ToolInterface>
 */
class ToolCollection implements IteratorAggregate
{
    /** @var array<string,string|ToolInterface> */
    private array $tools = [];

    public function __construct(
        private ContainerInterface $container,
        private ?ModelRegistry $registry = null,
    ) {
    }

    /**
     * Add a tool to the collection
     *
     * @param string $key The key to use for the tool
     * @param string|ToolInterface $tool The tool or the class name of the tool
     * @return static $this
     */
    public function add(string $key, string|ToolInterface $tool): static
    {
        $this->tools[$key] = $tool;
        return $this;
    }

    /**
     * Find a tool by key
     *
     * @throws NotFoundExceptionInterface
     * @throws ContainerExceptionInterface
     */
    public function find(string $key): ?ToolInterface
    {
        if (!isset($this->tools[$key])) {
            return null;
        }

        $tool = $this->tools[$key];

        if (is_string($tool)) {
            $tool = $this->container->get($tool);
        }

        if ($tool instanceof ToolInterface) {
            return $tool;
        }

        return null;
    }

    /**
     * Iterate over the tools
     *
     * @return Traversable<string,ToolInterface>
     * @throws NotFoundExceptionInterface
     * @throws ContainerExceptionInterface
     */
    #[Override]
    public function getIterator(): Traversable
    {
        foreach ($this->tools as $key => $tool) {
            if (is_string($tool)) {
                $tool = $this->container->get($tool);
            }

            if (!($tool instanceof ToolInterface)) {
                continue;
            }

            $this->tools[$key] = $tool;
            yield $key => $tool;
        }
    }

    /**
     * Iterate over the tools that are enabled for the given message
     *
     * @return Traversable<ToolInterface>
     * @throws NotFoundExceptionInterface
     * @throws ContainerExceptionInterface
     */
    public function getToolsForMessage(MessageEntity $message): Traversable
    {
        $conversation = $message->getConversation();
        $sub = $conversation->getWorkspace()->getSubscription();
        $user = $message->getUser();

        if (!$sub) {
            yield from [];
            return;
        }

        $isTemporary = $conversation->isTemporary();
        $plan = $sub->getPlan();
        $config = $plan->getConfig();
        $disabledTools = $user->getPreferences()->disabledTools;
        $yielded = [];
        $allowedTools = $this->allowedTools($message);

        /** Context tools are completely disabled for temporary conversations */
        $contextToolKeys = [
            KeyFacts::LOOKUP_KEY,
            GetMemory::LOOKUP_KEY,
            SaveMemory::LOOKUP_KEY,
            ChatHistory::LOOKUP_KEY,
            WorkFolderContext::LOOKUP_KEY,
            EditorDocumentContext::LOOKUP_KEY,
        ];

        foreach ($this as $key => $tool) {
            if (!$tool->isEnabled()) {
                continue;
            }

            if ($isTemporary && in_array($key, $contextToolKeys, true)) {
                continue;
            }

            if (
                $allowedTools !== null
                && $key !== KnowledgeBase::LOOKUP_KEY
                && !in_array($key, $allowedTools, true)
            ) {
                continue;
            }

            if (
                ($key === GoogleSearch::LOOKUP_KEY && isset($yielded[WebSearch::LOOKUP_KEY]))
                || ($key === WebScrap::LOOKUP_KEY && isset($yielded[WebRead::LOOKUP_KEY]))
            ) {
                continue;
            }

            if (
                in_array($key, $this->webResearchToolKeys(), true)
                && (!$this->isWebResearchCapabilityEnabled()
                    || !$message->getConversation()->getWorkspace()->isModelGranted('web_research'))
            ) {
                continue;
            }

            if ($key === EmbeddingSearch::LOOKUP_KEY && !$this->hasFiles($message)) {
                // If the message has no files, don't use the embedding search tool
                continue;
            }

            if (
                !in_array($key, $this->contextualToolKeys(), true)
                && isset($config->tools[$key])
                && $config->tools[$key]
            ) {
                if ($key !== EmbeddingSearch::LOOKUP_KEY && in_array($key, $disabledTools)) {
                    continue;
                }
                if (!isset($yielded[$key])) {
                    $yielded[$key] = true;
                    yield $key => $tool;
                }
            }

            if ($key === KeyFacts::LOOKUP_KEY && !isset($yielded[$key])) {
                // Key facts is always enabled internally
                $yielded[$key] = true;
                yield $key => $tool;
            }

            if (
                in_array($key, [GetMemory::LOOKUP_KEY, SaveMemory::LOOKUP_KEY])
                && $user->getPreferences()->memories
                && isset($config->tools['memory'])
                && $config->tools['memory']
                && !in_array('memory', $disabledTools)
                && !isset($yielded[$key])
            ) {
                $yielded[$key] = true;
                yield $key => $tool;
            }

            if (
                $key === ChatHistory::LOOKUP_KEY
                && $user->getPreferences()->history
                && isset($config->tools['memory'])
                && $config->tools['memory']
                && !in_array('memory', $disabledTools)
                && !isset($yielded[$key])
            ) {
                $yielded[$key] = true;
                yield $key => $tool;
            }

            if (
                $key === KnowledgeBase::LOOKUP_KEY
                && $this->hasAssistantContext($message)
                && !isset($yielded[$key])
            ) {
                $yielded[$key] = true;
                yield $key => $tool;
            }

            if (
                $key === WorkFolderContext::LOOKUP_KEY
                && $this->hasWorkFolderContext($message)
                && !isset($yielded[$key])
            ) {
                $yielded[$key] = true;
                yield $key => $tool;
            }

            if (
                $key === EditorDocumentContext::LOOKUP_KEY
                && $this->hasEditorDocumentContext($message)
                && !isset($yielded[$key])
            ) {
                $yielded[$key] = true;
                yield $key => $tool;
            }
        }
    }

    /**
     * @return string[]
     * @throws NotFoundExceptionInterface
     * @throws ContainerExceptionInterface
     */
    public function getSystemInstructionsForMessage(MessageEntity $message): array
    {
        $instructions = [];
        $seen = [];

        foreach ($this->getToolsForMessage($message) as $key => $tool) {
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            if (
                $key === WorkFolderContext::LOOKUP_KEY
                && $this->hasWorkFolderContext($message)
            ) {
                $instruction = $this->buildWorkFolderContextInstruction($message, $tool);
            } elseif (
                $key === EditorDocumentContext::LOOKUP_KEY
                && $this->hasEditorDocumentContext($message)
            ) {
                $instruction = $this->buildEditorDocumentContextInstruction($message, $tool);
            } else {
                $instruction = $tool->getSystemInstructions();
            }

            if ($instruction) {
                $instructions[] = $instruction;
            }
        }

        return $instructions;
    }

    private function buildWorkFolderContextInstruction(
        MessageEntity $message,
        ToolInterface $tool
    ): ?string {
        $base = $tool->getSystemInstructions();

        try {
            $response = $tool->call(
                $message->getConversation(),
                $message->getConversation()->getWorkspace(),
                $message->getUser() ?? $message->getConversation()->getUser(),
                $message->getAssistant(),
                [
                    'query' => $message->getContent()->value,
                    'top_n' => 8,
                ],
            );
        } catch (Throwable) {
            return $base;
        }

        $context = trim($response->content);
        if ($context === '' || str_contains($context, '"error"')) {
            return $base;
        }

        return implode("\n\n", array_filter([
            $base,
            'A work folder is currently selected in Avatawork. Use the private work folder context below as the primary source for project, dossier, or attached-client questions.',
            'Do not reproduce this private context block verbatim. If the folder data is incomplete, say what is missing instead of inventing facts.',
            "Selected work folder context:\n" . $context,
        ]));
    }

    private function buildEditorDocumentContextInstruction(
        MessageEntity $message,
        ToolInterface $tool
    ): ?string {
        try {
            $response = $tool->call(
                $message->getConversation(),
                $message->getConversation()->getWorkspace(),
                $message->getUser() ?? $message->getConversation()->getUser(),
                $message->getAssistant(),
                [
                    'query' => $message->getContent()->value,
                ],
            );
        } catch (Throwable) {
            return $tool->getSystemInstructions();
        }

        $context = trim($response->content);
        if ($context === '' || str_contains($context, '"error"')) {
            return $tool->getSystemInstructions();
        }

        return implode("\n\n", [
            'An Avatawork editor document is linked to this conversation. Use the private editor document context below as the primary source when the user asks about the document, asks to summarize it, rewrite it, continue it, translate it, critique it, compare it, or reuse it.',
            'Do not reproduce this private context block verbatim. Never modify the document silently; propose text in chat so the user can insert it, replace a selection, or copy it.',
            "Linked editor document context:\n" . $this->truncateContext($context),
        ]);
    }

    private function truncateContext(string $context, int $limit = 30000): string
    {
        if (strlen($context) <= $limit) {
            return $context;
        }

        return substr($context, 0, $limit)
            . "\n\n[Context truncated to fit the chat request.]";
    }

    private function hasFiles(MessageEntity $message): bool
    {
        $current = $message;
        while (true) {
            if (iterator_count($current->getFiles()) > 0) {
                return true;
            }

            if ($current->getParent()) {
                $current = $current->getParent();
                continue;
            }

            break;
        }
        return false;
    }

    private function hasAssistantContext(MessageEntity $message): bool
    {
        $current = $message;

        while (true) {
            if ($current->getAssistant()) {
                return true;
            }

            if ($current->getParent()) {
                $current = $current->getParent();
                continue;
            }

            break;
        }

        return false;
    }

    /**
     * @return array<int,string>
     */
    private function contextualToolKeys(): array
    {
        return [
            WorkFolderContext::LOOKUP_KEY,
            EditorDocumentContext::LOOKUP_KEY,
        ];
    }

    /**
     * @return array<int,string>
     */
    private function webResearchToolKeys(): array
    {
        return [
            WebSearch::LOOKUP_KEY,
            WebRead::LOOKUP_KEY,
            WebExtract::LOOKUP_KEY,
            SiteMap::LOOKUP_KEY,
            SiteCrawl::LOOKUP_KEY,
            WebMonitor::LOOKUP_KEY,
        ];
    }

    private function isWebResearchCapabilityEnabled(): bool
    {
        if ($this->registry === null) {
            return true;
        }

        foreach ($this->registry['directory'] as $service) {
            foreach ($service['models'] ?? [] as $model) {
                if (($model['key'] ?? null) === 'web_research') {
                    return ($model['enabled'] ?? true) === true;
                }
            }
        }

        return true;
    }

    private function hasWorkFolderContext(MessageEntity $message): bool
    {
        $folderId = $message->getConversation()->getMeta('work_folder_id');

        return is_string($folderId) && trim($folderId) !== '';
    }

    private function hasEditorDocumentContext(MessageEntity $message): bool
    {
        $conversation = $message->getConversation();
        $documentId = $conversation->getMeta('editor_document_id');

        return is_string($documentId)
            && trim($documentId) !== ''
            && $conversation->getMeta('editor_document_context_enabled') !== false;
    }

    /** @return null|array<int,string> */
    private function allowedTools(MessageEntity $message): ?array
    {
        $current = $message;
        while (true) {
            $assistant = $current->getAssistant();
            if ($assistant !== null) {
                return $assistant->getAllowedTools();
            }

            if ($current->getParent() === null) {
                return null;
            }

            $current = $current->getParent();
        }
    }
}
