<?php

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Services\Context\LocalTime;
use Ai\Domain\Entities\MessageEntity;
use Assistant\Domain\Entities\AssistantEntity;
use Ai\Domain\ValueObjects\Model;
use IteratorAggregate;
use Locale;
use Override;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Symfony\Component\Intl\Languages;
use Throwable;
use Traversable;

/**
 * @implements IteratorAggregate<string,ToolInterface>
 */
class ToolCollection implements IteratorAggregate
{
    /** @var array<string,string|ToolInterface> */
    /** Tool calls executed in one model turn; the rest get a "skipped" result. */
    public const MAX_CALLS_PER_TURN = 5;

    /** Characters of a single tool result handed back to the model. */
    public const MAX_RESULT_CHARS = 60000;

    /**
     * What the chat does when it cannot do what is asked (16/11): asked to create a client folder with a
     * contact, it said nothing, read the agency's own production app through a connection for a minute and a
     * half, then forgot the request and answered in English.
     */
    public const LIMITS = 'WHAT YOU CANNOT DO: when the person asks you to create, change or delete something in this '
        . 'application (a folder, a project, a contact, a task, a process…) and neither your tools nor an Agent listed to you can do it, say so at once '
        . 'in one or two sentences: you cannot do it here, and how they can (on the page itself, or with an '
        . 'Agent opened to them'
        . '). If you hand the request to an Agent with call_agent, you ARE handling it: never say you cannot do it or that you cannot create a project or folder here. '
        . 'Do not look for a way round it. Never do it in another application through one of '
        . 'the workspace\'s connections unless the person named that application. Always answer in the language the person '
        . 'wrote in. '
        . 'HOW YOU SAY IT: write for someone who has never written code. Never mention an API, a route, an '
        . 'endpoint, a request, '
        . 'a payload, an identifier or a tool\'s name, unless the person is asking about programming: say what it '
        . 'changes for them. '
        . 'Cards and documents show themselves in the conversation: never say where they are (above, below), nor '
        . 'describe their buttons.';

    /**
     * Recette 12/12: asked « which documents does project X hold? » outside a project, the Chat
     * went reading one of the workspace's connections, then blamed the workspace's knowledge.
     */
    public const NO_PROJECT = 'PROJECTS: no project is attached to this conversation, so you cannot read any project\'s '
        . 'documents, tasks or memory here. If the person asks about the content of a project, do not search for it '
        . 'in the workspace\'s connections or knowledge: say in one sentence that this conversation is not in that project, '
        . 'and that they can ask from the project itself, or attach it here with « + » then « %s » under the message box.';

    private array $tools = [];

    /**
     * Tools contributed by a provider for the message being answered.
     *
     * find() is called from inside the streaming loop, which has no message
     * to hand it, so what getToolsForMessage() exposed is remembered here.
     * The order is what makes this safe: a model can only ask for a tool it
     * was offered, and it was offered from that same pass.
     *
     * @var array<string,ToolInterface>
     */
    private array $dynamic = [];

    /**
     * What getToolsForMessage() offered for the message being answered. A
     * model that names a tool it was never offered (one the plan, the
     * person or the assistant does not allow, or a write slipped in by a
     * document it read) gets « not available » (audit AX Brain 02/10, P1).
     * Null until a message was prepared, as for an interactive tool's answer.
     *
     * @var array<string,true>|null
     */
    private ?array $offered = null;

    /**
     * Providers registered with addProvider() (the 5.1 MCP connectors),
     * on top of those tagged in the service collection.
     *
     * @var array<int,string|DynamicToolProviderInterface>
     */
    private array $added = [];

