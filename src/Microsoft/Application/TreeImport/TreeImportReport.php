<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

/** The lines of a run, one per folder of the tree, in tree order. */
final class TreeImportReport
{
    /** @var list<TreeImportLine> */
    private array $lines = [];

    public function add(TreeImportLine $line): void
    {
        $this->lines[] = $line;
    }

    /** @return list<TreeImportLine> */
    public function lines(): array
    {
        return $this->lines;
    }

    public function hasProblems(): bool
    {
        foreach ($this->lines as $line) {
            if ($line->isProblem()) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, int> How many lines carry each folder status */
    public function folderCounts(): array
    {
        $counts = [];
        foreach ($this->lines as $line) {
            $counts[$line->folder] = ($counts[$line->folder] ?? 0) + 1;
        }

        return $counts;
    }

    /** @return array<string, int> How many lines carry each binding status */
    public function bindingCounts(): array
    {
        $counts = [];
        foreach ($this->lines as $line) {
            $counts[$line->binding] = ($counts[$line->binding] ?? 0) + 1;
        }

        return $counts;
    }

    /** @return array<string, mixed> What the screen shows after a run */
    public function toArray(TreeImportMode $mode): array
    {
        return [
            'mode' => $mode->value,
            'problems' => $this->hasProblems(),
            'folders' => $this->folderCounts(),
            'bindings' => $this->bindingCounts(),
            'lines' => array_map(static fn (TreeImportLine $line): array => $line->toArray(), $this->lines),
        ];
    }
}
