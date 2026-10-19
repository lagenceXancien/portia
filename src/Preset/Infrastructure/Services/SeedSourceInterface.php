<?php

declare(strict_types=1);

namespace Preset\Infrastructure\Services;

/**
 * A set of starter content that does not ship in data/seeds -- typically a
 * plugin's catalogue. It shows up among the Starter content sets, is browsed
 * on the same page, and is imported entry by entry like any other set.
 *
 * Browse-and-pick only: a source is never part of "import everything", in
 * the admin, the installer or the CLI. A plugin may offer thousands of
 * entries, and importing all of them is never what anyone means.
 */
interface SeedSourceInterface
{
    /** Unique among sets; also the set page's URL segment. */
    public function key(): string;

    public function label(): string;

    public function description(): string;

    /**
     * What the set holds, shaped like SeedCatalog::entries() -- id, title,
     * description, group, available -- plus an optional `image` URL shown
     * as the entry's avatar.
     *
     * @return array<int,array<string,mixed>>
     */
    public function entries(): array;

    /**
     * The ids of the entries this installation already has.
     *
     * @return string[]
     */
    public function importedIds(): array;

    /**
     * Import the chosen entries, or all of them when null.
     *
     * @param null|string[] $ids
     * @return array{
     *     created: int, updated: int, skipped: int, unavailable: int,
     *     failed: int, error: ?string
     * }
     */
    public function import(?array $ids): array;
}
