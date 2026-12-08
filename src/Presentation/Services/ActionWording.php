<?php

declare(strict_types=1);

namespace Presentation\Services;

use Psr\SimpleCache\CacheInterface;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The words of an « Action » block's menus for a person, not a developer (08/12): an application publishes its
 * actions and fields as « OUTLOOK_CREATE_DRAFT », « to_recipients », in English. The utility model writes them once
 * in the reader's language, kept for a month; when it cannot, the names are only made readable.
 */
final class ActionWording
{
    private const TTL = 30 * 86400;
    private const BATCH = 80;

    public function __construct(
        private UtilityModelJson $model,
        private ?CacheInterface $cache = null,
    ) {
    }

    /**
     * @param list<array{action:string,description:string}> $actions
     * @return list<array{action:string,label:string,description:string}> sorted by name
     */
    public function actions(WorkspaceEntity $workspace, string $app, array $actions, string $locale): array
    {
        $named = [];
        foreach (array_chunk($actions, self::BATCH) as $batch) {
            $lines = implode("\n", array_map(static fn (array $one): string => $one['action'] . ': '
                . mb_strimwidth((string) (preg_split('/(?<=\.)\s/', $one['description'])[0] ?? ''), 0, 120, '…'), $batch));
            // Names only (08/12): a sentence for each of Outlook's 336 actions made the first opening wait a minute;
            // the chosen action's sentence comes with its fields.
            $words = $this->remember($workspace, 'names.' . $app . '.' . md5($lines), $locale,
                "Actions of the software « {$app} », as `ID: what it does`:\n{$lines}\n\n"
                . "Name them for a non-technical person, in the language of the locale {$locale}: for each ID a short name "
                . '(2 to 6 words, starting with a verb, no technical words, e.g. « Créer un brouillon d\'e-mail »). '
                . 'Answer only JSON: {"ID": "name"}.');
            foreach ($batch as $one) {
                $said = $words[$one['action']] ?? null;
                $named[] = ['action' => $one['action'], 'description' => $one['description'],
                    'label' => is_string($said) && trim($said) !== '' ? trim($said) : self::plain($one['action'], $app)];
            }
        }
        usort($named, static fn (array $a, array $b): int => strcoll($a['label'], $b['label']));

        return $named;
    }

    /**
     * @param list<array{name:string,description:string,required:bool}> $fields
     * @return array{label:string,description:string,fields:list<array<string,mixed>>} each field with its label, help, example, advanced and input
     */
    public function action(WorkspaceEntity $workspace, string $app, string $action, string $description, array $fields, string $locale): array
    {
        $lines = implode("\n", array_map(static fn (array $field): string => $field['name'] . ($field['required'] ? ' (required)' : '')
            . ': ' . mb_strimwidth($field['description'], 0, 200, '…'), $fields));
        $words = $this->remember($workspace, 'action.v3.' . $app . '.' . $action, $locale,
            "The action {$action} of the software « {$app} »: " . mb_strimwidth($description, 0, 300, '…') . "\nIts fields, as `name: what it is`:\n{$lines}\n\n"
            . "Write them for a non-technical person, in the language of the locale {$locale}, with no technical words. "
            . 'name: the action in 2 to 6 words, starting with a verb. description: one plain sentence. For each field: label (1 to 4 words), '
            . 'help (one short sentence, never a field name, a type or « array »), example (a short realistic value, or ""), long (true for a text of several lines, as a message), and advanced: '
            . 'true for what most people never fill (identifiers, formats, technical switches), never for a required field. '
            . 'order: the field names in the order a person fills them (for an e-mail: recipients, subject, message, then the rest). '
            . 'Answer only JSON: {"name": "", "description": "", "order": ["field_name"], "fields": {"field_name": {"label": "", "help": "", "example": "", "long": false, "advanced": false}}}.');
        $said = (array) ($words['fields'] ?? []);
        $order = array_flip(array_values(array_filter((array) ($words['order'] ?? []), 'is_string')));
        usort($fields, static fn (array $a, array $b): int => ($order[$a['name']] ?? PHP_INT_MAX) <=> ($order[$b['name']] ?? PHP_INT_MAX));

        return [
            'label' => is_string($words['name'] ?? null) && trim($words['name']) !== '' ? trim($words['name']) : self::plain($action, $app),
            'description' => is_string($words['description'] ?? null) ? trim($words['description']) : $description,
            'fields' => array_map(static function (array $field) use ($said): array {
                $one = is_array($said[$field['name']] ?? null) ? $said[$field['name']] : [];
                $text = static fn (string $key): string => is_string($one[$key] ?? null) ? trim($one[$key]) : '';

                return ['label' => $text('label') ?: self::plain($field['name'], ''),
                    'help' => $one === [] ? $field['description'] : $text('help'), 'example' => $text('example'),
                    'advanced' => !$field['required'] && ($one['advanced'] ?? false) === true,
                    'input' => ($field['input'] ?? 'text') === 'text' && ($one['long'] ?? false) === true ? 'long' : ($field['input'] ?? 'text')] + $field;
            }, $fields),
        ];
    }

