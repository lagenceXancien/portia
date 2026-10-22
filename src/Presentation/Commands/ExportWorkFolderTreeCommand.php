<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Microsoft\Application\TreeImport\SharePointTreeExporter;
use Microsoft\Application\TreeImport\SharePointWorkspaceConnectionLocator;
use Microsoft\Application\TreeImport\TreeDefinition;
use Shared\Domain\ValueObjects\Id;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/**
 * Writes the skeleton of a tree file from the library connected in a
 * workspace, to be validated before app:work-folder:import-tree reads it.
 *
 *   php bin/console app:work-folder:export-tree <workspace id> --as=<e-mail>
 *       [--site=…] [--drive=…] [--root=/Clients] [--depth=6] [--output=tree.json]
 *
 * Nothing is written in Portia: the command only reads SharePoint through
 * the connection of the workspace and the Microsoft identity of --as.
 */
#[AsCommand(name: 'app:work-folder:export-tree')]
final class ExportWorkFolderTreeCommand extends Command
{
    public function __construct(
        private WorkspaceRepositoryInterface $workspaces,
        private UserRepositoryInterface $users,
        private SharePointWorkspaceConnectionLocator $locator,
        private SharePointTreeExporter $exporter,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Write the skeleton of a folder tree file from the SharePoint library of a workspace.')
            ->addArgument('workspace', InputArgument::REQUIRED, 'Id of the workspace.')
            ->addOption('as', null, InputOption::VALUE_REQUIRED, 'E-mail of a member with a linked Microsoft account.')
            ->addOption(
                'site',
                null,
                InputOption::VALUE_REQUIRED,
                'URL or id of the site; the only connected site otherwise.',
            )
            ->addOption(
                'drive',
                null,
                InputOption::VALUE_REQUIRED,
                'Id of the library; the one selected for the site otherwise.',
            )
            ->addOption('root', null, InputOption::VALUE_REQUIRED, 'Folder whose children are the clients.', '/')
            ->addOption('depth', null, InputOption::VALUE_REQUIRED, 'Levels read below the root.', '6')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'File to write; the standard output otherwise.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $workspace = $this->workspaces->ofId(new Id((string) $input->getArgument('workspace')));
            $operator = $this->users->ofEmail(new Email(trim((string) $input->getOption('as'))));
            $hints = new TreeDefinition(
                (string) $input->getOption('site'),
                (string) $input->getOption('drive'),
                [],
            );
            $target = $this->locator->locate($hints, $workspace, $operator);
            $root = (string) $input->getOption('root');
            $tree = $this->exporter->export($target, $root, (int) $input->getOption('depth'));
        } catch (Throwable $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::INVALID;
        }

        $json = (string) json_encode($tree, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $file = (string) $input->getOption('output');
        if ($file === '') {
            $output->writeln($json);

            return Command::SUCCESS;
        }
        if (file_put_contents($file, $json . "\n") === false) {
            $output->writeln('<error>The file ' . $file . ' cannot be written.</error>');

            return Command::FAILURE;
        }
        $output->writeln(sprintf(
            '%d folder(s) written to %s from %s, library "%s". Remove what must not become a folder, then validate.',
            $this->count($tree['folders']),
            $file,
            $target->site->getWebUrl(),
            $target->drive->getDisplayName(),
        ));

        return Command::SUCCESS;
    }

    /** @param list<array<string, mixed>> $nodes */
    private function count(array $nodes): int
    {
        $count = 0;
        foreach ($nodes as $node) {
            $count += 1 + $this->count($node['children'] ?? []);
        }

        return $count;
    }
}
