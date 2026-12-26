<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Tools;

use Mcp\Domain\Entities\ToolEntity;

/**
 * Chooses which connector tools are offered with one message.
 *
 * Every tool offered costs context on every turn, and a member with a few
 * large connectors has far more tools than fit -- hundreds of kilobytes of
 * definitions. Three limits hold: per connection, in total, and by the size
 * of the definitions, which is the one that really matters: forty small
 * tools and forty sprawling ones are not the same cost.
 *
 * Within them, the tools that matter to what the member is asking go first:
 *
 * 1. Connections the member names ("my Mercury balance") are served first,
 *    their tools ranked by how well they match the request.
 * 2. The rest of the budget is shared round-robin, each connection's tools
 *    again ranked by the request, so every connected service keeps a seat
 *    however many tools the first-connected one has.
 *
 * The same request always yields the same tools.
 */
final class ToolBudget
{
    public const PER_CONNECTION = 24;
    public const TOTAL = 48;
    /** A search brings in this many at most. */
    public const FOUND = 8;
    public const MAX_BYTES = 48 * 1024;

    /** Words too common in requests and tool names to say anything. */
    private const STOPWORDS = [
        'the', 'and', 'for', 'with', 'your', 'you', 'what', 'from', 'this',
        'that', 'how', 'can', 'are', 'get', 'list', 'all', 'have', 'has',
        'use', 'using', 'into', 'its', 'our', 'out', 'about', 'please', 'show',
        'tell', 'give', 'want', 'need', 'any', 'some', 'there', 'here', 'who',
        'why', 'when', 'where', 'which', 'will', 'would', 'could', 'should',
        'not', 'but', 'was', 'were', 'been', 'being', 'also', 'more', 'most',
        'tool', 'tools', 'data', 'information', 'details', 'mcp', 'server',
    ];

    /**
     * @param list<array{name:string,tools:list<ToolEntity>}> $connections
     *  Offerable tools by connection, oldest connection first, each list in
     *  the server's order.
     * @param string $request What the member has been asking, recent
     *  messages first.
     * @return list<ToolEntity>
     */
    public function select(array $connections, string $request = ''): array
    {
        $words = self::words($request);
        $queues = [];

        foreach ($connections as $i => $connection) {
            $queues[$i] = [
                'named' => self::names($connection['name'], $words),
                'tools' => self::rank($connection['tools'], $words),
                'taken' => 0,
            ];
        }

        $selected = [];
        $bytes = 0;

        $take = function (int $i) use (&$queues, &$selected, &$bytes): bool {
            while ($queues[$i]['tools'] !== [] && $queues[$i]['taken'] < self::PER_CONNECTION) {
                $tool = array_shift($queues[$i]['tools']);
                $size = self::size($tool);

                // Too big for what is left; a smaller one may fit.
                if ($bytes + $size > self::MAX_BYTES) {
                    continue;
                }

                $selected[] = $tool;
                $bytes += $size;
                $queues[$i]['taken']++;

                return true;
            }

            return false;
        };

        // Named connections first, as much as they can use.
        foreach ($queues as $i => $queue) {
            if ($queue['named']) {
                while (count($selected) < self::TOTAL && $take($i));
            }
        }

        // Then everyone, one tool at a time.
        do {
            $progress = false;

            foreach (array_keys($queues) as $i) {
                if (count($selected) >= self::TOTAL) {
                    return $selected;
                }

                $progress = $take($i) || $progress;
            }
        } while ($progress);

        return $selected;
    }

    /**
     * The tools that share a word with what is looked for, best first.
     *
     * @param list<ToolEntity> $tools
     * @return list<ToolEntity>
     */
    public function search(array $tools, string $query): array
    {
        $words = self::words($query);
        $matching = array_values(array_filter($tools, static fn (ToolEntity $tool): bool => array_intersect_key(
            self::words($tool->getConnection()->getConnector()->getName()->value . ' '
                . $tool->getRemoteName()->value . ' ' . $tool->getLabel() . ' '
                . $tool->getDescription()->value),
            $words
        ) !== []));

        return array_slice(self::rank($matching, $words), 0, self::FOUND);
    }

    /**
     * Tools ranked by how many words of the request their name, then their
     * description, share; the server's order among equals.
     *
     * @param list<ToolEntity> $tools
     * @param array<string,true> $words
     * @return list<ToolEntity>
     */
    private static function rank(array $tools, array $words): array
    {
        if ($words === []) {
            return $tools;
        }

        $scored = [];

        foreach ($tools as $position => $tool) {
            $name = self::words($tool->getRemoteName()->value . ' ' . $tool->getLabel());
            $description = self::words((string) $tool->getDescription()->value);

            $score = 3 * count(array_intersect_key($name, $words))
                + count(array_intersect_key($description, $words));

            $scored[] = [$score, $position, $tool];
        }

        usort($scored, fn(array $a, array $b) => $b[0] <=> $a[0] ?: $a[1] <=> $b[1]);

        return array_column($scored, 2);
    }

    /** Whether the request names the connector: "Mercury", "Google Drive". */
    private static function names(string $name, array $words): bool
    {
        $own = self::words($name);

        return $own !== [] && array_diff_key($own, $words) === [];
    }

    /**
     * Lowercase words of three letters or more, without stopwords, a plural
     * "s" dropped so "balances" meets "balance".
     *
     * @return array<string,true>
     */
    private static function words(string $text): array
    {
        $words = [];
        $text = (string) preg_replace('/([a-z])([A-Z])/', '$1 $2', $text);

        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [] as $word) {
            if (mb_strlen($word) < 3 || in_array($word, self::STOPWORDS, true)) {
                continue;
            }

            if (mb_strlen($word) > 4 && str_ends_with($word, 's') && !str_ends_with($word, 'ss')) {
                $word = mb_substr($word, 0, -1);
            }

            $words[$word] = true;
        }

        return $words;
    }

    private static function size(ToolEntity $tool): int
    {
        return strlen($tool->getToolKey()->value)
            + strlen((string) $tool->getDescription()->value)
            + strlen((string) json_encode($tool->getInputSchema()->orEmptyObject()));
    }
}
