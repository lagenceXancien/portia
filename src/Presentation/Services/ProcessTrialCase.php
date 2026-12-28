<?php

declare(strict_types=1);

namespace Presentation\Services;

/**
 * One case of a trial (lot D1, 28/12): how each step ends and what it gives, when nobody and no application answers.
 * What departs from the usual (a refusal, an outage…) happens the first time a step is reached; the next times go well,
 * so that a process that comes back on its steps is seen to its end. What the person chose always comes first.
 */
final class ProcessTrialCase
{
    public const SUCCESS = 'success';
    public const ANOMALY = 'anomaly';
    public const REFUSAL = 'refusal';
    public const MISSING = 'missing';
    public const FAILURE = 'failure';
    public const SILENCE = 'silence';
    public const ALL = [self::SUCCESS, self::ANOMALY, self::REFUSAL, self::MISSING, self::FAILURE, self::SILENCE];

    public const DONE = 'done';
    public const FAILED = 'failed';
    public const NOBODY = 'none';

    /** @var array<string,int> the how-manieth time a step is reached, items of a « For each » included */
    private array $turns = [];
    /** @var array<string,int> */
    private array $reached = [];
    /** @var array<string,string> */
    private array $ended = [];

    /**
     * @param array<string,mixed> $process as it would be published
     * @param array<string,string|list<string>> $values what the person gives to each name, the last one staying
     * @param array<string,string|list<string>> $ends how the person ends each step, by block
     * @param array<string,array<string,mixed>> $fields what an application expects of a name, by name
     */
    public function __construct(
        public readonly string $name,
        private array $process,
        private array $values = [],
        private array $ends = [],
        private array $fields = [],
    ) {
    }

    /** The block as it was drawn, whatever the item it is repeated for. */
    public static function drawn(string $nodeId): string
    {
        return explode('~', $nodeId)[0];
    }

    public function turn(string $nodeId, int $count): int
    {
        $drawn = self::drawn($nodeId);
        if (!isset($this->turns[$nodeId . '#' . $count])) {
            $this->reached[$drawn] = ($this->reached[$drawn] ?? 0) + 1;
            $this->turns[$nodeId . '#' . $count] = $this->reached[$drawn];
        }

        return $this->turns[$nodeId . '#' . $count];
    }

    /**
     * The ways a step may end, the usual one first; what depends on the data only (« If ») has none.
     *
     * @return list<string>
     */
    public function ways(array $node): array
    {
        $config = (array) ($node['config'] ?? []);
        $drawn = $this->portsOf(self::drawn((string) $node['id']));
        $gives = !empty($config['gives']) ? [self::MISSING] : [];

        return match ($node['type']) {
            'approval' => ['yes', 'no'],
            'action' => [self::DONE, 'no', ...$gives, self::FAILED],
            'agent' => [self::DONE, ...$gives, self::FAILED],
            'client' => [
                'yes',
                'no',
                ...array_intersect(['refused'], $drawn),
                ...($this->mayStaySilent($node) ? [self::NOBODY] : []),
            ],
            'choice' => array_map(
                static fn (int $option): string => 'option-' . $option,
                array_keys(array_values((array) ($config['options'] ?? []))),
            ),
            'document' => isset($config['template']) ? [self::DONE] : [self::DONE, self::MISSING],
            'if' => [],
            default => $this->mayStaySilent($node) ? [self::DONE, self::NOBODY] : [self::DONE],
        };
    }

    /** How this step ends at this passage. */
    public function end(array $node, int $count): string
    {
        $passage = $node['id'] . '#' . $count;

        return $this->ended[$passage] ??= $this->decided($node, $this->turn((string) $node['id'], $count));
    }

    private function decided(array $node, int $turn): string
    {
        $ways = $this->ways($node);
        $usual = $ways[0] ?? self::DONE;
        $chosen = array_values((array) ($this->ends[self::drawn((string) $node['id'])] ?? []));
        if ($chosen !== []) {
            return in_array($chosen[$turn - 1] ?? '', $ways, true) ? $chosen[$turn - 1] : $usual;
        }
        $refused = in_array('refused', $ways, true) ? 'refused' : 'no';
        // One missing piece is enough to see what the process does of it.
        $missing = in_array(self::MISSING, $this->ended, true) ? $usual : self::MISSING;
        if ($turn > 1) {
            return $usual;
        }
        $wanted = match ($this->name) {
            self::ANOMALY => $node['type'] === 'choice' ? (string) end($ways) : $usual,
            self::REFUSAL => $refused,
            self::MISSING => $missing,
            self::FAILURE => $node['type'] === 'action' ? self::FAILED : $usual,
            self::SILENCE => self::NOBODY,
            default => $usual,
        };

        return in_array($wanted, $ways, true) ? $wanted : $usual;
    }

