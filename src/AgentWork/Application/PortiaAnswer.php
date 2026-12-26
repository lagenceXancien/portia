<?php

declare(strict_types=1);

namespace AgentWork\Application;

/**
 * What an Agent reads of Portia's own API. That API answers its pages: a picture's address for every person, every
 * right in detail, times in seconds, the whole text of each document of a list. An Agent pays for each word at every
 * step that follows (24/12, measured: a third of what the trials read said nothing).
 */
final class PortiaAnswer
{
    /** Beyond this, the texts of a list are shortened: each is read whole on its own. */
    private const LONG_LIST = 12000;
    private const LONG_TEXT = 500;
    private const LIMIT = 60000;
    /** An address past these comes without its fields: a closer search gives them. */
    private const DETAILED = 15;
    /** What an editor's page sends beside a document's text. */
    private const PAGE_FIELDS = ['editor_value', 'base_editor_value', 'editor_version', 'tab_id'];

    /**
     * @param bool $whole the texts of a long list too, as the Agent asked
     * @param int $page of an answer too long for one reading, from 1
     */
    public static function read(string $json, PortiaAccess $access, string $zone, bool $whole, int $page = 1): string
    {
        $data = json_decode($json);
        if ($data === null) {
            return self::cut($json, $page);
        }
        $data = $access->closes('documents') ? self::withoutDocuments($data) : $data;
        $data = self::light($data, new \DateTimeZone($zone));
        $text = self::json($data);

        return self::cut(
            $whole || strlen($text) <= self::LONG_LIST ? $text : self::json(self::shortened($data, false)),
            $page,
        );
    }

    /**
     * The addresses a search found, one a line: « POST /api/… · Create Task · title* max:255; due_at ».
     *
     * @param list<array{path:string,method:string,what:string,fields?:array<string,string>}> $found
     */
    public static function addresses(array $found): string
    {
        $lines = [];
        foreach ($found as $rank => $one) {
            $fields = [];
            foreach (array_diff_key($one['fields'] ?? [], array_flip(self::PAGE_FIELDS)) as $name => $rule) {
                $rules = explode('|', $rule);
                // A text that may be left out is the rule: only what differs is said.
                $said = array_diff($rules, ['required', 'sometimes', 'nullable', 'string']);
                $mark = in_array('required', $rules, true) ? '*' : '';
                $fields[] = rtrim($name . $mark . ' ' . implode(' ', $said), ' ,');
            }
            $lines[] = $one['method'] . ' ' . $one['path'] . ' · ' . $one['what'] . match (true) {
                $fields === [] => '',
                $rank < self::DETAILED => ' · ' . implode('; ', $fields),
                default => ' · …',
            };
        }

        return $lines === [] ? 'Rien ne correspond : essaie d’autres mots anglais.' : implode("\n", $lines);
    }

    /** The answer to a change, for the Agent that has just sent its texts: their beginning shows they are kept. */
    public static function asSent(string $json): string
    {
        $data = json_decode($json);

        return $data === null ? $json : self::json(self::shortened($data, true));
    }

    /** Accents as letters, not \u00e9: the Agent copied the escapes into what the person read (15/11). */
    private static function json(mixed $data): string
    {
        return (string) json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }

    private static function light(mixed $data, \DateTimeZone $zone): mixed
    {
        if (is_array($data)) {
            return array_map(static fn (mixed $value): mixed => self::light($value, $zone), $data);
        }
        if (!is_object($data)) {
            return $data;
        }
        // Only a page needs these: a picture, a name in pieces, each right beside the role that sums them up.
        $pages = ['avatar', ...(isset($data->name) ? ['first_name', 'last_name'] : []),
            ...(isset($data->effective_role) ? ['capabilities'] : []),
            // The text again, cut in blocks: the Agent corrected them one by one instead of the text (25/12).
            ...(isset($data->content, $data->editor->value) ? ['editor'] : [])];
        $kept = new \stdClass();
        foreach (array_diff_key(get_object_vars($data), array_flip($pages)) as $key => $value) {
            // Seconds since 1970 say nothing to anyone: the day and the hour where the person is.
            $kept->{$key} = is_int($value) && $value > 100000000 && str_ends_with((string) $key, '_at')
                ? (new \DateTimeImmutable('@' . $value))->setTimezone($zone)->format('Y-m-d\TH:iP')
                : self::light($value, $zone);
        }

        return $kept;
    }

    /** Long texts give their beginning: those of the items of a list, or all of them. */
    private static function shortened(mixed $data, bool $all): mixed
    {
        if (is_string($data) && $all && mb_strlen($data) > self::LONG_TEXT) {
            return mb_substr($data, 0, 200) . '… [' . mb_strlen($data) . ' caractères en tout]';
        }
        if (is_array($data)) {
            return array_map(static fn (mixed $value): mixed => self::shortened($value, true), $data);
        }
        if (!is_object($data)) {
            return $data;
        }
        foreach (get_object_vars($data) as $key => $value) {
            $data->{$key} = self::shortened($value, $all);
        }

        return $data;
    }

    /** A long answer is read page after page (B6, 25/12): nothing of it is out of reach. */
    private static function cut(string $text, int $page): string
    {
        $pages = (int) ceil(mb_strlen($text) / self::LIMIT);
        if ($pages <= 1) {
            return $text;
        }
        $page = max(1, min($page, $pages));

        return mb_substr($text, ($page - 1) * self::LIMIT, self::LIMIT) . "\n[page " . $page . ' sur ' . $pages
            . ($page < $pages ? ' : la suite avec page=' . ($page + 1) . ', ou resserre la demande avec query]' : ']');
    }

    /** The search and the library answer with whole documents whatever their address: only their title shows. */
    private static function withoutDocuments(mixed $data): mixed
    {
        if (is_object($data) && ($data->object ?? null) === 'document') {
            return (object) [
                'object' => 'document',
                'id' => $data->id ?? null,
                'title' => $data->title ?? null,
                'closed' => true,
            ];
        }
        if (!is_object($data) && !is_array($data)) {
            return $data;
        }
        foreach ($data as &$value) {
            $value = self::withoutDocuments($value);
        }

        return $data;
    }
}
