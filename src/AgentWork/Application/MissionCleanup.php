<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
final class MissionCleanup
{
    public function __construct(private MissionStore $store, private AgentsClient $client, private MissionPrivacyGuard $privacy, private ?MissionProviderCleanup $providerCleanup = null, private ?\Shared\Infrastructure\I18n\LocaleTranslator $locales = null) {}
    /** Interface text outside a request: a worker has no `__()` until LocaleTranslator installs one (no $reader: the request's language or the platform default). */
    private function text(string $english, ?\User\Domain\Entities\UserEntity $reader = null, array $values = []): string
    {
        $translate = fn (): string => strtr(function_exists('__') ? __($english) : $english, $values);
        return $this->locales ? $this->locales->within($reader?->getLanguage()->value, $translate) : $translate();
    }
    public function dispatch(): void
    {
        foreach ($this->store->due('cleanup', 20) as $job) {
            $token = $this->store->claim($job['id'], 120); if (!$token) { continue; }
            $leases = [];
            try {
                $mission = $this->store->get($job['parent_id']);
                $traces = ($job['payload']['category'] ?? 'all') !== 'provider';
                $provider = ($job['payload']['category'] ?? 'all') !== 'traces';
                $mission['payload']['privacy_subject_digests'] = $this->privacy->subjects($mission);
                $this->privacy->assert($mission['payload']['privacy_subject_digests']);
                if ($traces) { MissionRetentionRules::assertMinimum($mission, 'traces', time()); }
                if ($provider) { MissionRetentionRules::assertMinimum($mission, 'provider', time()); }
                $mission['payload']['context_revoked'] = true;
                $mission['payload']['cancel_requested'] = true;
                $mission['payload']['cleanup_status'] = 'pending';
                $mission = $this->store->save($mission);
                foreach (['mission', 'run', 'operation', 'stream'] as $kind) {
                    $rows = $kind === 'mission' ? [$mission] : iterator_to_array($this->store->all($kind, $mission['workspace_id'], $mission['id']), false);
                    foreach ($rows as $row) {
                        $lease = $this->store->claim($row['id'], 120);
                        if (!$lease) { throw new MissionException('mission_cleanup_busy'); }
                        $leases[$row['id']] = $lease;
                        if ($kind === 'operation' && in_array($row['status'], ['executing', 'reconciliation'], true)) { throw new MissionException('operation_reconciliation_before_cleanup'); }
                    }
                }
                $mission = $this->store->get($mission['id']);
                if ($provider) {
                    ($this->providerCleanup ?? new MissionProviderCleanup($this->store, $this->client))->delete($mission);
                    $mission['payload']['provider_deleted_at'] = time();
                }
                $mission['payload']['context_revoked'] = true;
                if ($traces) {
                $mission['payload']['traces_deleted_at'] = time();
                $mission['payload']['prompt'] = $this->text('Archived mission');
                $mission['payload']['configuration'] = ['profile' => ['provider' => \AgentWork\Domain\Provider::mission($mission)], 'model' => $mission['payload']['configuration']['model'] ?? '', 'instructions' => '', 'sources' => [], 'connections' => []];
                foreach (['input_files', 'context', 'prepared_context', 'resume_context'] as $field) { unset($mission['payload'][$field]); }
                $mission['payload']['sources'] = [];
                foreach (['item', 'command', 'provider_command', 'provider_event', 'provider_cursor', 'stream', 'notification', 'operator_command', 'artifact_review', 'operation_review'] as $kind) {
                    do {
                        $rows = $this->store->list($kind, $mission['workspace_id'], $mission['id'], 500);
                        foreach ($rows as $row) { $this->store->delete($row['id']); }
                    } while (count($rows) === 500);
                }
                foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
                    $cost = $operation['payload']['result']['credits'] ?? null;
                    $operation['payload'] = array_intersect_key($operation['payload'], array_flip(['fingerprint', 'reserved_credits', 'name']));
                    $operation['payload']['result'] = ['credits' => $cost];
                    $this->store->save($operation);
                }
                foreach ($this->store->all('attempt', $mission['workspace_id'], $mission['id']) as $attempt) {
                    $attempt['payload'] = array_intersect_key($attempt['payload'], array_flip(['number', 'session_id', 'session_creation_started', 'provider_credits', 'native_credits', 'finished_at']));
                    $attempt['payload']['cleanup_status'] = 'done'; $this->store->save($attempt);
                }
                $this->store->purgeEvents($mission['id']);
                }
                foreach ($this->store->all('run', $mission['workspace_id'], $mission['id']) as $run) { $run['status'] = 'done'; $this->store->save($run); }
                $this->store->releaseSessionSlot($mission);
                $mission['payload']['cleanup_status'] = !empty($mission['payload']['provider_deleted_at']) && !empty($mission['payload']['traces_deleted_at']) ? 'done' : 'partial';
                $this->store->save($mission, 'mission.cleanup_updated');
                $job['status'] = 'done'; $this->store->save($job);
            } catch (\Throwable $error) {
                $job = $this->store->get($job['id']);
                $job['payload']['attempts'] = ($job['payload']['attempts'] ?? 0) + 1;
                $job['payload']['error'] = $error instanceof MissionException ? $error->reason : 'cleanup_unavailable';
                $job['next_at'] = time() + min(3600, 30 * (2 ** min(7, $job['payload']['attempts'])));
                $this->store->save($job);
            } finally { foreach ($leases as $id => $lease) { $this->store->release($id, $lease); } $this->store->release($job['id'], $token); }
        }
    }
}
