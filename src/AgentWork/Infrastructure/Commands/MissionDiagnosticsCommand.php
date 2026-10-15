<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Commands;
use AgentWork\Infrastructure\{RuntimeProfile};
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Doctrine\DBAL\Connection;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
/** Explicit probes, no paid session and no production activation. */
final class MissionDiagnosticsCommand extends Command
{
    public function __construct(private Connection $db, private RuntimeProfile $profile, private AgentsClient $client, private PrivateStorageInterface $storage, private ?\AgentWork\Infrastructure\Anthropic\ManagedAgentsClient $claude = null, private ?\AgentWork\Application\Provider\ProviderRegistry $providers = null) { parent::__construct('app:missions:diagnostics'); }
    protected function configure(): void
    {
        $this->setDescription('Report local readiness; optional read-only provider and private-storage round-trip probes.');
        $this->addOption('provider', null, InputOption::VALUE_NONE); $this->addOption('storage', null, InputOption::VALUE_NONE);
    }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $report = ['sampled_at' => gmdate(DATE_ATOM), 'stage' => $this->profile->get('stage', 'disabled'), 'production_qualified' => false, 'checks' => []];
        $check = function (string $name, callable $probe) use (&$report) {
            try { $report['checks'][$name] = ['status' => 'passed', 'result' => $probe()]; }
            catch (\Throwable $e) { $report['checks'][$name] = ['status' => 'failed', 'reason' => $e instanceof \AgentWork\Domain\MissionException ? $e->reason : 'probe_failed']; }
        };
        $check('schema', function () { if (!$this->db->createSchemaManager()->tablesExist(['agent_work_record', 'agent_work_event', 'agent_work_dependency'])) { throw new \RuntimeException(); } return 'present'; });
        foreach ($this->profile->get('workspace_ids', []) as $ws) { $check('admission:' . $ws, function () use ($ws) { $this->profile->admit($ws); return 'configuration_valid'; }); }
        $report['checks']['models'] = ['status' => $this->profile->catalogue() === [] ? 'failed' : 'configured', 'models' => $this->profile->catalogue()];
        $report['checks']['temporal'] = ['status' => 'not_tested', 'reason' => 'Execute the controlled worker stop/restart scenario; a reachable port is not a recovery proof.'];
        if ($input->getOption('provider')) {
            if ($this->claude) { $check('claude', function () { $this->claude->request('GET', '/agents', query: ['limit' => 1]); return 'read_access_verified_execution_not_qualified'; }); }
            $check('provider', function () {
                $models = $this->client->request('GET', '/models');
                $this->client->request('GET', '/agents', query: ['limit' => 1]);
                $available = array_column($models['data'] ?? [], 'id');
                return ['selected_models_visible' => array_values(array_intersect($this->profile->catalogue(), $available)), 'note' => 'Visibility does not qualify execution or tools.'];
            });
            // Les sessions de demandes finies encore connues du fournisseur : leur
            // état dit si un bac à sable tourne encore pour un travail terminé.
            $check('provider_sessions', function () {
                $sessions = [];
                foreach ($this->db->fetchAllAssociative("SELECT m.payload, m.status mission FROM agent_work_record m WHERE m.kind = 'mission' AND m.status IN ('succeeded','failed','cancelled') AND EXISTS (SELECT 1 FROM agent_work_record s WHERE s.kind = 'provider_session' AND s.parent_id = m.id) ORDER BY m.created_at DESC LIMIT 20") as $row) {
                    $sid = (string) (json_decode($row['payload'], true)['session_id'] ?? '');
                    if ($sid === '') { continue; }
                    try {
                        $provider = \AgentWork\Domain\Provider::mission(['payload' => json_decode($row['payload'], true)]);
                        $s = $this->providers ? $this->providers->forMission(['payload' => json_decode($row['payload'], true)])->session($sid) : $this->client->session($sid);
                        $sessions[] = ['mission' => $row['mission'], 'status' => $s['status'] ?? null, 'environment' => $s['environment']['status'] ?? $s['environment']['type'] ?? null,
                            'idle_minutes' => isset($s['last_active_at']) ? (int) floor((time() - (int) $s['last_active_at']) / 60) : null];
                    } catch (\AgentWork\Domain\MissionException $e) { $sessions[] = ['mission' => $row['mission'], 'error' => $e->reason]; }
                }
                return $sessions;
            });
        } else { $report['checks']['provider'] = ['status' => 'not_tested']; }
        if ($input->getOption('storage')) {
            $check('private_storage', function () {
                $path = 'mission-diagnostics/' . \Ramsey\Uuid\Uuid::uuid4()->toString() . '.txt'; $bytes = random_bytes(64);
                try { $this->storage->write($path, $bytes); if (!hash_equals(hash('sha256', $bytes), hash('sha256', $this->storage->read($path)))) { throw new \RuntimeException(); } return 'round_trip_passed'; }
                finally { $this->storage->delete($path); }
            });
        } else { $report['checks']['private_storage'] = ['status' => 'not_tested']; }
        $output->writeln(MissionStore::json($report));
        return array_filter($report['checks'], fn ($c) => $c['status'] === 'failed') === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
