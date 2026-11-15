<?php

declare(strict_types=1);

namespace AgentWork\Application;

/**
 * Making an Agent in the chat (14/11, Yves: « pourquoi la création de l'agent ne se fait-elle pas dans le vrai
 * chat ? »). The chat's model talks with the owner, asks with its own question card, reads the joined documents,
 * and writes the sheet through the `agent_sheet` tool; the owner reviews it on the Agent's page and makes it.
 * This holds what the model reads first (what an Agent may use) and keeps what it writes to what the sheet offers.
 */
final class AgentSheet
{
    private const LEVELS = ['none', 'read', 'ask', 'write'];

    /**
     * What an Agent may be built on, as the chat's model reads it before writing a sheet.
     *
     * @param list<array{id:string,label:string,tools:list<array{name:string,label:string,description:string}>}> $models
     * @param list<array{toolkit:string,label:string}> $connectors
     */
    public static function guide(array $models, array $connectors): string
    {
        $line = static fn (array $tool): string => '- ' . $tool['name'] . ': ' . $tool['label']
            . ' — ' . (preg_split('/(?<=[.:;])\s/', (string) $tool['description'])[0] ?? '');
        $actions = [];
        foreach ($models as $model) {
            foreach ($model['tools'] as $tool) { $actions[$tool['name']] ??= $line($tool); }
        }
        $names = implode("\n", array_map(static fn (array $model): string => '- ' . $model['id'] . ': ' . $model['label'], $models));
        $toolkits = $connectors === [] ? '- none' : implode("\n", array_map(static fn (array $connector): string => '- ' . $connector['toolkit'] . ': ' . $connector['label'], $connectors));
        $all = implode("\n", $actions);
        // 15/11 real trial: told « each one costs at every run », the chat ticked no action, and a « consult the
        // folder's documents » step read nothing.

        return <<<GUIDE
How to write the sheet, then call agent_sheet again with the whole of it each time it changes:
- name: 2 to 4 words. role: one or two words, e.g. Analyst. usage: one sentence on when to call this Agent.
- instructions: its whole job as numbered steps in plain words (what it asks, what it does, who it hands work to,
  what it must never do), 150 to 500 words, in the person's language. A joined workflow becomes these steps.
- tools, connectors, gestures: what its steps need, nothing more; a step runs only with its action. The documents,
  tasks and history of its folder it reads without an action, as long as its access to documents is not none.
- gestures among: folder_give_task, folder_request_approval, folder_notify, folder_set_stage, folder_create_subfolders;
  gestures_ask: those a person approves each time.
- portia_access: folders, library, documents, media, pages, each none, read, ask or write.
- automation: true only when it works alone, on a schedule or with nobody in front of the screen.
- An Agent finds, reads and changes anything in Portia the person who launches it can (folders, tasks, notes,
  contacts, documents, processes, meetings…), within its portia_access, plus its connectors. A folder chosen at
  launch is where it starts. Approvals are settings, never steps: what needs a person's approval goes in
  gestures_ask or a portia_access level « ask »; never write « ask the user's approval » in its instructions.
Ask what you cannot guess and that changes the Agent (who it works with, what needs approval, whether it works
alone) with ask_questions, at most two rounds. Never say it is made: the person makes it from the card.

AI models (the first is the default):
{$names}

Actions:
{$all}

Connectors, used with the account of the person who launches it:
{$toolkits}
GUIDE;
    }

    /**
     * A sheet kept to what the owner's page offers; whatever else is dropped.
     *
     * @param list<array{id:string,label:string,tools:list<array{name:string,label:string,description:string}>}> $models
     * @param list<array{toolkit:string,label:string}> $connectors
     * @return array<string,mixed>
     */
    public static function sheet(array $data, array $models, array $connectors): array
    {
        $chosen = array_values(array_filter($models, static fn (array $model): bool => $model['id'] === ($data['model'] ?? null)))[0] ?? $models[0] ?? null;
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
            'model' => (string) ($chosen['id'] ?? ''),
            'tools' => $among($data['tools'] ?? [], array_column($chosen['tools'] ?? [], 'name')),
            'connectors' => $among($data['connectors'] ?? [], array_column($connectors, 'toolkit')),
            'gestures' => $gestures,
            'gestures_ask' => $among($data['gestures_ask'] ?? [], $gestures),
            'portia_access' => $access + ['documents_scope' => 'workspace'],
            'automation' => ($data['automation'] ?? false) === true,
        ];
    }
}
