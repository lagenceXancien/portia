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
 * Making an Agent by talking (14/11, Yves: « Directement B »). The owner describes the Agent in the chat's bar;
 * each turn the AI answers in a sentence or two, asks what it cannot guess with the chat's own question card, and
 * returns the whole sheet, which the page shows live beside the talk. The owner reads and changes it before saving.
 * Only what the sheet offers comes back: the plan's models, the actions of the chosen one, the connectors the
 * platform opens, the five gestures. Nothing is kept on the server: the page sends the talk and the sheet each turn.
 */
final class AgentSketch
{
    private const MAX_TOKENS = 4000;
    private const DEFAULT_MODEL = 'openrouter/openai/gpt-6-luna';
    private const LEVELS = ['none', 'read', 'ask', 'write'];
    private const MAX_MESSAGES = 30;
    private const MAX_ATTACHMENT = 20000;

    public function __construct(
        private AiServiceFactoryInterface $factory,
        private BillingService $billing,
        // The text model the platform already set for short writing jobs (Settings › titles).
        #[Inject('option.features.titler.model')]
        private ?string $model = null,
        private ?\Shared\Infrastructure\Services\WorkspaceModelAccessService $access = null,
    ) {}

    /**
     * One turn of the talk.
     *
     * @param list<array{role:string,text:string}> $messages the talk so far, the person's last
     * @param array<string,mixed>|null $current the sheet as it stands on the page, hand changes included
     * @param list<array{id:string,label:string,tools:list<array{name:string,label:string,description:string}>}> $models
     * @param list<array{toolkit:string,label:string}> $connectors
     * @param list<array{name:string,text:string}> $attachments documents joined in the bar, read as text
     * @return array{reply:string,questions:?array,sheet:array<string,mixed>,ready:bool}
     */
    public function converse(WorkspaceEntity $workspace, array $messages, ?array $current, array $models, array $connectors,
        ?string $writer = null, array $attachments = []): array
    {
        $messages = self::messages($messages);
        if ($models === []) {
            throw new MissionException('agent_base_required', 422);
        }
        // The model chosen in the chat bar writes, when the plan gives it (assertCanConsume only counts credits).
        $writer = trim((string) $writer);
        $allowed = $writer !== '' && ($this->access === null || $this->access->isAccessible($workspace, $writer));
        $model = new Model($allowed ? $writer : ($this->model ?: self::DEFAULT_MODEL));
        $this->billing->assertCanConsume($workspace, $model);
        $agentModel = in_array($current['model'] ?? null, array_column($models, 'id'), true) ? (string) $current['model'] : $models[0]['id'];
        $tools = (array) (array_values(array_filter($models, static fn (array $row): bool => $row['id'] === $agentModel))[0]['tools'] ?? []);

        try {
            $response = $this->factory->create(TextCompletionServiceInterface::class, $model)->complete(
                $model, self::system($tools, $connectors), self::prompt($messages, $current, $attachments), self::MAX_TOKENS,
            );
        } catch (\Throwable $error) {
            // The provider's failure, in the server's log; the owner reads that it did not work and goes on by hand.
            error_log('agent sketch: ' . $error->getMessage());
            throw new MissionException('agent_sketch_failed', 502);
        }
        $this->billing->consume($workspace, $response->cost, $model);

        return self::turn($response->text, $agentModel, $tools, $connectors, $current);
    }

    /** What the model is asked: how to talk, the choices the sheet offers, and a JSON answer. */
    public static function system(array $tools, array $connectors): string
    {
        $actions = implode("\n", array_map(static fn (array $tool): string => '- ' . $tool['name'] . ': ' . $tool['label']
            . ' — ' . (preg_split('/(?<=[.:;])\s/', (string) $tool['description'])[0] ?? ''), $tools));
        $toolkits = implode("\n", array_map(static fn (array $connector): string => '- ' . $connector['toolkit'] . ': ' . $connector['label'], $connectors));

        return <<<PROMPT
You help a person set up an AI agent inside Portia, an agency's workspace (folders, tasks, documents, a chat), by talking with them.
Each turn, answer with one JSON object only, no text around it. Every text in it is in the person's language:
{
  "reply": "one or two plain sentences: what you understood or changed, never a list of the settings",
  "questions": null, or {"preamble": "", "questions": [{"question": "short", "options": [{"label": "short", "description": "optional", "recommended": true}], "multiple": false}]},
  "ready": true when the sheet holds what the agent needs to work, else false,
  "sheet": {
    "name": "a short name, 2 to 4 words",
    "role": "one or two words, e.g. Analyst",
    "usage": "one sentence: when to call this agent; the chat reads it to pick the right agent",
    "instructions": "the agent's whole job, as numbered steps in plain words: what it asks, what it does, who it hands work to, what it must never do. 150 to 500 words.",
    "tools": ["only the actions below that its job needs; none if it only talks"],
    "connectors": ["only the connectors below its job needs"],
    "gestures": ["only those of: folder_give_task, folder_request_approval, folder_notify, folder_set_stage, folder_create_subfolders"],
    "gestures_ask": ["among its gestures, those a person approves each time"],
    "portia_access": {"folders": "none|read|ask|write", "library": "none|read|ask|write", "documents": "none|read|ask|write", "media": "none|read|ask|write", "pages": "none|read|ask|write"},
    "automation": false
  }
}
How to talk:
- Fill the sheet from the first message with what you can infer; ask only what you cannot guess and that changes the agent: who it works with, which tools, what needs approval, whether it works alone.
- At most three questions in a turn, each with two to four options; at most two rounds of questions in all, then set "ready" to true.
- When the person asks for a change, make it and say so in the reply. Keep what the current sheet says, hand changes included, unless they ask otherwise.
- Read the joined documents: a written workflow becomes the instructions.
- Give the least it needs: an action, a connector or a gesture it does not use costs at every run. "automation" is true only when it works on its own, on a schedule or without anyone in front of the screen.

Actions it may use:
{$actions}

Connectors it may use, with the account of the person who launches it:
{$toolkits}
PROMPT;
    }

