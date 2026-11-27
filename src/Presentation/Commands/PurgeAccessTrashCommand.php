<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Access\Application\Services\TrashPurge;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** By hand; the cron empties the trash on its own (PurgeTrash). */
#[AsCommand(name: 'app:access:purge-trash')]
final class PurgeAccessTrashCommand extends Command
{
    public function __construct(private TrashPurge $purge)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $counts = $this->purge->due();
        foreach ($counts as $type => $count) {
            $output->writeln(sprintf('%s: %d', $type, $count));
        }
        $output->writeln(sprintf('<info>Purged %d resource(s).</info>', array_sum($counts)));

        return Command::SUCCESS;
    }
}
