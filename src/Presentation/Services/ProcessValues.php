<?php

declare(strict_types=1);

namespace Presentation\Services;

/**
 * The values a run holds and what an action sends of them (plan « 4 correctifs », 28/12). A name shown in a title
 * may stay as written; a field sent to an application never does: each {name} is given by a step or the action stops.
 *
 * An answer keeps, besides its label, type and value: « by » the block that gave it, « scope » the item of a
 * « For each » it belongs to, « whole » its full text when the value shown is shortened, « cut » when even that is
 * incomplete, « stale » once its block works again.
 */
final class ProcessValues
{
    /** What is shown and handed to an Agent; what an action may send. */
    public const SHOWN = 500;
    public const WHOLE = 8000;
    private const NAME = '/(\{)?\{([^{}\n]{1,60})\}(\})?/u';

    /** @return array<string,mixed> a value as an answer keeps it: shortened to be shown, whole to be sent */
    public static function kept(string $value): array
    {
        if (mb_strlen($value) <= self::SHOWN) {
            return ['value' => $value];
        }

        return ['value' => mb_substr($value, 0, self::SHOWN), 'whole' => mb_substr($value, 0, self::WHOLE)]
            + (mb_strlen($value) > self::WHOLE ? ['cut' => true] : []);
    }

    /** The item of a « For each » this block works on: the block repeated, then its turn. */
    public static function scope(array $node): string
    {
        $turn = strrchr((string) ($node['id'] ?? ''), '~');

        return isset($node['each']) && $turn !== false ? $node['each'] . $turn : '';
    }

    /**
     * The answers a block reads: never those of another item of its own « For each », its own item's last, since the
     * last one of a name counts.
     */
    public static function visible(array $answers, array $node): array
    {
        $scope = self::scope($node);
        if ($scope === '') {
            return $answers;
        }
        $each = $node['each'] . '~';
        $others = array_filter(
            $answers,
            static fn (array $answer): bool => !str_starts_with($answer['scope'] ?? '', $each),
        );
        $own = array_filter($answers, static fn (array $answer): bool => ($answer['scope'] ?? '') === $scope);

        return [...array_values($others), ...array_values($own)];
    }

    /** One answer a name, the last given: what a person reads of a run. */
    public static function latest(array $answers): array
    {
        $last = [];
        foreach ($answers as $answer) {
            $key = mb_strtolower((string) $answer['label']);
            unset($last[$key]);
            $last[$key] = array_diff_key($answer, ['by' => 1, 'scope' => 1, 'whole' => 1, 'cut' => 1, 'stale' => 1]);
        }

        return array_values($last);
    }

    /**
     * Answers given again replace those before them, whatever their case; an item's own never touch the others'.
     * An action adds, empty, what it looked for and did not find.
     */
    public static function merged(
        array $answers,
        array $given,
        string $giver = '',
        string $scope = '',
        array $action = [],
    ): array {
        $given = [...$given, ...self::notFound($action, $given, $answers)];
        $labels = array_map('mb_strtolower', array_column($given, 'label'));
        $kept = array_filter($answers, static fn (array $answer): bool =>
            !in_array(mb_strtolower($answer['label']), $labels, true)
            || ($scope !== '' && ($answer['scope'] ?? '') !== $scope));
        $from = ($giver === '' ? [] : ['by' => $giver]) + ($scope === '' ? [] : ['scope' => $scope]);

        return [...array_values($kept), ...array_map(static fn (array $answer): array => $answer + $from, $given)];
    }

    /**
     * What an action looked for and did not find (29/12): a question then says so instead of showing the name of
     * the value. An answer that still counts, given at launch or by another block, stays.
     *
     * @return list<array<string,mixed>>
     */
    private static function notFound(array $action, array $given, array $answers): array
    {
        $wanted = array_column((array) ($action['config']['gives'] ?? []), 'label');
        if ($wanted === []) {
            return [];
        }
        $live = array_filter(self::visible($answers, $action), static fn (array $one): bool => empty($one['stale']));
        $key = [ProcessTags::class, 'key'];
        $missing = array_diff(
            array_map($key, $wanted),
            array_map($key, array_column([...$live, ...$given], 'label')),
        );

        return array_map(
            static fn (int $index): array => ['label' => $wanted[$index], 'type' => 'text', 'value' => ''],
            array_keys($missing),
        );
    }

