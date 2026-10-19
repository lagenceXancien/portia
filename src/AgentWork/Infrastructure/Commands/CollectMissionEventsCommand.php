<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Commands;
use AgentWork\Application\MissionAccess;
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
final class CollectMissionEventsCommand extends Command
{
    public function __construct(private MissionStore $store, private AgentsClient $client, private MissionAccess $access, private RuntimeProfile $profile, private ?\AgentWork\Infrastructure\Anthropic\ManagedAgentsClient $claude = null) { parent::__construct('app:missions:events'); }
    protected function configure(): void { $this->addOption('once', null, InputOption::VALUE_NONE); }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        do {
            $worked = false;
            foreach ($this->profile->get('workspace_ids', []) as $workspace) {
                foreach ($this->store->all('mission', $workspace) as $mission) {
                    if (empty($mission['payload']['session_id']) || !in_array($mission['status'], ['running', 'waiting_user', 'waiting_approval'], true) || !$this->profile->enabled($workspace)) { continue; }
                    $job = $this->store->create('stream', $workspace, $mission['owner_id'], $mission['payload']['session_id'], [], $mission['id'], 'active');
                    $lease = $this->store->claim($job['id'], 30); if (!$lease) { continue; }
                    $worked = true;
                    try {
                        $this->access->audience($mission);
                        $provider = \AgentWork\Domain\Provider::mission($mission);
                        $client = $provider === \AgentWork\Domain\Provider::ANTHROPIC ? $this->claude : $this->client;
                        if (!$client) { throw new \RuntimeException('Provider unavailable'); }
                        $client->streamEvents($mission['payload']['session_id'], function ($event) use ($mission, $provider) {
                            $fresh = $this->store->get($mission['id']);
                            if ($fresh['payload']['context_revoked'] || ($fresh['payload']['cancel_requested'] ?? false) || $fresh['payload']['session_id'] !== $mission['payload']['session_id']) { throw new \RuntimeException('Stream revoked'); }
                            $this->access->audience($fresh);
                            if ($provider === \AgentWork\Domain\Provider::ANTHROPIC) {
                                if (($event['type'] ?? '') !== 'event_delta' || ($event['delta']['content']['type'] ?? '') !== 'text') { return; }
                                $event = ['type' => 'response.output_text.delta', 'item_id' => $event['event_id'],
                                    'content_index' => $event['delta']['index'], 'delta' => $event['delta']['content']['text']];
                            }
                            $safe = array_intersect_key($event, array_flip(['type', 'turn_id', 'subagent_id', 'item_id', 'output_index', 'content_index', 'delta']));
                            if (($event['type'] ?? '') === 'agent.session.environment.failed') { $fresh['payload']['technical_restart_required'] = true; $fresh = $this->store->save($fresh); }
                            // Le fournisseur diffuse aussi la sortie d'une commande
                            // et le résumé de son raisonnement. On ne devine pas le
                            // nom exact de chaque événement : tout ce qui finit par
                            // `.delta` et porte un item passe, borné, et l'affichage
                            // décide quoi en faire.
                            if (!str_ends_with((string) ($safe['type'] ?? ''), '.delta')) { unset($safe['delta']); }
                            elseif (is_string($safe['delta'] ?? null)) { $safe['delta'] = mb_substr($safe['delta'], 0, 2000); }
                            $this->store->appendEvent($fresh['id'], 'mission.live', $safe);
                        });
                        $job['payload']['last_seen_at'] = time(); $this->store->save($job);
                    } catch (\Throwable) { $job = $this->store->get($job['id']); $job['payload']['gap_at'] = time(); $this->store->save($job); }
                    finally { $this->store->release($job['id'], $lease); }
                }
            }
            if (!$worked && !$input->getOption('once')) { usleep(500000); }
        } while (!$input->getOption('once'));
        return Command::SUCCESS;
    }
}