    /** What is given to this name: by the person, else an example that leads where the case goes. */
    public function value(array $question, int $turn): string
    {
        $given = $this->values[ProcessTags::key((string) $question['label'])] ?? null;
        if ($given !== null) {
            $given = array_values((array) $given);

            return (string) ($given[$turn - 1] ?? end($given));
        }
        $examples = $this->examples($question);
        $wanted = $this->name === self::ANOMALY && $turn === 1 ? 'no' : 'yes';
        foreach ($this->conditions($question) as $condition) {
            foreach ($examples as $example) {
                $answer = ['label' => $question['label'], 'type' => $question['type'] ?? 'text', 'value' => $example];
                if (ProcessSteps::decided($condition, [$answer]) === $wanted) {
                    return $example;
                }
            }
        }

        return $examples[0];
    }

    /** @return non-empty-list<string> */
    private function examples(array $question): array
    {
        $day = static fn (int $days): string => date('Y-m-d', ProcessClock::now() + 86400 * $days);
        $options = array_values(array_map('strval', (array) ($question['options'] ?? [])));

        return match (true) {
            $question['type'] === 'yesno' => ['yes', 'no'],
            $question['type'] === 'date' => [$day(0), $day(30), $day(-30)],
            $question['type'] === 'choice' && $options !== [] => $options,
            default => $this->texts($question),
        };
    }

    /** @return non-empty-list<string> */
    private function texts(array $question): array
    {
        $label = (string) $question['label'];
        $field = $this->fields[ProcessTags::key($label)] ?? [];
        $type = is_array($field['type'] ?? null) ? (string) ($field['type'][0] ?? '') : (string) ($field['type'] ?? '');
        $texts = [match (true) {
            $this->isList($label) => __('Example 1, Example 2'),
            !empty($field['enum']) => (string) array_values((array) $field['enum'])[0],
            in_array($type, ['integer', 'number'], true) => '42',
            $type === 'boolean' => 'true',
            ($field['format'] ?? '') === 'date' => date('Y-m-d', ProcessClock::now()),
            ($field['format'] ?? '') === 'date-time' => date('c', ProcessClock::now()),
            ($field['format'] ?? '') === 'email' => 'exemple@exemple.test',
            default => __('Example of “:name”', [':name' => $label]),
        }];
        foreach ($this->conditions($question) as $condition) {
            $value = trim((string) $condition['value']);
            $texts[] = $value;
            $number = str_replace([' ', "\u{202F}", "\u{A0}", ','], ['', '', '', '.'], $value);
            if (is_numeric($number)) {
                array_push($texts, (string) ((float) $number + 1), (string) ((float) $number - 1));
            }
        }

        return $texts;
    }

    /** @return list<array<string,mixed>> the « If » that decide on this name */
    private function conditions(array $question): array
    {
        $key = ProcessTags::key((string) $question['label']);
        $found = [];
        foreach ($this->process['nodes'] as $node) {
            if ($node['type'] === 'if' && ProcessTags::key((string) $node['config']['question']) === $key) {
                $found[] = $node['config'];
            }
        }

        return $found;
    }

    private function isList(string $label): bool
    {
        foreach ($this->process['nodes'] as $node) {
            if (
                $node['type'] === ProcessTemplates::EACH
                && ProcessTags::key((string) $node['config']['list']) === ProcessTags::key($label)
            ) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the ways drawn from a block */
    private function portsOf(string $nodeId): array
    {
        return array_values(array_column(array_filter(
            $this->process['edges'],
            static fn (array $edge): bool => $edge['from'] === $nodeId,
        ), 'port'));
    }

    /** Whether the process says what to do when nobody answers: a silence written, or a delay racing with the step. */
    private function mayStaySilent(array $node): bool
    {
        $config = (array) ($node['config'] ?? []);
        if (!empty($config['silent']) && (int) ($config['due_days'] ?? 0) > 0) {
            return true;
        }
        $types = array_column($this->process['nodes'], 'type', 'id');
        $configs = array_column($this->process['nodes'], 'config', 'id');
        $races = [];
        foreach ($this->process['edges'] as $edge) {
            if (($types[$edge['from']] ?? '') === ProcessTemplates::RACE) {
                $races[$edge['from']][] = $edge['to'];
            }
        }
        foreach ($races as $rivals) {
            $delays = array_filter(
                $rivals,
                static fn (string $rival): bool => $types[$rival] === 'wait' && !isset($configs[$rival]['event']),
            );
            $drawn = self::drawn((string) $node['id']);
            if (in_array($drawn, $rivals, true) && $delays !== [] && !in_array($drawn, $delays, true)) {
                return true;
            }
        }

        return false;
    }
}
