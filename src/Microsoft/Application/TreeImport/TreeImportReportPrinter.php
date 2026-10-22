<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Symfony\Component\Console\Output\OutputInterface;

/** The report as the console shows it: one line per folder, then the counts. */
final class TreeImportReportPrinter
{
    public function print(TreeImportReport $report, OutputInterface $output): void
    {
        $output->writeln('');
        $output->writeln(sprintf('%-10s %-14s %-40s %s', 'folder', 'binding', 'folder path', 'SharePoint path'));
        foreach ($report->lines() as $line) {
            $output->writeln(sprintf(
                '%-10s %-14s %-40s %s%s',
                $line->folder,
                $line->binding,
                mb_substr($line->label, 0, 40),
                $line->sharePointPath,
                $line->detail !== '' ? '  <- ' . $line->detail : '',
            ));
        }
        $output->writeln(sprintf(
            'Folders: %s. Bindings: %s.',
            $this->counts($report->folderCounts()),
            $this->counts($report->bindingCounts()),
        ));
    }

    /** @param array<string, int> $counts */
    private function counts(array $counts): string
    {
        $parts = [];
        foreach ($counts as $status => $count) {
            $parts[] = $count . ' ' . $status;
        }

        return $parts === [] ? 'none' : implode(', ', $parts);
    }
}