    /** A block works again: what it gave the time before no longer counts for an action or a condition. */
    public static function outdated(array $answers, string $nodeId): array
    {
        return array_map(static fn (array $answer): array =>
            ($answer['by'] ?? '') === $nodeId || str_starts_with($answer['scope'] ?? '', $nodeId . '~')
                ? ['stale' => true] + $answer
                : $answer, $answers);
    }

    /**
     * The fields of an action, each {name} replaced once by its value: what a value itself holds in braces is data.
     *
     * @return array<string,string>
     * @throws ProcessActionException
     */
    public static function fields(array $node, array $payload): array
    {
        $answers = [];
        foreach (self::visible((array) ($payload['answers'] ?? []), $node) as $answer) {
            $answers[ProcessTags::key((string) $answer['label'])] = $answer;
        }
        if (isset($node['item'], $node['each'])) {
            $list = (string) ($payload['nodes'][$node['each']]['config']['list'] ?? '');
            $answers[ProcessTags::key($list)] = ['label' => $list, 'type' => 'text', 'value' => (string) $node['item']];
        }
        $givers = self::givers($answers, (array) $payload['nodes']);
        $fields = [];
        foreach ((array) ($node['config']['arguments'] ?? []) as $field => $written) {
            $value = static function (string $name, string $key) use ($field, $answers, $givers, $payload): string {
                $answer = $answers[$key] ?? null;
                $about = ['field' => (string) $field, 'name' => $name] + self::giver($answer, $givers[$key], $payload);
                if ($answer === null || !empty($answer['stale'])) {
                    throw new ProcessActionException('missing', $about);
                }
                if (!empty($answer['cut'])) {
                    throw new ProcessActionException('cut', $about);
                }
                // A question of the launch left empty is a choice; a step that gives nothing is a failure.
                if (isset($answer['by']) && trim((string) $answer['value']) === '') {
                    throw new ProcessActionException('missing', $about);
                }

                return ProcessSteps::said($answer);
            };
            $unknown = static fn (string $name) => throw new ProcessActionException(
                'unknown',
                ['field' => (string) $field, 'name' => $name],
            );
            $fields[$field] = self::written((string) $written, $value, $givers, $unknown);
        }

        return $fields;
    }

    /** The first value a field reads, and the step it comes from: where to go when the field is refused. */
    public static function origin(array $node, array $payload, string $field): array
    {
        $answers = [];
        foreach (self::visible((array) ($payload['answers'] ?? []), $node) as $answer) {
            $answers[ProcessTags::key((string) $answer['label'])] = $answer;
        }
        $givers = self::givers($answers, (array) $payload['nodes']);
        $origin = [];
        $read = static function (string $name, string $key) use (&$origin, $answers, $givers, $payload): string {
            $origin = $origin ?: ['name' => $name] + self::giver($answers[$key] ?? null, $givers[$key], $payload);

            return '';
        };
        self::written(
            (string) ($node['config']['arguments'][$field] ?? ''),
            $read,
            $givers,
            static fn (): string => '',
        );

        return $origin;
    }

    /**
     * The names no step gives, by field: what a sheet or a saved process has to correct.
     *
     * @param list<array{label:string}> $asked the questions of the launch
     * @return array<string,list<string>>
     */
    public static function unknown(array $arguments, array $asked, array $nodes): array
    {
        $givers = self::givers(array_fill_keys(array_map(
            static fn (array $question): string => ProcessTags::key((string) $question['label']),
            $asked,
        ), []), $nodes);
        $unknown = [];
        foreach ($arguments as $field => $written) {
            $note = static function (string $name) use (&$unknown, $field): string {
                $unknown[$field][] = $name;

                return $name;
            };
            self::written((string) $written, static fn (string $name): string => $name, $givers, $note);
        }

        return $unknown;
    }

