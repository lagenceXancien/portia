<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Infrastructure\Anthropic\Profile;
use Ai\Domain\ValueObjects\Model;
use Rag\Application\Security\ApprovedKnowledgeModelPolicy;

/**
 * What an Agent may open and change inside Portia (trou n°10, Yves 21/10), set by the admin on the
 * Agent's sheet: five domains, each closed, read only, open, or open with an approval before any change.
 * Applications connected through Composio or MCP keep their own per-action rules and are not covered.
 * An Agent without a setting keeps everything open, as before.
 */
final class PortiaAccess
{
    public const DOMAINS = ['folders', 'pages', 'library', 'documents', 'media'];
    public const NONE = 'none';
    public const READ = 'read';
    public const WRITE = 'write';
    public const ASK = 'ask';
    private const LEVELS = [self::NONE, self::READ, self::WRITE, self::ASK];

    /** The media tools that only read: the catalogue, the work's own timeline and records, estimates. */
    private const MEDIA_READS = [
        MissionMedia::MODELS, MissionMedia::READ_TIMELINE, MissionMedia::WORK,
        MissionMedia::TIER, MissionMedia::ESTIMATE,
    ];

    /** @var array<string,string> */
    private array $levels;
    private bool $workspaceSearch;
    /** The documents are closed by the model, not by the sheet: the person must know what to change. */
    public readonly bool $modelRefused;

    /**
     * @param array<string,mixed>|null $settings an Agent's sheet
     * @param array<string,mixed>|null $configuration the configuration copied onto a work: its own sheet, with
     *     the documents closed when its model, or the one of a specialist or an advisor it works with, may not
     *     read internal documents. What the person joined to the request stays readable, as in the Chat.
     */
    public function __construct(?array $settings = null, ?array $configuration = null)
    {
        $sheet = $configuration['portia_access'] ?? null;
        $settings ??= is_array($sheet) ? $sheet : [];
        $this->modelRefused = $configuration !== null && !$this->modelsReadDocuments($configuration);
        $this->levels = [];
        foreach (self::DOMAINS as $domain) {
            $level = $settings[$domain] ?? self::WRITE;
            $this->levels[$domain] = in_array($level, self::LEVELS, true) ? $level : self::WRITE;
        }
        if ($this->modelRefused) {
            $this->levels['documents'] = self::NONE;
        }
        $this->workspaceSearch = ($settings['documents_scope'] ?? 'workspace') !== 'folder';
    }

    /** @param array<string,mixed> $configuration */
    private function modelsReadDocuments(array $configuration): bool
    {
        $policy = new ApprovedKnowledgeModelPolicy();
        $own = (string) ($configuration['model'] ?? '');
        $agents = $configuration['profile']['anthropic']['agents'] ?? [];
        // Whoever reads what the Agent reads: its specialists, and its advisor when it really has one.
        $specialists = array_filter($agents, static fn (array $one): bool => ($one['type'] ?? '') === 'specialist');
        $team = array_filter([...array_column($specialists, 'model'), Profile::advisor($agents, $own)]);
        foreach ([$own, ...$team] as $model) {
            if (!$policy->allows(new Model((string) $model))) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string,string> the setting as it is kept on the Agent's sheet and on each work */
    public function toArray(): array
    {
        return $this->levels + ['documents_scope' => $this->workspaceSearch ? 'workspace' : 'folder'];
    }

    /** Whether the Agent is offered this tool at all. */
    public function allows(string $name, array $tool): bool
    {
        $reach = self::reach($name, $tool);
        if ($reach === null) {
            return true;
        }
        [$domain, $writes] = $reach;
        // The folder's index quotes its documents.
        if (($tool['handler'] ?? '') === 'folder_context' && $this->closes('documents')) {
            return false;
        }
        $level = $this->levels[$domain];

        return $level !== self::NONE && (!$writes || $level !== self::READ);
    }

    /** Whether a change through this tool waits for the person's approval first. */
    public function asks(string $name, array $tool): bool
    {
        $reach = self::reach($name, $tool);

        return $reach !== null && $reach[1] && $this->levels[$reach[0]] === self::ASK;
    }

    /** Whether the admin closed this domain: nothing of it reaches the Agent, not even its instructions (27/10). */
    public function closes(string $domain): bool
    {
        return ($this->levels[$domain] ?? self::WRITE) === self::NONE;
    }

    /** Whether a search of the documents may leave the work's folder when it holds none. */
    public function searchesWorkspace(): bool
    {
        return $this->workspaceSearch;
    }

    /**
     * The domain a tool reaches, and whether it changes something there; null for what is
     * not about Portia's content (a question to the person, a connected application).
     *
     * @return array{0:string,1:bool}|null
     */
    private static function reach(string $name, array $tool): ?array
    {
        return match ($name) {
            MissionTools::TRACKING => ['folders', false],
            MissionTools::FOLDER_DOCUMENTS, MissionTools::FILE_LINK => ['documents', false],
            MissionTools::FILE_KEEP => ['documents', true],
            MissionTools::OPEN => ['library', false],
            MissionTools::PAGE_READ => ['pages', false],
            MissionTools::PAGE_WRITE => ['pages', true],
            MissionTools::DELIVERABLE => ['library', true],
            // The Agent's gestures change the folder: closed with it, and asked first when it asks (lot 1, 14/11).
            MissionGestures::GIVE, MissionGestures::APPROVAL, MissionGestures::NOTIFY,
            MissionGestures::SUBFOLDERS => ['folders', true],
            default => self::reachOfHandler((string) ($tool['handler'] ?? '')),
        };
    }

    /** @return array{0:string,1:bool}|null */
    private static function reachOfHandler(string $handler): ?array
    {
        if (in_array($handler, MissionMedia::HANDLERS, true)) {
            return ['media', !in_array($handler, self::MEDIA_READS, true)];
        }

        return match ($handler) {
            'folder_context' => ['folders', false],
            'source' => ['library', false],
            'render_template' => ['library', true],
            'knowledge', 'sharepoint_folder' => ['documents', false],
            'sharepoint_upload' => ['documents', true],
            default => null,
        };
    }
}
