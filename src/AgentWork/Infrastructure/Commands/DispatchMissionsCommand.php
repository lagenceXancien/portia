<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Commands;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use AgentWork\Infrastructure\Temporal\MissionWorkflowInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Temporal\Client\WorkflowClient;
use Temporal\Client\ClientOptions;
use Temporal\Client\GRPC\ServiceClient;
use Temporal\Client\WorkflowOptions;
use Temporal\Exception\Client\WorkflowExecutionAlreadyStartedException;
final class DispatchMissionsCommand extends Command
{
    public function __construct(
        private MissionStore $store,
        private RuntimeProfile $profile,
        private \AgentWork\Application\MissionTriggers $triggers,
        private \AgentWork\Application\MissionCleanup $cleanup,
        private ?\AgentWork\Application\MissionSourceEvents $sourceEvents = null,
        private ?\AgentWork\Application\MissionNotifications $notifications = null,
        private ?\AgentWork\Application\MissionDocumentCleanup $documents = null,
        private ?\AgentWork\Application\MissionRetention $retention = null,
        private ?\AgentWork\Application\MissionObservability $observability = null,
        private ?\AgentWork\Application\MissionVaultOperations $vaults = null,
        private ?\AgentWork\Application\AgentMemories $memories = null,
        private ?\AgentWork\Application\ReminderNotices $reminders = null,
    ) {
        parent::__construct('app:missions:dispatch');
    }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->store->consumeInbox();
        $this->memories?->expire();
        $this->vaults?->dispatch();
        foreach ($this->store->due('preparation', 100) as $preparation) { $this->store->delete($preparation['id']); }
        $this->retention?->dispatch();
        $this->cleanup->dispatch();
        $this->documents?->dispatch();
        $this->sourceEvents?->reconcile();
        $this->triggers->dispatch();
        $this->notifications?->dispatch();
        $this->reminders?->dispatch();
        $runs = $this->store->due('run', 100);
        if ($runs === []) { $this->observability?->sample(); $output->writeln('No mission workflows due.'); return Command::SUCCESS; }
        $service = ServiceClient::create((string) env('TEMPORAL_ADDRESS', '127.0.0.1:7233'))
            ->withContext(\Temporal\Client\GRPC\Context::default()->withTimeout(10));
        $client = WorkflowClient::create($service,
            (new ClientOptions())->withNamespace((string) env('TEMPORAL_NAMESPACE', 'default')));
        $started = 0;
        try { foreach ($runs as $run) {
            $stub = $client->newWorkflowStub(MissionWorkflowInterface::class, WorkflowOptions::new()
                ->withWorkflowId('agent-work-' . $run['id'])
                // Un travail repris après son arrêt réutilise l'identifiant de son workflow terminé : par défaut, Temporal
                // ne le permet qu'après un échec, et « Reprendre » restait en file pour toujours (recette 26/09).
                ->withWorkflowIdReusePolicy(\Temporal\Common\IdReusePolicy::AllowDuplicate)->withTaskQueue((string) env('AGENT_WORK_TASK_QUEUE', 'avatawork-missions-v1')));
            try { $client->start($stub, $run['id'], (int) $this->profile->get('poll_seconds', 5)); ++$started; }
            catch (WorkflowExecutionAlreadyStartedException) {}
        } } finally { $service->close(); }
        $output->writeln('Mission workflows started: ' . $started);
        $this->observability?->sample();
        return Command::SUCCESS;
    }
}
