<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Commands;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
/** Restricted operator CLI: no credentials or raw provider trace is emitted. */
final class MissionOperationsCommand extends Command
{
    public function __construct(private MissionStore $store, private RuntimeProfile $profile, private ?\AgentWork\Infrastructure\OpenAi\AgentsClient $client = null,
        private ?\AgentWork\Application\MissionAccess $access = null, private ?\AgentWork\Infrastructure\Anthropic\ManagedAgentsClient $claude = null) { parent::__construct('app:missions:operations'); }
    protected function configure(): void
    {
        $this->setDescription('Inspect missions or record an evidenced provider-cost reconciliation.');
        foreach (['mission', 'native-credits', 'evidence', 'operation', 'outcome', 'result-file', 'import-agent', 'workspace', 'owner', 'provider'] as $name) { $this->addOption($name, null, InputOption::VALUE_REQUIRED); }
    }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($remoteId = $input->getOption('import-agent')) {
            $provider = (string) ($input->getOption('provider') ?: \AgentWork\Domain\Provider::OPENAI);
            if (!in_array($provider, [\AgentWork\Domain\Provider::OPENAI, \AgentWork\Domain\Provider::ANTHROPIC], true)) { throw new MissionException('invalid_provider'); }
            $client = $provider === \AgentWork\Domain\Provider::ANTHROPIC ? $this->claude : $this->client;
            if (!$client || !$this->access) { throw new MissionException('import_not_configured'); }
            $scope = ['workspace_id' => (string) $input->getOption('workspace'), 'owner_id' => (string) $input->getOption('owner')];
            $this->access->identities($scope);
            $remote = $client->request('GET', '/agents/' . $client->id($remoteId));
            // Only portable instructions/model are imported. Network policy,
            // provider tools and credentials need an explicit local publication.
            $definition = ['model' => is_array($remote['model']) ? $remote['model']['id'] : $remote['model'], 'instructions' => $remote['instructions'] ?? '', 'sources' => [], 'tools' => []];
            $row = $this->store->create('configuration', $scope['workspace_id'], $scope['owner_id'], 'import:' . ($provider === \AgentWork\Domain\Provider::OPENAI ? '' : $provider . ':') . $remoteId . ':' . MissionStore::fingerprint($definition),
                ['scope' => 'personal', 'title' => $remote['name'] ?? 'Import agent', 'definition' => $definition, 'version' => MissionStore::fingerprint($definition), 'imported_from' => $remoteId, 'imported_provider' => $provider, 'import_requires_publication' => true, 'import_unmapped_fields' => array_values(array_diff(array_keys($remote), ['id', 'name', 'model', 'instructions', 'created_at', 'version', 'type']))], status: 'draft');
            $output->writeln(MissionStore::json(['id' => $row['id'], 'status' => 'draft', 'definition' => $definition])); return Command::SUCCESS;
        }
        if ($id = $input->getOption('operation')) {
            $operation = $this->store->get($id); $outcome = $input->getOption('outcome');
            $evidence = trim((string) $input->getOption('evidence'));
            if ($operation['kind'] !== 'operation' || !in_array($operation['status'], ['executing', 'reconciliation'], true)
                || !in_array($outcome, ['done', 'failed'], true) || $evidence === '') { throw new MissionException('operation_reconciliation_evidence_required'); }
            $result = json_decode(file_get_contents((string) $input->getOption('result-file')), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($result) || !isset($result['credits']) || !is_numeric($result['credits']) || !is_finite((float) $result['credits']) || $result['credits'] < 0) { throw new MissionException('operation_reconciliation_cost_required'); }
            (new \AgentWork\Application\OperationReconciliation($this->store))->record($operation, $outcome, $result, $evidence, 'operator-cli', MissionStore::fingerprint([$outcome, $result, $evidence]));
            $mission = $this->store->get($operation['parent_id']);
            if (!$mission['payload']['context_revoked'] && $mission['payload']['charged_credits'] === null) { $mission['status'] = 'running'; $this->store->save($mission, 'mission.operation_reconciled'); }
            $output->writeln('Confirmed outcome recorded; the business write was not repeated.'); return Command::SUCCESS;
        }
        if ($id = $input->getOption('mission')) {
            $mission = $this->store->get($id);
            if ($mission['kind'] !== 'mission') { throw new MissionException('mission_resource_not_found'); }
            if ($input->getOption('native-credits') !== null) {
                $credits = filter_var($input->getOption('native-credits'), FILTER_VALIDATE_FLOAT);
                $evidence = trim((string) $input->getOption('evidence'));
                if ($credits === false || !is_finite($credits) || $credits < 0 || $evidence === '' || strlen($evidence) > 1000) { throw new MissionException('finite_cost_and_evidence_required'); }
                if ($mission['payload']['charged_credits'] !== null) { throw new MissionException('already_settled'); }
                $mission = \AgentWork\Application\ProviderCostReconciliation::record($mission, $credits, $evidence, 'operator-cli');
                $mission = $this->store->save($mission, 'mission.cost_reconciled', ['native_credits' => $credits, 'evidence' => $evidence]);
                foreach ($this->store->list('run', $mission['workspace_id'], $id) as $run) { $run['status'] = 'active'; $run['next_at'] = 0; $this->store->save($run); }
            }
            $output->writeln(MissionStore::json(\AgentWork\Application\MissionService::publicView($mission)));
            return Command::SUCCESS;
        }
        $report = ['sampled_at' => time(), 'workspaces' => [], 'qualification' => $this->profile->get('qualification', []),
            'note' => 'Counts are local observations. Queue latency and recovery qualification require controlled fault/load tests.'];
        foreach ($this->profile->get('workspace_ids', []) as $ws) {
            $counts = []; $costs = []; $uncertain = 0;
            for ($offset = 0; ; $offset += 500) {
                $rows = $this->store->list('mission', $ws, null, 500, $offset);
                foreach ($rows as $m) { $counts[$m['status']] = ($counts[$m['status']] ?? 0) + 1;
                    if ($m['payload']['observed_credits'] === null) { ++$uncertain; } else { $costs[] = $m['payload']['observed_credits']; } }
                if (count($rows) < 500) { break; }
            }
            sort($costs); $n = count($costs);
            $report['workspaces'][$ws] = ['states' => $counts, 'unreconciled_costs' => $uncertain, 'observed_sample_size' => $n,
                'mean_credits' => $n ? array_sum($costs) / $n : null, 'min_credits' => $costs[0] ?? null,
                'max_credits' => $n ? $costs[$n - 1] : null, 'p95_credits' => $n ? $costs[max(0, (int) ceil(.95 * $n) - 1)] : null];
        }
        $output->writeln(MissionStore::json($report)); return Command::SUCCESS;
    }
}