    /**
     * What an Agent did, as the « done for you » card says it (08/12): « Outlook · Create draft » becomes « Créer un
     * brouillon dans Outlook ». A line already plain stays; nothing is lost when the model cannot.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    public function done(WorkspaceEntity $workspace, array $lines, string $locale): array
    {
        // Only the lines in code: Portia's own words (« Ranger un fichier ») stay as they are.
        $coded = array_values(array_filter($lines, static fn (string $line): bool => preg_match('/·|_|[A-Z]{3,}/u', $line) === 1));
        if ($coded === []) {
            return $lines;
        }
        $words = $this->remember($workspace, 'done.' . md5(implode("\n", $coded)), $locale,
            "Things a software assistant did, one per line:\n" . implode("\n", $coded) . "\n\n"
            . "Write each again for a non-technical person, in the language of the locale {$locale}: a short phrase starting "
            . 'with a verb, naming the software when there is one, no technical words (e.g. « Créer un brouillon dans Outlook »). '
            . 'Keep the order and the count. Answer only JSON: {"lines": ["…"]}.');
        $said = array_values(array_filter((array) ($words['lines'] ?? []), static fn ($line): bool => is_string($line) && trim($line) !== ''));

        if (count($said) !== count($coded)) {
            return $lines;
        }
        $plain = array_combine($coded, array_map('trim', $said));

        return array_map(static fn (string $line): string => $plain[$line] ?? $line, $lines);
    }

    /** « OUTLOOK_CREATE_DRAFT » of Outlook → « Create draft », « to_recipients » → « To recipients ». */
    public static function plain(string $name, string $app): string
    {
        $prefix = strtoupper(preg_replace('/[^a-z0-9]+/i', '_', $app) . '_');
        $name = $app !== '' && str_starts_with(strtoupper($name), $prefix) ? substr($name, strlen($prefix)) : $name;
        $words = trim(preg_replace('/\s+/', ' ', str_replace(['_', '-', '.'], ' ', preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $name))));

        return $words === '' ? $name : mb_strtoupper(mb_substr($words, 0, 1)) . mb_strtolower(mb_substr($words, 1));
    }

    /** @return array<string,mixed> what the model wrote, or nothing (then nothing is kept, to try again later) */
    private function remember(WorkspaceEntity $workspace, string $what, string $locale, string $prompt): array
    {
        $key = 'process.action.words.v1.' . md5($locale . '.' . $what);
        try {
            $kept = $this->cache?->get($key);
            if (is_array($kept)) {
                return $kept;
            }
        } catch (Throwable) {
        }
        try {
            $words = $this->model->json($workspace, $prompt);
        } catch (Throwable) {
            // No credits, no model, an answer that is not JSON: the menus show the names made readable.
            return [];
        }
        try {
            $this->cache?->set($key, $words, self::TTL);
        } catch (Throwable) {
        }

        return $words;
    }
}