    /** The talk, the sheet as it stands and the joined documents, as the model reads them. */
    public static function prompt(array $messages, ?array $current, array $attachments = []): string
    {
        $talk = implode("\n\n", array_map(static fn (array $message): string => ($message['role'] === 'assistant' ? 'You: ' : 'Person: ') . $message['text'], $messages));
        $documents = '';
        foreach (array_slice($attachments, 0, 3) as $attachment) {
            $text = mb_substr(trim((string) ($attachment['text'] ?? '')), 0, self::MAX_ATTACHMENT);
            if ($text !== '') {
                $documents .= "\n\n--- Document « " . mb_substr((string) ($attachment['name'] ?? ''), 0, 120) . " » ---\n" . $text;
            }
        }
        $sheet = $current === null ? 'none yet' : (string) json_encode(array_intersect_key($current, array_flip([
            'name', 'role', 'usage', 'instructions', 'tools', 'connectors', 'gestures', 'gestures_ask', 'portia_access', 'automation',
        ])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return "The sheet as it stands:\n" . $sheet . ($documents !== '' ? "\n\nDocuments the person joined:" . $documents : '') . "\n\nThe talk so far:\n\n" . $talk;
    }

    /**
     * The model's answer, kept to what the page shows: a reply, the chat's question card, the sheet within what it
     * offers, whether it is ready. A sheet the model left out stays as it was.
     *
     * @return array{reply:string,questions:?array,sheet:array<string,mixed>,ready:bool}
     */
    public static function turn(string $answer, string $model, array $tools, array $connectors, ?array $current = null): array
    {
        $start = strpos($answer, '{');
        $end = strrpos($answer, '}');
        $data = $start !== false && $end !== false ? json_decode(substr($answer, $start, $end - $start + 1), true) : null;
        $reply = is_array($data) ? trim((string) ($data['reply'] ?? '')) : '';
        $sheet = is_array($data['sheet'] ?? null) ? $data['sheet'] : null;
        if (!is_array($data) || ($reply === '' && $sheet === null)) {
            throw new MissionException('agent_sketch_failed', 502);
        }

        return [
            'reply' => mb_substr($reply, 0, 1000),
            'questions' => self::questions($data['questions'] ?? null),
            'sheet' => self::sheet($sheet ?? (array) $current, $model, $tools, $connectors),
            'ready' => ($data['ready'] ?? false) === true,
        ];
    }

    /**
     * A sheet kept to what the owner's sheet offers; whatever else is dropped.
     *
     * @return array<string,mixed>
     */
    public static function sheet(array $data, string $model, array $tools, array $connectors): array
    {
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
            'instructions' => mb_substr(trim((string) ($data['instructions'] ?? '')), 0, 20000),
            'model' => $model,
            'tools' => $among($data['tools'] ?? [], array_column($tools, 'name')),
            'connectors' => $among($data['connectors'] ?? [], array_column($connectors, 'toolkit')),
            'gestures' => $gestures,
            'gestures_ask' => $among($data['gestures_ask'] ?? [], $gestures),
            'portia_access' => $access + ['documents_scope' => 'workspace'],
            'automation' => ($data['automation'] ?? false) === true,
        ];
    }

    /** The questions, in the shape the chat's card reads (snippets/cards/questions.twig); null when none holds. */
    public static function questions(mixed $asked): ?array
    {
        if (!is_array($asked) || !is_array($asked['questions'] ?? null)) {
            return null;
        }
        $list = [];
        foreach (array_slice($asked['questions'], 0, 3) as $question) {
            $text = is_array($question) ? trim((string) ($question['question'] ?? '')) : '';
            $options = [];
            foreach (array_slice(is_array($question['options'] ?? null) ? $question['options'] : [], 0, 6) as $option) {
                $label = trim((string) (is_array($option) ? ($option['label'] ?? '') : $option));
                if ($label === '') { continue; }
                $description = is_array($option) ? trim((string) ($option['description'] ?? '')) : '';
                $options[] = ['label' => mb_substr($label, 0, 120)]
                    + ($description !== '' ? ['description' => mb_substr($description, 0, 200)] : [])
                    + (is_array($option) && ($option['recommended'] ?? false) === true ? ['recommended' => true] : []);
            }
            if ($text === '' || count($options) < 2) { continue; }
            $list[] = ['id' => 'q' . (count($list) + 1), 'question' => mb_substr($text, 0, 300), 'options' => $options,
                'multiple' => ($question['multiple'] ?? false) === true, 'allow_other' => true];
        }

        return $list === [] ? null : ['preamble' => mb_substr(trim((string) ($asked['preamble'] ?? '')), 0, 300), 'questions' => $list];
    }

    /** @return list<array{role:string,text:string}> the talk, checked: the person speaks last */
    private static function messages(array $messages): array
    {
        $kept = [];
        foreach (array_slice($messages, -self::MAX_MESSAGES) as $message) {
            $role = is_array($message) ? (string) ($message['role'] ?? '') : '';
            $text = is_array($message) ? trim((string) ($message['text'] ?? '')) : '';
            if (in_array($role, ['user', 'assistant'], true) && $text !== '') {
                $kept[] = ['role' => $role, 'text' => mb_substr($text, 0, 8000)];
            }
        }
        $last = end($kept);
        if ($kept === [] || $last['role'] !== 'user' || mb_strlen($last['text']) < 2) {
            throw new MissionException('agent_sketch_description_invalid', 422);
        }

        return $kept;
    }
}
