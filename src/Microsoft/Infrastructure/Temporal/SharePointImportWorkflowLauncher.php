<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Temporal;

use Temporal\Client\ClientOptions;
use Temporal\Client\GRPC\ServiceClient;
use Temporal\Client\GRPC\Context;
use Temporal\Client\Common\RpcRetryOptions;
use Temporal\Client\WorkflowClient;
use Temporal\Client\WorkflowOptions;
use Temporal\Common\IdReusePolicy;
use Temporal\Exception\Client\WorkflowExecutionAlreadyStartedException;

final class SharePointImportWorkflowLauncher
{
    public const TASK_QUEUE = 'avatawork-sharepoint-v1';

    public function start(string $importId): void
    {
        $address = trim((string) env('TEMPORAL_ADDRESS', '127.0.0.1:7233')) ?: '127.0.0.1:7233';
        $namespace = trim((string) env('TEMPORAL_NAMESPACE', ClientOptions::DEFAULT_NAMESPACE))
            ?: ClientOptions::DEFAULT_NAMESPACE;
        $queue = trim((string) env('TEMPORAL_SHAREPOINT_TASK_QUEUE', self::TASK_QUEUE)) ?: self::TASK_QUEUE;
        if (PHP_OS_FAMILY === 'Windows') {
            // Native gRPC shutdown faults must not crash the central scheduler.
            $process = new \Symfony\Component\Process\Process([
                PHP_BINARY, dirname(__DIR__, 4) . '/bin/submit-sharepoint-workflow.php',
                $importId, $address, $namespace, $queue,
            ]);
            $process->setTimeout(8);
            $process->disableOutput();
            $process->run();
            if (!$process->isSuccessful()) {
                throw new \RuntimeException('TEMPORAL_SUBMISSION_UNAVAILABLE');
            }
            return;
        }
        $this->submitDirect($importId, $address, $namespace, $queue);
    }

    /** Internal child-process entry point; no application data or credentials are loaded. */
    public function submitDirect(string $importId, string $address, string $namespace, string $queue): void
    {
        $client = WorkflowClient::create(
            ServiceClient::create($address)->withContext(
                Context::default()->withTimeout(5)->withRetryOptions(
                    RpcRetryOptions::new()->withMaximumAttempts(1),
                ),
            ),
            (new ClientOptions())->withNamespace($namespace),
        );

        $stub = $client->newWorkflowStub(
            SharePointImportWorkflowInterface::class,
            (new WorkflowOptions())
                ->withWorkflowId('sharepoint-import-' . $importId)
                ->withTaskQueue($queue)
                ->withWorkflowExecutionTimeout('6 hours')
                ->withWorkflowRunTimeout('6 hours')
                ->withWorkflowIdReusePolicy(IdReusePolicy::POLICY_ALLOW_DUPLICATE),
        );
        try {
            $client->start($stub, new SharePointImportWorkflowInput($importId));
        } catch (WorkflowExecutionAlreadyStartedException) {
            // The same job is already durable and must never be duplicated.
        } finally {
            $client->getServiceClient()->close();
        }
    }
}
