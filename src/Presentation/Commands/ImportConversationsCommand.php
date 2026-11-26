<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Import\Infrastructure\Adapters\ChatGpt\ChatGptImportPackager;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptImportPlan;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptImportPlanner;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptImportPlanRow;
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

/**
 * Imports conversations exported from ChatGPT into the chat history of an
 * account, so that they can be reopened and continued in Portia.
 *
 *   php bin/console app:import:conversations <file-or-directory> --user=<e-mail> [--workspace=<id>] [--apply]
 *
 * Without --apply nothing is written: the command lists what it would do.
 * With --apply it queues an import job; the scheduled tasks create the
 * conversations in batches of 100, and a conversation already imported in
 * the workspace is never created twice.
 */
#[AsCommand(name: 'app:import:conversations')]
final class ImportConversationsCommand extends Command
{
    public function __construct(
        private UserRepositoryInterface $users,
        private ChatGptImportPlanner $planner,
        private ChatGptImportPackager $packager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Import ChatGPT conversations (ChatVault export) into the chat history of an account.')
            ->addArgument(
                'path',
                InputArgument::REQUIRED,
                'A conversation file (.json) or a directory of exported conversations.',
            )
            ->addOption(
                'user',
                null,
                InputOption::VALUE_REQUIRED,
                'E-mail of the account that will own the conversations.',
            )
            ->addOption(
                'workspace',
                null,
                InputOption::VALUE_REQUIRED,
                'Id of the workspace; the current workspace of the account otherwise.',
            )
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Queue the import; without it, nothing is written.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $email = trim((string) $input->getOption('user'));
        if ($email === '') {
            $output->writeln('<error>--user=<e-mail> is required.</error>');

            return Command::INVALID;
        }
        try {
            $user = $this->users->ofEmail(new Email($email));
            $workspaceId = trim((string) $input->getOption('workspace'));
            $workspace = $workspaceId === ''
                ? $user->getCurrentWorkspace()
                : $user->getWorkspaceById(new Id($workspaceId));
        } catch (Throwable $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        }
        if ($workspace === null) {
            $output->writeln('<error>The account has no current workspace: give one with --workspace.</error>');

            return Command::FAILURE;
        }

        $plan = $this->planner->plan((string) $input->getArgument('path'), $workspace, $user);
        if ($plan->rows === []) {
            $output->writeln('<error>No conversation file found under ' . $input->getArgument('path') . '.</error>');

            return Command::FAILURE;
        }
        $this->report($plan, $output);

        if (!$input->getOption('apply')) {
            $output->writeln('Dry run: nothing was written. Add --apply to queue the import.');

            return Command::SUCCESS;
        }
        if ($plan->importable() === []) {
            $output->writeln('Nothing to import: every conversation is already in the workspace.');

            return Command::SUCCESS;
        }
        $job = $this->packager->package($plan);
        $output->writeln(sprintf(
            '<info>Import job %s queued</info> with %d conversation(s) for %s in workspace %s. '
            . 'The scheduled tasks create them in batches of 100 (php cron.php runs them now).',
            $job->getId()->getValue()->toString(),
            count($plan->importable()),
            $email,
            $workspace->getId()->getValue()->toString(),
        ));

        return Command::SUCCESS;
    }

    private function report(ChatGptImportPlan $plan, OutputInterface $output): void
    {
        $output->writeln(sprintf(
            '%-18s %-6s %-7s %-6s %-5s %-7s  %s',
            'status',
            'kept',
            'dropped',
            'images',
            'links',
            'missing',
            'title (file)',
        ));
        foreach ($plan->rows as $row) {
            $output->writeln(sprintf(
                '%-18s %-6d %-7d %-6d %-5d %-7d  %s (%s)%s',
                $row->status,
                $row->count(ChatGptImportPlanRow::KEPT),
                $row->count(ChatGptImportPlanRow::DROPPED),
                $row->count(ChatGptImportPlanRow::IMAGES),
                $row->count(ChatGptImportPlanRow::LINKS),
                $row->count(ChatGptImportPlanRow::MISSING),
                $row->title !== '' ? $row->title : '-',
                basename($row->path),
                $row->detail !== '' ? ': ' . $row->detail : '',
            ));
        }
        $output->writeln(sprintf(
            '%d file(s): %d to import, %d already imported, %d invalid.',
            count($plan->rows),
            count($plan->importable()),
            $this->countWithStatus($plan, ChatGptImportPlan::ALREADY_IMPORTED),
            $this->countWithStatus($plan, ChatGptImportPlan::INVALID),
        ));
    }

    private function countWithStatus(ChatGptImportPlan $plan, string $status): int
    {
        return count(array_filter($plan->rows, static fn ($row): bool => $row->status === $status));
    }
}
