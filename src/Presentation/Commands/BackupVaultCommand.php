<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\Backup\BackupVault;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\ObjectStorage\S3ClientFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(
    name: 'app:backup:vault',
    description: 'Stores, fetches or lists encrypted backups in the off-site bucket.',
)]
final class BackupVaultCommand extends Command
{
    /** @param array<string, mixed> $backup The "config.backup" array. */
    public function __construct(
        private S3ClientFactory $clients,
        #[Inject('config.backup')]
        private array $backup,
        #[Inject('config.environment')]
        private string $environment,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'action',
                InputArgument::REQUIRED,
                'store (reads standard input), fetch (writes standard output) or list.',
            )
            ->addArgument('name', InputArgument::OPTIONAL, 'Backup name: <timestamp>/<artifact>.', '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Standard output carries the backup itself when fetching: messages
        // go to the error output.
        $messages = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        try {
            $vault = new BackupVault(
                new ObjectStorageConfiguration($this->backup),
                $this->clients,
                $this->environment,
            );

            return $this->perform(
                $vault,
                (string) $input->getArgument('action'),
                (string) $input->getArgument('name'),
                $output,
                $messages,
            );
        } catch (Throwable $exception) {
            $messages->writeln('ERROR: ' . substr($exception->getMessage(), 0, 300));

            return Command::FAILURE;
        }
    }

    private function perform(
        BackupVault $vault,
        string $action,
        string $name,
        OutputInterface $output,
        OutputInterface $messages,
    ): int {
        if ($action === 'store') {
            $messages->writeln('stored ' . $name . ' ' . $vault->store($name, STDIN) . ' bytes');

            return Command::SUCCESS;
        }

        if ($action === 'fetch') {
            $messages->writeln('fetched ' . $name . ' ' . $vault->fetch($name, STDOUT) . ' bytes');

            return Command::SUCCESS;
        }

        if ($action !== 'list') {
            $messages->writeln('ERROR: unknown action, expected store, fetch or list.');

            return Command::INVALID;
        }

        foreach ($vault->list() as $object => $size) {
            $output->writeln($object . "\t" . $size);
        }

        return Command::SUCCESS;
    }
}
