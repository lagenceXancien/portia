<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Temporal;

use AgentWork\Infrastructure\Persistence\MissionStore;
use Temporal\Client\ClientOptions;
use Temporal\Client\Common\RpcRetryOptions;
use Temporal\Client\GRPC\Context;
use Temporal\Client\GRPC\ServiceClient;
use Temporal\Client\WorkflowClient;
use Temporal\Client\WorkflowOptions;

/**
 * Starts a new mission's workflow as soon as it is created (recette 26/09):
 * waiting for the one-minute dispatch left the Agent "waiting for its turn"
 * with nobody ahead of it. Same workflow id and options as
 * app:missions:dispatch, which stays the fallback: whichever comes second
 * finds the workflow already started, and only wakes it. Same shape as the
 * SharePoint launcher.
 */
class MissionWorkflowLauncher
{
    /** Someone acted: their Agent goes on now, not at its next round. Never an obstacle to what they did. */
    public function wake(MissionStore $store, array $mission, int $pollSeconds): void
    {
        foreach ($store->list('run', $mission['workspace_id'], $mission['id']) as $run) {
            if ($run['status'] !== 'active') {
                continue;
            }
            try {
                $this->start($run['id'], $pollSeconds);
            } catch (\Throwable $e) {
                error_log('mission_immediate_start_failed: ' . $e->getMessage());
            }
        }
    }

    public function start(string $runId, int $pollSeconds): void
    {
        $address = trim((string) env('TEMPORAL_ADDRESS', '127.0.0.1:7233')) ?: '127.0.0.1:7233';
        $namespace = trim((string) env('TEMPORAL_NAMESPACE', 'default')) ?: 'default';
        $queue = trim((string) env('AGENT_WORK_TASK_QUEUE', 'avatawork-missions-v1')) ?: 'avatawork-missions-v1';
        if (PHP_OS_FAMILY === 'Windows') {
            // Native gRPC shutdown faults must not crash the web request. Under
            // Apache, PHP_BINARY is not the CLI and PHP_BINDIR is the build's
            // path (C:\php): the CLI sits next to the loaded php.ini.
            $php = PHP_SAPI === 'cli' ? PHP_BINARY
                : (trim((string) env('PHP_CLI_BINARY', '')) ?: dirname((string) php_ini_loaded_file()) . DIRECTORY_SEPARATOR . 'php.exe');
            $process = new \Symfony\Component\Process\Process([
                $php, dirname(__DIR__, 4) . '/bin/submit-mission-workflow.php',
                $runId, (string) $pollSeconds, $address, $namespace, $queue,
            ]);
            $process->setTimeout(8);
            $process->run();
            // The child may still crash on exit (grpc, 0xC0000005) after submitting:
            // its marker, not its exit code, says whether the start went out.
            if (!str_contains($process->getOutput(), 'submitted')) {
                throw new \RuntimeException('TEMPORAL_SUBMISSION_UNAVAILABLE');
            }
            return;
        }
        $this->submitDirect($runId, $pollSeconds, $address, $namespace, $queue);
    }

    /** Internal child-process entry point; no application data or credentials are loaded. */
    public function submitDirect(string $runId, int $pollSeconds, string $address, string $namespace, string $queue): void
    {
        $client = WorkflowClient::create(
            ServiceClient::create($address)->withContext(
                Context::default()->withTimeout(5)->withRetryOptions(RpcRetryOptions::new()->withMaximumAttempts(1)),
            ),
            (new ClientOptions())->withNamespace($namespace),
        );
        $stub = $client->newWorkflowStub(MissionWorkflowInterface::class, WorkflowOptions::new()
            ->withWorkflowId('agent-work-' . $runId)
                // Un travail repris après son arrêt réutilise l'identifiant de son workflow terminé : par défaut, Temporal
                // ne le permet qu'après un échec, et « Reprendre » restait en file pour toujours (recette 26/09).
                ->withWorkflowIdReusePolicy(\Temporal\Common\IdReusePolicy::AllowDuplicate)->withTaskQueue($queue));
        try {
            // Already started (by the dispatcher, or long ago), it is only woken: the work never runs twice.
            $client->signalWithStart($stub, 'wake', [], [$runId, $pollSeconds]);
        } finally {
            $client->getServiceClient()->close();
        }
    }
}
