<?php

declare(strict_types=1);

namespace Composio\Application;

use Easy\Container\Attributes\Inject;

/**
 * Whether an action only reads, or changes something on the other side.
 *
 * Three sources, in this order: what an operator decided for this exact
 * action, then what Composio itself says through its `readOnlyHint` tag, and
 * only failing both, the verb in the name — `GMAIL_FETCH_EMAILS` reads,
 * `GMAIL_SEND_EMAIL` does not.
 *
 * The tag was found by reading the live catalogue, after this class had been
 * written on the belief that Composio published nothing of the sort. Measured
 * against two hundred real actions, the verb alone agreed with the tag on
 * 188 of them and never once opened an action that writes — but it needlessly
 * refused twelve, among them NOTION_QUERY_DATABASE and SLACK_API_TEST.
 *
 * The doubt leans the safe way: anything unrecognised counts as writing. A
 * read wrongly classified is merely unavailable; a write wrongly classified
 * sends an e-mail nobody asked for.
 *
 * A per-action override in the administration screen is what will make this
 * exact rather than merely careful. Until then the heuristic decides alone.
 */
final class ComposioActionKind
{
    /**
     * Verbs that only observe. Matched on whole words in the slug, so
     * `LIST_LABELS` reads while `CREATE_LIST` does not.
     *
     * @var list<string>
     */
    private const READING_VERBS = [
        'GET', 'LIST', 'FETCH', 'SEARCH', 'READ', 'FIND', 'RETRIEVE',
        'DOWNLOAD', 'EXPORT', 'CHECK', 'COUNT', 'LOOKUP', 'VIEW',
    ];

    /** @param null|array<string,mixed> $overrides */
    public function __construct(
        #[Inject('option.composio.actions')]
        private ?array $overrides = null,
    ) {
    }

    /**
     * @param null|bool $published what Composio says, when it says anything
     */
    public function isReadOnly(string $slug, ?bool $published = null): bool
    {
        $decided = $this->override($slug);

        if ($decided !== null) {
            return $decided;
        }

        if ($published !== null) {
            return $published;
        }

        $words = preg_split('/[^A-Za-z0-9]+/', strtoupper(trim($slug))) ?: [];

        foreach ($words as $index => $word) {
            if (!in_array($word, self::READING_VERBS, true)) {
                continue;
            }

            // The verb has to lead the action, not sit inside its object:
            // `GET_MESSAGE` reads, `MARK_MESSAGE_GET_READ` is not a read.
            // The first word is the toolkit, so the verb follows it.
            if ($index <= 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * What an operator decided for this exact action, if anything.
     *
     * Only an explicit `read` opens an action the heuristic refused; any
     * other written value keeps it on the writing side, so a typo in the
     * administration screen cannot quietly loosen anything.
     */
    private function override(string $slug): ?bool
    {
        $slug = strtoupper(trim($slug));

        foreach ($this->overrides ?? [] as $key => $value) {
            if (strtoupper(trim((string) $key)) !== $slug) {
                continue;
            }

            $kind = is_array($value) ? ($value['kind'] ?? null) : $value;

            return is_string($kind) && strtolower(trim($kind)) === 'read';
        }

        return null;
    }
}
