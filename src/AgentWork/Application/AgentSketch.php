<?php

declare(strict_types=1);

namespace AgentWork\Application;

use Ai\Domain\Completion\TextCompletionServiceInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use AgentWork\Domain\MissionException;
use Billing\Domain\Services\BillingService;
use Easy\Container\Attributes\Inject;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * « Describe your agent » (14/11, « Agents libres » step 5): a few words from the owner become a filled sheet,
 * which they read and change before saving. Only what the sheet offers comes back: the plan's models, the
 * actions of the chosen one, the connectors the platform opens, the five gestures.
 */
final class AgentSketch
{
    private const MAX_TOKENS = 3000;
    private const DEFAULT_MODEL = 'openrouter/openai/gpt-6-luna';
    private const LEVELS = ['none', 'read', 'ask', 'write'];

    public function __construct(
        private AiServiceFactoryInterface $factory,
        private BillingService $billing,
        // The text model the platform already set for short writing jobs (Settings › titles).
        #[Inject('option.features.titler.model')]
        private ?string $model = null,
        private ?\Shared\Infrastructure\Services\WorkspaceModelAccessService $access = null,
    ) {}

    /**
     * @param list<array{id:string,label:string,tools:list<array{name:string,label:string,description:string}>}> $models
     * @param list<array{toolkit:string,label:string}> $connectors
     * @return array<string,mixed> the sheet, ready for the form
     */
    public function sketch(WorkspaceEntity $workspace, string $description, array $models, array $connectors, ?string $writer = null): array
    {
        $description = trim($description);
        if (mb_strlen($description) < 10 || mb_strlen($description) > 4000) {
            throw new MissionException('agent_sketch_description_invalid', 422);
        }
        if ($models === []) {
            throw new MissionException('agent_base_required', 422);
        }
        // The model chosen in the chat bar writes it, within the plan (assertCanConsume); else the platform's.
        $writer = trim((string) $writer);
        $allowed = $writer !== '' && ($this->access === null || $this->access->isAccessible($workspace, $writer));
        $model = new Model($allowed ? $writer : ($this->model ?: self::DEFAULT_MODEL));
        $this->billing->assertCanConsume($workspace, $model);
        $tools = $models[0]['tools'];

        try {
            $response = $this->factory->create(TextCompletionServiceInterface::class, $model)->complete(
                $model,
                self::system($tools, $connectors),
                "The person's description of the agent they want:\n\n" . $description,
                self::MAX_TOKENS,
            );
        } catch (\Throwable $error) {
            // The provider's failure, in the server's log; the owner reads that it did not work and writes the sheet.
            error_log('agent sketch: ' . $error->getMessage());
            throw new MissionException('agent_sketch_failed', 502);
        }
        $this->billing->consume($workspace, $response->cost, $model);

        return self::sheet($response->text, $models[0]['id'], $tools, $connectors);
    }

    /** What the model is asked: the choices, as the sheet offers them, and a JSON answer. */
    public static function system(array $tools, array $connectors): string
    {
        $actions = implode("\n", array_map(static fn (array $tool): string => '- ' . $tool['name'] . ': ' . $tool['label']
            . ' — ' . (preg_split('/(?<=[.:;])\s/', $tool['description'])[0] ?? ''), $tools));
        $toolkits = implode("\n", array_map(static fn (array $connector): string => '- ' . $connector['toolkit'] . ': ' . $connector['label'], $connectors));

        return <<<PROMPT
You set up an AI agent inside Portia, an agency's workspace (folders, tasks, documents, a chat), from the description a person gives.
Answer with one JSON object only, no text around it. Every text in it, the role included, is in the language of the description:
{
  "name": "a short name, 2 to 4 words",
  "role": "one or two words, e.g. Analyst",
  "usage": "one sentence: when to call this agent; the chat reads it to pick the right agent",
  "instructions": "the agent's whole job, as numbered steps in plain words: what it asks, what it does, who it hands work to, what it must never do. 150 to 400 words.",
  "tools": ["only the actions below that its job needs; none if it only talks"],
  "connectors": ["only the connectors below its job needs"],
  "gestures": ["only those of: folder_give_task, folder_request_approval, folder_notify, folder_set_stage, folder_create_subfolders"],
  "gestures_ask": ["among its gestures, those that change something outside Portia or for a client, which a person approves each time"],
  "portia_access": {"folders": "none|read|ask|write", "library": "none|read|ask|write", "documents": "none|read|ask|write", "media": "none|read|ask|write", "pages": "none|read|ask|write"},
  "automation": false
}
Give the least it needs: an action, a connector or a gesture it does not use costs at every run. "automation" is true only when the description says it works on its own, on a schedule or without anyone in front of the screen.

Actions it may use:
{$actions}

Connectors it may use, with the account of the person who launches it:
{$toolkits}
PROMPT;
    }

    /**
     * The model's answer, kept to what the sheet offers; whatever else is dropped.
     *
     * @return array<string,mixed>
     */
    public static function sheet(string $answer, string $model, array $tools, array $connectors): array
    {
        $start = strpos($answer, '{');
        $end = strrpos($answer, '}');
        $data = $start !== false && $end !== false ? json_decode(substr($answer, $start, $end - $start + 1), true) : null;
        if (!is_array($data) || trim((string) ($data['instructions'] ?? '')) === '') {
            throw new MissionException('agent_sketch_failed', 502);
        }
        $among = static fn (mixed $values, array $allowed): array => array_values(array_unique(array_filter(
            is_array($values) ? array_map('strval', $values) : [], static fn (string $value): bool => in_array($value, $allowed, true))));
        $gestures = $among($data['gestures'] ?? [], MissionGestures::NAMES);
        $access = [];
        foreach (PortiaAccess::DOMAINS as $domain) {
            $level = (string) ($data['portia_access'][$domain] ?? 'write');
            $access[$domain] = in_array($level, self::LEVELS, true) ? $level : 'write';
        }

        return [
            'name' => mb_substr(trim((string) ($data['name'] ?? '')), 0, 120),
            'role' => mb_substr(trim((string) ($data['role'] ?? '')), 0, 40),
            'usage' => mb_substr(trim((string) ($data['usage'] ?? '')), 0, 500),
            'instructions' => mb_substr(trim((string) $data['instructions']), 0, 20000),
            'model' => $model,
            'tools' => $among($data['tools'] ?? [], array_column($tools, 'name')),
            'connectors' => $among($data['connectors'] ?? [], array_column($connectors, 'toolkit')),
            'gestures' => $gestures,
            'gestures_ask' => $among($data['gestures_ask'] ?? [], $gestures),
            'portia_access' => $access + ['documents_scope' => 'workspace'],
            'automation' => ($data['automation'] ?? false) === true,
        ];
    }
}
