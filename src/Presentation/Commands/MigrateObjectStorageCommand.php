<?php

declare(strict_types=1);

namespace Presentation\Commands;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use File\Infrastructure\ObjectStorageMigrationService;
use Shared\Infrastructure\FileSystem\ObjectStorage\FileCopier;
use Shared\Infrastructure\FileSystem\ObjectStorage\MigrationJournal;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:storage:migrate',
    description: 'Copies the files of the local disk to the object storage (or back), with proof.',
)]
final class MigrateObjectStorageCommand extends Command
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ObjectStorageMigrationService $migration,
        #[Inject('config.dirs.log')]
        private string $logDirectory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('execute', null, InputOption::VALUE_NONE, 'Copy the files. Without it, nothing is written.')
            ->addOption(
                'delete-source',
                null,
                InputOption::VALUE_NONE,
                'Delete each source file once its copy is proven. Requires --execute.',
            )
            ->addOption(
                'direction',
                null,
                InputOption::VALUE_REQUIRED,
                'to-s3 (local disk to object storage) or to-local (rollback).',
                ObjectStorageMigrationService::TO_OBJECT_STORAGE,
            )
            ->addOption(
                'area',
                null,
                InputOption::VALUE_REQUIRED,
                'uploads, private-uploads, private-embeddings or all.',
                'all',
            )
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of files per area; 0 for all.', '0')
            ->addOption('journal', null, InputOption::VALUE_REQUIRED, 'Path of the journal file.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $options = $this->options($input);
        $areas = $this->areas((string) $input->getOption('area'));
        if ($options === null || $areas === []) {
            $output->writeln('Invalid --direction, --area or --delete-source without --execute.');

            return Command::INVALID;
        }

        $journal = new MigrationJournal((string) ($input->getOption('journal') ?: $this->defaultJournal()));
        foreach ($areas as $area) {
            $this->migration->migrate($area, $options, $this->entityManager->getConnection(), $journal);
        }

        $unresolved = $this->unresolved($options, $journal);
        $this->summary($output, $journal, $options['execute'], $unresolved);

        $failed = $journal->count(FileCopier::FAILED) + $journal->count(FileCopier::CONFLICT) + $unresolved;

        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * File records left behind: their file was not in the source.
     *
     * @param array{direction: string, execute: bool, delete_source: bool, limit: int} $options
     */
    private function unresolved(array $options, MigrationJournal $journal): int
    {
        if (!$options['execute'] || $options['limit'] > 0) {
            return 0;
        }

        $keys = $this->migration->unresolved($options['direction'], $this->entityManager->getConnection());
        foreach ($keys as $key) {
            $journal->record('unresolved', ['area' => 'uploads', 'path' => $key]);
        }

        return count($keys);
    }

    private function summary(OutputInterface $output, MigrationJournal $journal, bool $executed, int $unresolved): void
    {
        foreach ($journal->counts() as $status => $count) {
            $output->writeln(sprintf('%-10s %d file(s)', $status, $count));
        }

        $output->writeln($executed ? 'Mode: execution.' : 'Mode: simulation, nothing was written.');
        $output->writeln('Journal: ' . $journal->path());
        if ($unresolved > 0) {
            $output->writeln($unresolved . ' file record(s) have no file in the source: see the journal.');
        }
    }

    /** @return array{direction: string, execute: bool, delete_source: bool, limit: int}|null */
    private function options(InputInterface $input): ?array
    {
        $options = [
            'direction' => (string) $input->getOption('direction'),
            'execute' => (bool) $input->getOption('execute'),
            'delete_source' => (bool) $input->getOption('delete-source'),
            'limit' => max(0, (int) $input->getOption('limit')),
        ];

        $directions = [ObjectStorageMigrationService::TO_OBJECT_STORAGE, ObjectStorageMigrationService::TO_LOCAL_DISK];
        if (!in_array($options['direction'], $directions, true)) {
            return null;
        }

        return $options['delete_source'] && !$options['execute'] ? null : $options;
    }

    /** @return list<string> */
    private function areas(string $area): array
    {
        if ($area === 'all') {
            return ObjectStorageMigrationService::AREAS;
        }

        return in_array($area, ObjectStorageMigrationService::AREAS, true) ? [$area] : [];
    }

    private function defaultJournal(): string
    {
        return rtrim($this->logDirectory, '/') . '/storage-migration-'
            . (new DateTimeImmutable())->format('Ymd-His') . '.jsonl';
    }
}
