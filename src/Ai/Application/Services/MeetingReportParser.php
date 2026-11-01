<?php

declare(strict_types=1);

namespace Ai\Application\Services;

/**
 * Reads what the model wrote for a meeting's report (31/10): its notes, and
 * the closing comments that list the first names heard and the actions.
 */
final class MeetingReportParser
{
    /**
     * The report with its actions written at its end, grouped by person, and
     * what the page needs of them.
     *
     * @param array<string,string> $labels how each voice reads, A => "Speaker A"
     * @return array{text:string,suggestions:array<string,array{name:string,at:string}>,actions:list<array<string,mixed>>,heading:string}
     */
    public function parse(string $text, array $labels): array
    {
        $heard = self::take($text, 'speakers');
        $listed = self::take($text, 'actions');
        $actions = self::actions($listed['items'] ?? $listed, $labels);
        $heading = trim((string) ($listed['heading'] ?? '')) ?: 'Actions';
        $unassigned = trim((string) ($listed['unassigned'] ?? '')) ?: '—';

        return [
            'text' => self::withActions(self::points(trim($text)), $actions, $heading, $unassigned),
            'suggestions' => self::suggestions($heard),
            'actions' => $actions,
            'heading' => $heading,
        ];
    }

    /**
     * The editor's lists have one level, and nested bullets would come out flat:
     * a point becomes a bold line with its time, its facts the list under it.
     */
    private static function points(string $text): string
    {
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^[*-]\s+(.*)$/', $line, $point) === 1) {
                array_push($lines, '', self::pointLine($point[1]), '');
            } elseif (preg_match('/^\s+[*-]\s+(.*)$/', $line, $fact) === 1) {
                $lines[] = '- ' . $fact[1];
            } else {
                $lines[] = $line;
            }
        }

        return trim((string) preg_replace('/\n{3,}/', "\n\n", implode("\n", $lines)));
    }

    private static function pointLine(string $point): string
    {
        $point = trim(str_replace('**', '', $point));
        if (preg_match('/^(.*?)\s*(\[[\d:]+\])\.?$/', $point, $timed) === 1) {
            return '**' . rtrim($timed[1], ' .') . '** ' . $timed[2];
        }

        return '**' . $point . '**';
    }

    /** Takes a closing comment out of the text, and gives what it held. */
    private static function take(string &$text, string $name): array
    {
        if (preg_match('/<!--\s*' . $name . ':\s*(.*?)\s*-->/s', $text, $match) !== 1) {
            return [];
        }
        $text = str_replace($match[0], '', $text);

        return (array) json_decode($match[1], true);
    }

    private static function suggestions(array $heard): array
    {
        $found = [];
        foreach ($heard as $voice => $person) {
            $name = is_array($person) ? trim((string) ($person['name'] ?? '')) : '';
            if ($name !== '' && mb_strlen((string) $voice) <= 16) {
                $found[(string) $voice] = [
                    'name' => mb_substr($name, 0, 60),
                    'at' => mb_substr(trim((string) ($person['at'] ?? '')), 0, 8),
                ];
            }
        }

        return $found;
    }

    /** The key follows the title, so that a task stays on its action when the report is written again. */
    private static function actions(array $listed, array $labels): array
    {
        $actions = [];
        foreach ($listed as $action) {
            $title = is_array($action) ? mb_substr(trim((string) ($action['title'] ?? '')), 0, 255) : '';
            if ($title === '') {
                continue;
            }

            $due = (string) ($action['due'] ?? '');
            $who = mb_substr(trim((string) ($action['who'] ?? '')), 0, 120);
            $actions[] = [
                'key' => substr(md5(mb_strtolower($title)), 0, 12),
                'title' => $title,
                'voice' => array_search($who, $labels, true) ?: null,
                'who' => $who !== '' ? $who : null,
                'due' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) === 1 ? $due : null,
                'at' => mb_substr(trim((string) ($action['at'] ?? '')), 0, 8),
                'details' => self::details($action['details'] ?? []),
            ];
        }

        return $actions;
    }

    private static function details(mixed $details): array
    {
        $kept = array_filter(
            (array) $details,
            static fn (mixed $detail): bool => is_string($detail) && trim($detail) !== '',
        );

        return array_slice(array_values(array_map('trim', $kept)), 0, 4);
    }

    private static function withActions(string $text, array $actions, string $heading, string $unassigned): string
    {
        if ($actions === []) {
            return $text;
        }

        $groups = [];
        foreach ($actions as $action) {
            $groups[$action['who'] ?? ''][] = $action;
        }
        // Those left to no one come last.
        $open = $groups[''] ?? [];
        unset($groups['']);
        if ($open !== []) {
            $groups[$unassigned] = $open;
        }

        $lines = [$text, '', '## ' . $heading];
        foreach ($groups as $who => $list) {
            $lines[] = '';
            $lines[] = '### ' . $who;
            foreach ($list as $action) {
                $title = $action['title'] . ($action['at'] !== '' ? ' [' . $action['at'] . ']' : '');
                array_push($lines, '', self::pointLine($title), '');
                foreach ($action['details'] as $detail) {
                    $lines[] = '- ' . $detail;
                }
            }
        }

        return implode("\n", $lines);
    }
}
