<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Commands;

use Microsoft\Application\SharePoint\SharePointBindingFollower;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Asks SharePoint about the bound folders now, without waiting for the
 * cron (AX Brain and SharePoint, lot 7): what was renamed, moved or lost.
 */
final class FollowSharePointChangesCommand extends Command
{
    public function __construct(private SharePointBindingFollower $follower)
    {
        parent::__construct('app:sharepoint:follow');
    }

    protected function configure(): void
    {
        $this->setDescription('Follow the renames, moves and disappearances of the bound SharePoint folders.');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'How many bindings to ask about.', '200');
        $this->addOption(
            'all',
            null,
            InputOption::VALUE_NONE,
            'Ask about every binding, even one followed less than an hour ago.',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = max(1, (int) $input->getOption('limit'));
        $counts = $this->follower->followBatch($limit, $input->getOption('all') ? 'PT0S' : 'PT1H');
        if ($counts === []) {
            $output->writeln('No binding to follow.');

            return Command::SUCCESS;
        }
        foreach ($counts as $outcome => $count) {
            $output->writeln(sprintf('%-10s %d', $outcome, $count));
        }

        return Command::SUCCESS;
    }
}