    /**
     * A search page or a raw scrape could hand the model 130 KB in one
     * result; several of them in a round blew the context window.
     */
    public static function clip(string $content): string
    {
        if (mb_strlen($content) <= self::MAX_RESULT_CHARS) {
            return $content;
        }

        // AX BRAIN results are a structured evidence contract. Cutting their
        // JSON as text makes every citation invalid, despite a successful search.
        $result = json_decode($content, true);
        if (is_array($result) && ($result['status'] ?? null) === 'sources_found'
            && is_array($result['passages'] ?? null) && array_is_list($result['passages'])
            && is_array($result['citations'] ?? null) && array_is_list($result['citations'])) {
            foreach ($result['passages'] as &$passage) {
                if (is_array($passage) && is_string($passage['content'] ?? null)) {
                    $passage['content'] = mb_substr($passage['content'], 0, 4000);
                }
            }
            unset($passage);
            $result['truncated'] = true;
            while ($result['passages'] !== []) {
                $used = array_column($result['passages'], 'citation_id');
                $result['citations'] = array_values(array_filter($result['citations'],
                    static fn($citation): bool => is_array($citation) && in_array($citation['id'] ?? null, $used, true)));
                $encoded = json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if (is_string($encoded) && mb_strlen($encoded) <= self::MAX_RESULT_CHARS) {
                    return $encoded;
                }
                array_pop($result['passages']);
            }
            return '{"status":"abstain","reason":"KNOWLEDGE_RESULT_TOO_LARGE","passages":[],"citations":[]}';
        }

        return mb_substr($content, 0, self::MAX_RESULT_CHARS)
            . "\n[truncated: result exceeded " . self::MAX_RESULT_CHARS . " characters]";
    }

