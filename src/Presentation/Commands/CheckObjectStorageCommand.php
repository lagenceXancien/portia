<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Shared\Infrastructure\FileSystem\ObjectStorage\BucketInspector;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\ObjectStorage\S3ClientFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:storage:check',
    description: 'Checks that the object storage bucket is reachable, private and encrypted.',
)]
final class CheckObjectStorageCommand extends Command
{
    public function __construct(
        private ObjectStorageConfiguration $configuration,
        private S3ClientFactory $clients,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'create-bucket',
            null,
            InputOption::VALUE_NONE,
            'Create the bucket when it does not exist (local acceptance environment).',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->configuration->usesObjectStorage()) {
            $output->writeln('STORAGE_DRIVER is "local": there is no bucket to check.');

            return Command::SUCCESS;
        }

        $inspector = new BucketInspector($this->configuration, $this->clients);
        if ($input->getOption('create-bucket') && $inspector->createBucket()) {
            $output->writeln('Bucket ' . $this->configuration->bucket . ' created.');
        }

        $failed = false;
        foreach ($inspector->report() as $line) {
            $failed = $failed || $line['status'] === BucketInspector::FAILED;
            $output->writeln(sprintf('%-8s %-20s %s', strtoupper($line['status']), $line['check'], $line['detail']));
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
