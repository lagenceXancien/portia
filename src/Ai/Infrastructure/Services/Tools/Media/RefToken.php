<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools\Media;

/**
 * The short token a model addresses a voice or a stored file by.
 *
 * It used to be the head of the id, which reads well and is wrong. These ids
 * are UUIDv7 with a sequential tail: rows written in one batch -- an imported
 * provider voice list, the files of a single turn -- share everything but the
 * last few characters. Eight characters of the head therefore names a *batch*,
 * not a row, and the catalogues resolved it by taking the first match. Asking
 * for the sixth voice in a list of twelve returned the first.
 *
 * A digest has no such structure: it spreads ids that differ anywhere across
 * the whole token, so eight characters distinguish them wherever they differ.
 * Verified against this codebase's data -- every voice and every file has its
 * own token.
 *
 * It is deliberately derived from the id alone. MediaResult and
 * AbstractMediaTool mint references without ever seeing the list they will be
 * read beside, so a token that depended on the set -- a position, or a prefix
 * grown until it were unique -- would not agree with itself between the two.
 *
 * Not a checksum and not a secret: md5 is chosen for being short and evenly
 * spread, and nothing here depends on it being hard to reverse.
 */
final class RefToken
{
    /** Enough to separate every row in practice, short enough to retype. */
    private const LENGTH = 8;

    /** The token for an id, hyphenated or not. */
    public static function of(string $id): string
    {
        return substr(
            md5(strtolower(str_replace('-', '', trim($id)))),
            0,
            self::LENGTH
        );
    }

    /**
     * Whether what the model wrote names this id.
     *
     * Tolerant in the one direction that is safe: the token, or the id itself
     * in either spelling. Never a prefix -- that is the bug this replaces.
     */
    public static function matches(string $id, string $needle): bool
    {
        $bare = strtolower(str_replace('-', '', trim($id)));
        $needle = strtolower(str_replace('-', '', trim($needle)));

        return $needle !== ''
            && ($needle === $bare || $needle === self::of($id));
    }
}