    public function __construct(
        private ContainerInterface $container,
        private ?ModelRegistry $registry = null,
        private ?ServiceCollectionInterface $providers = null,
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
     * Add a source of per-message tools, offered after the collection's own.
     *
     * @param string|DynamicToolProviderInterface $provider The provider or
     *  its class name
     * @return static $this
     */
    public function addProvider(string|DynamicToolProviderInterface $provider): static
    {
        $this->added[] = $provider;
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
        if ($this->offered !== null && !isset($this->offered[$key])) {
            return null;
        }

        if (isset($this->dynamic[$key])) {
            return $this->dynamic[$key];
        }

        if (!isset($this->tools[$key])) {
            return $this->findProvided($key);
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
    public function getToolsForMessage(MessageEntity $message, ?Model $model = null): Traversable
    {
        $this->offered = [];
        foreach ($this->toolsForMessage($message, $model) as $key => $tool) {
            $this->offered[$key] = true;
            yield $key => $tool;
        }
    }

    /** @return Traversable<string,ToolInterface> */
    private function toolsForMessage(MessageEntity $message, ?Model $model): Traversable
    {
        // Forget what the previous message was offered. A provided tool can
        // carry someone's own credential — a connected mailbox, say — so a
        // leftover entry would let find() hand message B a tool built for
        // message A's author. This collection outlives a single message in
        // any process that answers more than one.
        $this->dynamic = [];

        $conversation = $message->getConversation();
        $sub = $conversation->getWorkspace()->getSubscription();
        $user = $message->getOwner();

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
            ForgetMemory::LOOKUP_KEY,
            ChatHistory::LOOKUP_KEY,
            WorkFolderContext::LOOKUP_KEY,
            EditorDocumentContext::LOOKUP_KEY,
            EditorDocumentEdit::LOOKUP_KEY,
            MeetingTranscript::LOOKUP_KEY,
            SideDiscussionContext::LOOKUP_KEY,
            'search_workspace_knowledge',

            /**
             * Canvas documents are library items, and a temporary
             * conversation must not leave any behind.
             */
            CanvasCreate::LOOKUP_KEY,
            CanvasUpdate::LOOKUP_KEY,
            CanvasRead::LOOKUP_KEY,
        ];

        /**
         * The three Canvas tools are one capability to the plan and to the
         * user, so they share a single gate key rather than three.
         */
        $canvasToolKeys = [
            CanvasCreate::LOOKUP_KEY,
            CanvasUpdate::LOOKUP_KEY,
            CanvasRead::LOOKUP_KEY,
        ];

        /**
         * Same arrangement for generation: making an image, a video, a
         * voice-over or a transcript is one capability to the user -- "can
         * this chat make things" -- so one key answers for all of them. The
         * tools keep their own names, because that is what the model calls
         * and what every tool part already written says.
         */
        $mediaToolKeys = [
            GenerateImage::LOOKUP_KEY,
            GenerateVideo::LOOKUP_KEY,
            GenerateSpeech::LOOKUP_KEY,
            GenerateMusic::LOOKUP_KEY,
            Transcribe::LOOKUP_KEY,
            PickVoice::LOOKUP_KEY,
        ];

        foreach ($this as $key => $tool) {
            if (!$tool->isEnabled()) {
                continue;
            }

            if ($tool instanceof MessageContextToolInterface) {
                if (!$tool->isAvailableForModel($message, $model ?? $message->getModel())) {
                    continue;
                }
            } elseif ($tool instanceof MessageAvailabilityToolInterface && !$tool->isAvailableFor($message)) {
                continue;
            }

            if ($isTemporary && in_array($key, $contextToolKeys, true)) {
                continue;
            }

            // A meeting's chat works from its report and transcript: a search of the
            // workspace finding nothing would replace the whole answer with the abstention.
            if ($key === 'search_workspace_knowledge' && is_string($conversation->getMeta(MeetingTranscript::META))) {
                continue;
            }

            if (
                $allowedTools !== null
                && $key !== KnowledgeBase::LOOKUP_KEY
                && !in_array($key, $allowedTools, true)
            ) {
                continue;
            }

            // Crawls and monitors are ingestion operations, not answers: from
            // plain chat a crawl billed up to 100 credits and persisted no
            // job, a monitor was created with no quota. Only an assistant
            // whose configuration names them may offer them.
            if ($allowedTools === null && in_array($key, $this->operationalToolKeys(), true)) {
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

            // Un Agent choisi pour ce message fait le livrable : sans cette
            // coupure, le modèle du chat le générait lui-même (vu le 22/09).
            if (in_array($key, [GenerateDocument::LOOKUP_KEY, CanvasCreate::LOOKUP_KEY], true)
                && !empty($message->getMeta('agent_request')['agent_id'])) {
                continue;
            }

            // A studio's brainstorm writes the text its form will take (« Use this text »): put in a file, the form
            // received only the sentence that announces the file (recette 13/12).
            if (in_array($key, [...$canvasToolKeys, GenerateDocument::LOOKUP_KEY], true)
                && in_array($message->getConversation()->getMeta('brainstorm_module'), ['imagine', 'video', 'composer'], true)) {
                continue;
            }

            if ($key === EmbeddingSearch::LOOKUP_KEY && !$this->hasFiles($message)) {
                // If the message has no files, don't use the embedding search tool
                continue;
            }

            if (in_array($key, $mediaToolKeys, true)) {
                if (
                    isset($config->tools['generate_media'])
                    && $config->tools['generate_media']
                    && !in_array('generate_media', $disabledTools)
                    && !isset($yielded[$key])
                ) {
                    $yielded[$key] = true;
                    yield $key => $tool;
                }

                continue;
            }

            if (in_array($key, $canvasToolKeys, true)) {
                if (
                    isset($config->tools['canvas'])
                    && $config->tools['canvas']
                    && !in_array('canvas', $disabledTools)
                    && !isset($yielded[$key])
                ) {
                    $yielded[$key] = true;
                    yield $key => $tool;
                }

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

            // Offered wherever the clarifying questions are: the same plan
            // right, the same kind of card (linked conversations, 16/12).
            if (
                $key === ProposeConversation::LOOKUP_KEY
                && isset($yielded[AskQuestions::LOOKUP_KEY])
                && !isset($yielded[$key])
            ) {
                $yielded[$key] = true;
                yield $key => $tool;
            }

            if ($key === KeyFacts::LOOKUP_KEY && !isset($yielded[$key])) {
                // Key facts is always enabled internally
                $yielded[$key] = true;
                yield $key => $tool;
            }

            if (
                in_array($key, [
                    GetMemory::LOOKUP_KEY,
                    SaveMemory::LOOKUP_KEY,
                    ForgetMemory::LOOKUP_KEY,
                ])
                && $user->getPreferences()->memories
                && isset($config->tools['memory'])
                && $config->tools['memory']
                && !in_array('memory', $disabledTools)
                && !isset($yielded[$key])
            ) {
                $yielded[$key] = true;
                yield $key => $tool;
            }

            // L'historique a desormais son propre droit de forfait. PlanConfig
            // le fait retomber sur `memory` pour les forfaits anterieurs, donc
            // rien ne disparait ici pour un client existant.
            if (
                $key === ChatHistory::LOOKUP_KEY
                && $user->getPreferences()->history
                && isset($config->tools['chat_history'])
                && $config->tools['chat_history']
                && !in_array('chat_history', $disabledTools)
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
                in_array($key, [EditorDocumentContext::LOOKUP_KEY, EditorDocumentEdit::LOOKUP_KEY], true)
                && $this->hasEditorDocumentContext($message)
                && !isset($yielded[$key])
            ) {
                $yielded[$key] = true;
                yield $key => $tool;
            }

            if (
                $key === MeetingTranscript::LOOKUP_KEY
                && $this->hasEditorDocumentContext($message)
                && is_string($message->getConversation()->getMeta(MeetingTranscript::META))
                && !isset($yielded[$key])
            ) {
                $yielded[$key] = true;
                yield $key => $tool;
            }

            if (
                $key === SideDiscussionContext::LOOKUP_KEY
                && $this->hasSideDiscussionContext($message)
                && !isset($yielded[$key])
            ) {
                $yielded[$key] = true;
                yield $key => $tool;
            }

        }

        yield from $this->providedTools($message, $yielded);
    }

    /**
     * Tools contributed by providers, after the built-in ones.
     *
     * A provider that fails is skipped rather than allowed to take the whole
     * answer down: an unreachable external catalogue must cost the reader the
     * tools it offers, nothing more.
     *
     * @param array<string,true> $yielded
     * @return Traversable<string,ToolInterface>
     */
    private function providedTools(MessageEntity $message, array $yielded): Traversable
    {
        // Resolving a provider can itself fail — a misconfigured option, a
        // dependency that will not construct — and that happens on the very
        // line that advances this loop. Wrapping only toolsFor() would leave
        // that failure to take the whole answer down.
        try {
            $providers = iterator_to_array($this->toolProviders(), false);
        } catch (Throwable) {
            return;
        }

        foreach ($providers as $provider) {
            try {
                $tools = $provider->getToolsForMessage($message);
            } catch (Throwable) {
                continue;
            }

            foreach ($tools as $key => $tool) {
                if (isset($yielded[$key]) || !($tool instanceof ToolInterface)) {
                    continue;
                }

                $yielded[$key] = true;
                $this->dynamic[$key] = $tool;
                yield $key => $tool;
            }
        }
    }

    /**
     * A key no message offered: a turn parked on a provided tool (an approval
     * card) and resumed in a later request. The owning provider rebuilds it.
     */
    private function findProvided(string $key): ?ToolInterface
    {
        try {
            $providers = iterator_to_array($this->toolProviders(), false);
        } catch (Throwable) {
            return null;
        }

        foreach ($providers as $provider) {
            try {
                // Prefixes overlap (the 5.1 mcp_ claims our mcp__ keys
                // too), so a provider that owns the key but has no such
                // tool hands over to the next.
                $tool = $provider->owns($key) ? $provider->find($key) : null;
                if ($tool !== null) {
                    return $tool;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    /** @return iterable<DynamicToolProviderInterface> */
    private function toolProviders(): iterable
    {
        foreach ($this->added as $i => $provider) {
            if (is_string($provider)) {
                $provider = $this->added[$i] = $this->container->get($provider);
            }

            if ($provider instanceof DynamicToolProviderInterface) {
                yield $provider;
            }
        }

        if ($this->providers === null) {
            return;
        }

        try {
            $tagged = $this->providers->ofType(DynamicToolProviderInterface::class);
        } catch (Throwable) {
            return;
        }

        yield from $tagged;
    }

    /**
     * @return string[]
     * @throws NotFoundExceptionInterface
     * @throws ContainerExceptionInterface
     */
    public function getSystemInstructionsForMessage(MessageEntity $message, ?Model $model = null): array
    {
        return $this->splitSystemInstructionsForMessage($message, $model)?->all() ?? [];
    }

    /**
     * Splits tool instructions into a cache-stable static prefix and volatile
     * per-turn dynamic context.
     *
     * Returns `?SystemContextSplit` (always non-null on a real instance) so
     * PHPUnit mocks that only stub `getSystemInstructionsForMessage()` return
     * `null` and fall back gracefully in MessageServices.
     *
     * @throws NotFoundExceptionInterface
     * @throws ContainerExceptionInterface
     */
    public function splitSystemInstructionsForMessage(
        MessageEntity $message,
        ?Model $model = null,
    ): ?SystemContextSplit {
        $static = [];
        $dynamic = [LocalTime::sentence($message)];
        $seen = [];

        foreach ($this->getToolsForMessage($message, $model) as $key => $tool) {
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $split = $this->splitInstructionForMessage($key, $tool, $message, $model ?? $message->getModel());
            foreach ($split->staticInstructions as $block) {
                if (trim($block) !== '') {
                    $static[] = $block;
                }
            }
            foreach ($split->dynamicTurnContext as $block) {
                if (trim($block) !== '') {
                    $dynamic[] = $block;
                }
            }
        }

        try {
            $providers = iterator_to_array($this->toolProviders(), false);
        } catch (Throwable) {
            $providers = [];
        }

        foreach ($providers as $provider) {
            if ($provider instanceof SplitToolInstructionsProviderInterface) {
                try {
                    $split = $provider->splitInstructionsFor($message);
                } catch (Throwable) {
                    continue;
                }

                foreach ($split->staticInstructions as $block) {
                    if (trim($block) !== '') {
                        $static[] = $block;
                    }
                }
                foreach ($split->dynamicTurnContext as $block) {
                    if (trim($block) !== '') {
                        $dynamic[] = $block;
                    }
                }
                continue;
            }

            if (!($provider instanceof ToolInstructionsProviderInterface)) {
                continue;
            }

            try {
                $instruction = $provider->instructionsFor($message);
            } catch (Throwable) {
                continue;
            }

            if ($instruction !== null && trim($instruction) !== '') {
                $static[] = $instruction;
            }
        }

        $citations = $this->buildCitationInstruction(array_keys($seen));

        if ($citations) {
            $static[] = $citations;
        }

        // Only a model with tools wanders off looking for a way: without any, it can but answer.
        if ($seen !== []) {
            $static[] = self::LIMITS;
            $userLang = $this->resolveUserLanguageName($message);
            if ($userLang !== null) {
                $static[] = "DEFAULT LANGUAGE: The person's selected interface language is {$userLang}. "
                    . "Always write every reply, brief introduction before a tool call, and follow-up explanation in {$userLang} "
                    . "(unless the person explicitly writes in a different language) — never slip into English because tool schemas or tool JSON are in English.";
            }
            if (!$this->hasWorkFolderContext($message) && !$message->getConversation()->isTemporary()) {
                $static[] = sprintf(self::NO_PROJECT, function_exists('__') ? __('Work context') : 'Work context');
            }
        }

        return new SystemContextSplit($static, $dynamic);
    }

    private function resolveUserLanguageName(MessageEntity $message): ?string
    {
        $code = $message->getUser()?->getLanguage()?->value
            ?? $message->getConversation()->getUser()->getLanguage()->value;
        if (!is_string($code) || $code === '') {
            return null;
        }
        $primary = Locale::getPrimaryLanguage($code);
        if (!$primary || !Languages::exists($primary)) {
            return null;
        }

        return Languages::getName($primary, 'en');
    }

    private function splitInstructionForMessage(
        string $key,
        ToolInterface $tool,
        MessageEntity $message,
        Model $model,
    ): SystemContextSplit {
        if (
            $key === WorkFolderContext::LOOKUP_KEY
            && $this->hasWorkFolderContext($message)
        ) {
            return $this->splitWorkFolderContextInstruction($message, $tool, $model);
        }

        if ($key === GetMemory::LOOKUP_KEY) {
            return $this->splitMemoryContextInstruction($message, $tool);
        }

        if (
            $key === EditorDocumentContext::LOOKUP_KEY
            && $this->hasEditorDocumentContext($message)
        ) {
            return $this->splitEditorDocumentContextInstruction($message, $tool, $model);
        }

        if (
            $key === SideDiscussionContext::LOOKUP_KEY
            && $this->hasSideDiscussionContext($message)
        ) {
            $block = $this->buildSideDiscussionContextInstruction($message, $tool);
            return new SystemContextSplit($block !== null ? [$block] : []);
        }

        $instruction = $tool->getSystemInstructions($message);

        return new SystemContextSplit($instruction !== null ? [$instruction] : []);
    }

    /**
     * Tools that hand the model a URL it is expected to credit.
     *
     * @var list<string>
     */
    private const URL_BEARING_TOOLS = [
        WebSearch::LOOKUP_KEY,
        GoogleSearch::LOOKUP_KEY,
        WebRead::LOOKUP_KEY,
        WebExtract::LOOKUP_KEY,
        WebScrap::LOOKUP_KEY,
        SiteMap::LOOKUP_KEY,
        SiteCrawl::LOOKUP_KEY,
        Youtube::LOOKUP_KEY,
        'search_workspace_knowledge',
    ];

    /**
     * How to cite, stated once rather than per tool.
     *
     * Until this existed the only guidance was « cite the returned sources »,
     * with no format. Models complied by writing the source *name* — « [^1]:
     * Technology.org (18 juillet 2026) - Bilan critique » — so the answer ended
     * with a list of plain sentences and the reader had nothing to click. The
     * URLs were right there in the tool results; nothing ever asked for them.
     *
     * @param list<string> $exposedKeys
     */
    private function buildCitationInstruction(array $exposedKeys): ?string
    {
        $hasUrlTool = array_intersect($exposedKeys, self::URL_BEARING_TOOLS) !== [];

        if (!$hasUrlTool) {
            return null;
        }

        return 'CITING SOURCES: the interface already shows the reader every '
            . 'page you opened, as a clickable list under your answer. Do not '
            . 'write a bibliography, a "Sources:" section, or footnote '
            . 'definitions of your own — a list of titles without links is '
            . 'useless to the reader, and it duplicates what is already there. '
            . 'To attribute a specific statement inline, use the citation id '
            . 'given in the tool result, exactly as it appears, in square '
            . 'brackets at the end of the sentence: [S1]. One id per bracket, '
            . 'and only ids that appeared in a tool result. If you have no id '
            . 'for a statement, write it without a marker rather than inventing '
            . 'one.';
    }

    /** @param array<string,mixed> $params */
    private static function callWithModel(
        ToolInterface $tool,
        MessageEntity $message,
        Model $model,
        array $params,
    ): CallResponse {
        return $tool instanceof MessageContextToolInterface
            ? $tool->callForMessage($message, $model, $message->getAssistant(), $params)
            : $tool->call(
                $message->getConversation(),
                $message->getConversation()->getWorkspace(),
                $message->getUser() ?? $message->getConversation()->getUser(),
                $message->getAssistant(),
                $params,
            );
    }

    private function splitWorkFolderContextInstruction(
        MessageEntity $message,
        ToolInterface $tool,
        Model $model,
    ): SystemContextSplit {
        // With the message: « Style du projet » rides on it (lot 8 of « Projets »).
        $base = $tool->getSystemInstructions($message);
        $static = $base !== null && trim($base) !== '' ? [$base] : [];

        try {
            $response = self::callWithModel(
                $tool,
                $message,
                $model,
                [
                    'query' => $message->getContent()->value,
                    'top_n' => 8,
                ],
            );
        } catch (Throwable) {
            return new SystemContextSplit($static);
        }

        $context = trim($response->content);
        if ($context === '' || str_contains($context, '"error"')) {
            return new SystemContextSplit($static);
        }

        $dynamicBlock = implode("\n\n", [
            'A work folder is currently selected in Avatawork. Use the private work folder context below as the primary source for project, dossier, or attached-client questions.',
            'Do not reproduce this private context block verbatim. If the folder data is incomplete, say what is missing instead of inventing facts.',
            "Selected work folder context:\n" . $context,
        ]);

        return new SystemContextSplit($static, [$dynamicBlock]);
    }

    /**
     * Injecte ce que l'on sait deja de l'utilisateur, sans dependre de la
     * decision du modele d'appeler l'outil.
     *
     * Pour preserver le Prompt Caching :
     * - en strategie `verbatim` (<= seuil, liste complete stable) : le bloc va
     *   dans le prefixe statique (mis en cache entre tous les tours).
     * - au-dela (rappel semantique/lexical par message) : les regles de base
     *   et l'index statique (si present) restent dans le prefixe statique, et
     *   le rappel lie au message courant part en contexte dynamique de tour.
     */
    private function splitMemoryContextInstruction(
        MessageEntity $message,
        ToolInterface $tool
    ): SystemContextSplit {
        $base = $tool->getSystemInstructions();
        $guidance = 'Use the memory below naturally, as someone who remembers would. '
            . 'Never announce that you are reading a memory, and never '
            . 'list these facts back unless asked.'
            . "\n\n"
            . 'If the user states something that contradicts a memory below, '
            . 'call ' . SaveMemory::LOOKUP_KEY . ' with the new fact and '
            . 'the id of the outdated one in "replaces".';

        $static = $base !== null && trim($base) !== '' ? [$base] : [];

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
            return new SystemContextSplit($static);
        }

        $context = trim($response->content);
        if ($context === '' || str_contains($context, '"error"')) {
            return new SystemContextSplit($static);
        }

        // Rien a injecter : inutile d'alourdir le prompt d'un bloc vide.
        if (str_contains($context, '"memories": []')) {
            return new SystemContextSplit($static);
        }

        $isVerbatim = str_contains($context, '"strategy": "verbatim"')
            || str_contains($context, '"strategy":"verbatim"');

        if ($isVerbatim) {
            $static[] = $guidance . "\n\n" . $context;
            return new SystemContextSplit($static);
        }

        $static[] = $guidance;
        if ($tool instanceof GetMemory) {
            try {
                $index = $tool->staticIndexFor(
                    $message->getUser() ?? $message->getConversation()->getUser(),
                    $message->getConversation()->getWorkspace(),
                );
                if ($index !== null && trim($index) !== '') {
                    $static[] = $index;
                }
            } catch (Throwable) {
                // Static index is optional; dynamic recall below still runs.
            }
        }

        return new SystemContextSplit($static, [$context]);
    }

    /**
     * Puts the source conversation in front of the model without waiting for it
     * to call the tool.
     *
     * A side discussion is opened on a selected passage: the user expects the
     * assistant to already know what was being discussed, not to ask.
     */
    private function buildSideDiscussionContextInstruction(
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
                [],
            );
        } catch (Throwable) {
            return $base;
        }

        $context = trim($response->content);
        if ($context === '' || str_contains($context, '"error"')) {
            return $base;
        }

        return implode("

", array_filter([
            $base,
            'Recent messages of the conversation this side discussion was started from:',
            $context,
        ]));
    }

    private function splitEditorDocumentContextInstruction(
        MessageEntity $message,
        ToolInterface $tool,
        Model $model,
    ): SystemContextSplit {
        $base = $tool->getSystemInstructions();
        $static = $base !== null && trim($base) !== '' ? [$base] : [];

        try {
            $response = self::callWithModel(
                $tool,
                $message,
                $model,
                [
                    'query' => $message->getContent()->value,
                ],
            );
        } catch (Throwable) {
            return new SystemContextSplit($static);
        }

        $context = trim($response->content);
        if ($context === '' || str_contains($context, '"error"')) {
            return new SystemContextSplit($static);
        }

        $dynamicBlock = implode("\n\n", [
            'An Avatawork editor document is open next to this conversation. Use the private editor document context below as the primary source when the user asks about the document, asks to summarize it, rewrite it, continue it, translate it, critique it, compare it, or reuse it.',
            'Do not reproduce this private context block verbatim. ' . EditorDocumentContext::EDITING,
            "Linked editor document context:\n" . $this->truncateContext($context),
        ]);

        return new SystemContextSplit($static, [$dynamicBlock]);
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
            EditorDocumentEdit::LOOKUP_KEY,
            MeetingTranscript::LOOKUP_KEY,
            SideDiscussionContext::LOOKUP_KEY,
        ];
    }

    /**
     * Tools that start or manage an ingestion operation rather than answer
     * a question. Offered only to an assistant that lists them explicitly.
     *
     * @return array<int,string>
     */
    private function operationalToolKeys(): array
    {
        return [
            SiteCrawl::LOOKUP_KEY,
            WebMonitor::LOOKUP_KEY,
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

    /**
     * A side discussion carries the conversation it branched from, so the
     * assistant can read that thread instead of answering from the quoted
     * fragment alone.
     */
    private function hasSideDiscussionContext(MessageEntity $message): bool
    {
        $sourceId = $message->getConversation()->getMeta('brainstorm_context_id');

        return is_string($sourceId) && trim($sourceId) !== '';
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
                // A community assistant published by another workspace drives
                // the system prompt of this conversation. Never let a foreign
                // prompt reach tools that write to this user's memory or spend
                // this workspace's credits; its own knowledge base is exempt
                // and stays available (see getToolsForMessage).
                if ($this->isForeignAssistant($assistant, $message)) {
                    return [];
                }

                $allowed = $assistant->getAllowedTools();
                if ($allowed === null) {
                    return null;
                }

                // Assistants persisted before capabilities stored direct tool
                // keys. New configuration stores logical capabilities. Accept
                // both forms during the migration, then always compare keys.
                $keys = (new CapabilityRegistry())->toolKeysFor($allowed) ?? [];
                foreach ($allowed as $key) {
                    if (is_string($key) && trim($key) !== '') {
                        $keys[trim($key)] = trim($key);
                    }
                }

                return array_values($keys);
            }

            if ($current->getParent() === null) {
                return null;
            }

            $current = $current->getParent();
        }
    }

    /**
     * Whether the assistant belongs to a workspace other than the one holding
     * the conversation. Platform assistants have no workspace and are trusted.
     */
    private function isForeignAssistant(
        AssistantEntity $assistant,
        MessageEntity $message,
    ): bool {
        $owner = $assistant->getWorkspace();

        return $owner !== null
            && !$owner->getId()->equals(
                $message->getConversation()->getWorkspace()->getId()
            );
    }
}
