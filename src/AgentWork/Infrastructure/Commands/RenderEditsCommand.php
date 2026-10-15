<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Commands;
use AgentWork\Application\MissionMedia;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
/**
 * Renders the Agents' edits outside their 5-minute passes (t15, 30/09): a minute of film takes about
 * three at 1080p on the recette server. Without this service, edits are rendered on the spot as before.
 */
final class RenderEditsCommand extends Command
{
    public function __construct(private MissionMedia $media, private EntityManagerInterface $em) { parent::__construct('app:missions:renders'); }
    protected function configure(): void { $this->addOption('once', null, InputOption::VALUE_NONE); }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $until = time() + 3600; // a fresh process every hour: systemd starts it again
        do {
            try { $worked = $this->media->renderNext(); }
            catch (\Throwable $error) { error_log('render worker: ' . $error->getMessage()); $worked = false; }
            $this->em->clear();
            if (!$worked && !$input->getOption('once')) { sleep(3); }
        } while (!$input->getOption('once') && time() < $until);
        return Command::SUCCESS;
    }
}
