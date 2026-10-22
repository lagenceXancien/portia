<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Microsoft\Application\TreeImport\TreeImportMode;
use Microsoft\Application\TreeImport\TreeImportPreparation;
use Microsoft\Application\TreeImport\TreeImportReportPrinter;
use Microsoft\Application\TreeImport\WorkFolderTreeImporter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Builds a validated folder tree in a workspace and binds each folder to
 * its SharePoint folder, without subfolders.
 *
 *   php bin/console app:work-folder:import-tree <workspace id> <tree.json> --as=<e-mail> [--apply] [--sync]
 *
 * Without --apply nothing is written: the report says, for every folder,
 * whether it would be created or reused, bound or already bound, or why
 * it cannot be bound. The same file can be given again: a folder is found
 * by its parent and its name, and a binding by its path.
 */
#[AsCommand(name: 'app:work-folder:import-tree')]
final class ImportWorkFolderTreeCommand extends Command
{
    public function __construct(
        private TreeImportPreparation $preparation,
        private WorkFolderTreeImporter $importer,
        private TreeImportReportPrinter $printer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Build a validated folder tree in a workspace and bind each folder to SharePoint.')
            ->addArgument('workspace', InputArgument::REQUIRED, 'Id of the workspace.')
            ->addArgument('file', InputArgument::REQUIRED, 'JSON file of the tree (site, drive, folders).')
            ->addOption(
                'as',
                null,
                InputOption::VALUE_REQUIRED,
                'E-mail of the workspace owner whose Microsoft account is linked.',
            )
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Create and bind; without it, nothing is written.')
            ->addOption(
                'sync',
                null,
                InputOption::VALUE_NONE,
                'With --apply: create the source of each binding and run its first sync.',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $context = $this->preparation->prepare(
                (string) $input->getArgument('file'),
                (string) $input->getArgument('workspace'),
                (string) $input->getOption('as'),
            );
        } catch (Throwable $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::INVALID;
        }

        $mode = $this->mode($input, $output);
        $log = static function (string $line) use ($output): void {
            $output->writeln(sprintf('[%s] %s', date('H:i:s'), $line));
        };
        $report = $this->importer->run($context, $mode, $log);
        $this->printer->print($report, $output);

        if ($mode === TreeImportMode::DRY_RUN) {
            $output->writeln('Dry run: nothing was written. Add --apply to create and bind the folders.');
        }
        if ($report->hasProblems()) {
            $output->writeln('<error>Some folders could not be bound: see the lines marked blocked or error.</error>');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function mode(InputInterface $input, OutputInterface $output): TreeImportMode
    {
        if (!$input->getOption('apply')) {
            if ($input->getOption('sync')) {
                $output->writeln('<comment>--sync is ignored without --apply.</comment>');
            }

            return TreeImportMode::DRY_RUN;
        }

        return $input->getOption('sync') ? TreeImportMode::APPLY_AND_SYNC : TreeImportMode::APPLY;
    }
}