    /**
     * What a block reads of the run, as a trial shows it: each {name} of its texts and fields, or the question an
     * « If » decides on, with its value at that moment and the block it comes from.
     *
     * @return list<array{name:string,value:?string,from:string,step:string}>
     */
    public static function read(array $node, array $payload): array
    {
        $answers = [];
        foreach (self::visible((array) ($payload['answers'] ?? []), $node) as $answer) {
            $answers[ProcessTags::key((string) $answer['label'])] = $answer;
        }
        $givers = self::givers($answers, (array) $payload['nodes']);
        $config = (array) ($node['config'] ?? []);
        $texts = [(string) ($node['label'] ?? '')];
        $texts[] = isset($config['question']) ? '{' . $config['question'] . '}' : '';
        array_walk_recursive($config, static function (mixed $text) use (&$texts): void {
            $texts[] = is_string($text) ? $text : '';
        });
        $read = [];
        $note = static function (string $name, string $key) use (&$read, $answers, $givers, $payload): string {
            $answer = $answers[$key] ?? null;
            $read[$key] ??= [
                'name' => $name,
                'value' => $answer === null || !empty($answer['stale']) ? null : (string) $answer['value'],
            ] + self::giver($answer, $givers[$key], $payload) + ['from' => '', 'step' => ''];

            return '';
        };
        foreach ($texts as $text) {
            self::written($text, $note, $givers, static fn (): string => '');
        }

        return array_values($read);
    }

    /** @return array<string,list<string>> each name the process knows, with the blocks that give it */
    private static function givers(array $answers, array $nodes): array
    {
        $givers = array_fill_keys(array_keys($answers), []);
        foreach ($nodes as $node) {
            $config = (array) ($node['config'] ?? []);
            foreach ([...(array) ($config['gives'] ?? []), ...(array) ($config['questions'] ?? [])] as $one) {
                $givers[ProcessTags::key((string) ($one['label'] ?? ''))][] = (string) ($node['id'] ?? '');
            }
            if (is_string($config['list'] ?? null)) {
                $givers[ProcessTags::key($config['list'])] ??= [];
            }
        }

        return $givers;
    }

    /** The step a value comes from, or should have: the last of them that worked. */
    private static function giver(?array $answer, array $givers, array $payload): array
    {
        $worked = array_filter($givers, static fn (string $nodeId): bool => isset($payload['steps'][$nodeId]));
        $from = (string) ($answer['by'] ?? '') ?: (string) (end($worked) ?: ($givers[0] ?? ''));

        return $from === '' ? [] : ['from' => $from, 'step' => (string) ($payload['nodes'][$from]['label'] ?? '')];
    }

    /**
     * @param callable(string,string):string $value
     * @param callable(string):string $unknown
     */
    private static function written(string $template, callable $value, array $givers, callable $unknown): string
    {
        // Inside a JSON object or list, a value is written so that it stays one value.
        $isJson = is_array(json_decode($template, true));

        $fill = static function (array $found) use ($value, $givers, $unknown, $isJson): string {
            $after = $found[3] ?? '';
            $key = ProcessTags::key($found[2]);
            if ($key !== '' && isset($givers[$key])) {
                $said = $value($found[2], $key);
                if ($isJson) {
                    $said = substr((string) json_encode($said, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1);
                }

                return $found[1] . $said . $after;
            }
            // {{ field }} of another application, { "a": 1 }, { id name }: written for the application, sent as it is.
            $isLiteral = ($found[1] !== '' && $after !== '')
                || preg_match('/^\s|\s$|[":;=<>]|^[\d.,]*$/u', $found[2]) === 1;

            return $isLiteral ? $found[0] : $found[1] . $unknown($found[2]) . $after;
        };

        return (string) preg_replace_callback(self::NAME, $fill, $template);
    }
}
