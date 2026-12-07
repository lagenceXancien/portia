<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\FalAi;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\Kie\KieException;
use Ai\Infrastructure\Services\Kie\KieRelay;
use Billing\Domain\ValueObjects\CreditCount;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use stdClass;
use Throwable;

class QueueItemSynchronizer
{
    public function __construct(
        private Client $client,
        private ImageWebhookProcessor $imageProcessor,
        private VideoWebhookProcessor $videoProcessor,
        private EntityManagerInterface $em,
        private ?LoggerInterface $logger = null,
        private ?KieRelay $kie = null,
        private ?Helper $helper = null,
    ) {
    }

    public function sync(
        AbstractLibraryItemEntity $item
    ): AbstractLibraryItemEntity {
        if (!$item instanceof ImageEntity && !$item instanceof VideoEntity) {
            return $item;
        }

        if ($item->hasMeta(KieRelay::TASK)) {
            return $this->syncKie($item);
        }

        if (!$item->hasMeta('falai_id')) {
            return $item;
        }

        if (
            $item->getMeta('generation_stopped')
            || $item->getState() === State::FAILED
            || $this->isComplete($item)
        ) {
            return $item;
        }

        try {
            $status = $this->fetchStatus($item);

            if (!$status) {
                return $item;
            }

            $requestId = $status->request_id ?? $item->getMeta('falai_id');
            if ((string) $requestId !== (string) $item->getMeta('falai_id')) {
                return $item;
            }

            $payload = $this->normalizePayload($item, $status);
            if (!$payload) {
                return $item;
            }

            return $this->applyPayload($item, $payload, (string) $requestId);
        } catch (Throwable $th) {
            // Reading a library item must not fail just because the provider
            // status endpoint is temporarily unavailable.
            $this->logFailure('Fal queue synchronization failed', $item, $th);
            return $item;
        }
    }

    private function applyPayload(
        AbstractLibraryItemEntity $item,
        stdClass $payload,
        string $requestId,
    ): AbstractLibraryItemEntity {
        try {
            // EntityManager::wrapInTransaction() closes the shared manager on
            // any provider-processing exception. A DBAL transaction lets this
            // optional read-side synchronization roll back without poisoning
            // the response finalizer.
            $this->em->getConnection()->transactional(function () use (
                $item,
                $payload,
                $requestId,
            ): void {
                $this->em->refresh($item, LockMode::PESSIMISTIC_WRITE);
                if (
                    !hash_equals(
                        $requestId,
                        (string) $item->getMeta('falai_id'),
                    )
                    || $item->getMeta('generation_stopped')
                    || $item->getState() === State::FAILED
                    || $this->isComplete($item)
                ) {
                    return;
                }

                $this->process($item, $payload);
                $this->em->flush();
            });

            return $item;
        } catch (Throwable $th) {
            $this->logFailure('Fal queue payload application failed', $item, $th);
            return $this->reloadAfterRollback($item);
        }
    }

    private function fetchStatus(AbstractLibraryItemEntity $item): ?stdClass
    {
        $statusUrl = $item->getMeta('falai_status_url');

        if (!$statusUrl) {
            $responseUrl = $item->getMeta('falai_response_url');

            if (!$responseUrl) {
                return null;
            }

            $statusUrl = rtrim((string) $responseUrl, '/') . '/status';
        }

        $resp = $this->client->sendQueueRequest('GET', (string) $statusUrl);
        $data = json_decode(ProviderResponseReader::read($resp));

        return $data instanceof stdClass ? $data : null;
    }

    private function normalizePayload(
        AbstractLibraryItemEntity $item,
        stdClass $status
    ): ?stdClass {
        $state = isset($status->status) ? strtoupper((string) $status->status) : null;

        if (in_array($state, ['IN_QUEUE', 'IN_PROGRESS'], true)) {
            return (object) [
                'request_id' => $status->request_id ?? $item->getMeta('falai_id'),
                'status' => $state,
                'response_url' => $status->response_url ?? $item->getMeta('falai_response_url'),
            ];
        }

        if (in_array($state, ['ERROR', 'FAILED', 'CANCELLED'], true)) {
            return $this->failurePayload($item, $status);
        }

        if (!in_array($state, ['COMPLETED', 'OK'], true)) {
            return null;
        }

        if (isset($status->error) || isset($status->error_type)) {
            return $this->failurePayload($item, $status);
        }

        $responseUrl = $status->response_url ?? $item->getMeta('falai_response_url');

        if (!$responseUrl) {
            return null;
        }

        $result = $this->client->readQueueResult((string) $responseUrl);
        if (!$result) {
            $this->logger?->warning('Fal queue result is temporarily unavailable', [
                'request_id_digest' => hash(
                    'sha256',
                    (string) $item->getMeta('falai_id'),
                ),
            ]);
            return null;
        }

        return (object) [
            'request_id' => $status->request_id ?? $item->getMeta('falai_id'),
            ...(array) $result,
        ];
    }

    private function failurePayload(
        AbstractLibraryItemEntity $item,
        stdClass $status,
    ): stdClass {
        return (object) [
            'request_id' => $status->request_id ?? $item->getMeta('falai_id'),
            'status' => 'ERROR',
            'error' => $this->client->normalizeProviderError(
                $status->detail ?? $status->error ?? null,
                'Generation failed at the provider.',
            ),
            'error_type' => $status->error_type ?? null,
        ];
    }

    private function process(AbstractLibraryItemEntity $item, stdClass $payload): void
    {
        if ($item instanceof ImageEntity) {
            ($this->imageProcessor)($item, $payload);
            return;
        }

        if ($item instanceof VideoEntity) {
            ($this->videoProcessor)($item, $payload);
        }
    }

    private function isComplete(AbstractLibraryItemEntity $item): bool
    {
        if (!$item->getState()->isSuccess()) {
            return false;
        }

        if ($item instanceof ImageEntity || $item instanceof VideoEntity) {
            return $item->getOutputFile() !== null;
        }

        return true;
    }

    /**
     * A request held by kie.ai: its result goes through fal's processors; a
     * failure, a refusal or an output that cannot be stored sends the same
     * request to fal, and the user only sees the result (06/12).
     */
    private function syncKie(AbstractLibraryItemEntity $item): AbstractLibraryItemEntity
    {
        if (
            $this->kie === null
            || $item->getMeta('generation_stopped')
            || $item->getState() === State::FAILED
            || $this->isComplete($item)
        ) {
            return $item;
        }

        $taskId = (string) $item->getMeta(KieRelay::TASK);
        try {
            $payload = $this->kie->poll($item);
        } catch (KieException $e) {
            return $this->fallBackToFal($item, $taskId, $e->getMessage());
        } catch (Throwable $th) {
            $this->logFailure('kie.ai synchronization failed', $item, $th);
            return $item;
        }
        if ($payload === null) {
            return $item;
        }

        try {
            $this->em->getConnection()->transactional(function () use ($item, $payload, $taskId): void {
                $this->em->refresh($item, LockMode::PESSIMISTIC_WRITE);
                if (
                    $item->getMeta(KieRelay::TASK) !== $taskId
                    || $item->getMeta('generation_stopped')
                    || $item->getState() === State::FAILED
                    || $this->isComplete($item)
                ) {
                    return;
                }

                $this->process($item, $payload);
                $this->em->flush();
            });

            return $item;
        } catch (Throwable $th) {
            $item = $this->reloadAfterRollback($item);
            return $this->fallBackToFal($item, $taskId, $th->getMessage());
        }
    }

    /** The fal request kept aside goes to fal, once, as if kie.ai had never been asked. */
    private function fallBackToFal(
        AbstractLibraryItemEntity $item,
        string $taskId,
        string $reason,
    ): AbstractLibraryItemEntity {
        $this->logger?->warning('kie.ai did not deliver, fal takes the request', [
            'task_digest' => hash('sha256', $taskId),
            'reason' => mb_substr($reason, 0, 200),
        ]);

        try {
            $this->em->getConnection()->transactional(function () use ($item, $taskId): void {
                $this->em->refresh($item, LockMode::PESSIMISTIC_WRITE);
                if ($item->getMeta(KieRelay::TASK) !== $taskId) {
                    return; // Another reader already handed it over.
                }

                $fallback = (array) $item->getMeta(KieRelay::FALLBACK);
                $item->removeMeta(KieRelay::TASK);
                $item->removeMeta(KieRelay::FALLBACK);

                try {
                    $query = [];
                    $callbackUrl = ($item instanceof ImageEntity || $item instanceof VideoEntity)
                        ? $this->helper?->getCallBackUrl($item)
                        : null;
                    if ($callbackUrl !== null) {
                        $query['fal_webhook'] = $callbackUrl;
                    }

                    $resp = $this->client->sendRequest(
                        'POST',
                        (string) ($fallback['endpoint'] ?? ''),
                        (array) json_decode(json_encode($fallback['body'] ?? []), true),
                        $query,
                    );
                    $content = json_decode(ProviderResponseReader::read($resp));
                    $this->client->queuePath((string) ($content->response_url ?? ''));
                    $item->addMeta('falai_id', $content->request_id);
                    $item->addMeta('falai_response_url', $content->response_url);
                    if (isset($content->status_url)) {
                        $this->client->queuePath((string) $content->status_url);
                        $item->addMeta('falai_status_url', $content->status_url);
                    }
                    if (isset($content->cancel_url)) {
                        $this->client->queuePath((string) $content->cancel_url);
                        $item->addMeta('falai_cancel_url', $content->cancel_url);
                    }
                    $item->setState(State::QUEUED);
                } catch (Throwable $th) {
                    // Neither of them: the generation fails and its credit comes back.
                    $item->setState(State::FAILED);
                    $item->addMeta('failure_reason', 'Generation failed at the provider.');
                    $item->getWorkspace()->unallocate(
                        new CreditCount((float) ($item->getMeta('reserved_credit') ?: 0))
                    );
                    $this->logFailure('fal fallback after kie.ai failed', $item, $th);
                }

                $this->em->flush();
            });
        } catch (Throwable $th) {
            $this->logFailure('kie.ai fallback could not be saved', $item, $th);
            return $this->reloadAfterRollback($item);
        }

        return $item;
    }

    private function reloadAfterRollback(
        AbstractLibraryItemEntity $item
    ): AbstractLibraryItemEntity {
        if (!$this->em->isOpen()) {
            return $item;
        }

        $itemId = $item->getId();
        $this->em->clear();

        try {
            $reloaded = $this->em->find(
                AbstractLibraryItemEntity::class,
                $itemId,
            );
            return $reloaded instanceof AbstractLibraryItemEntity
                ? $reloaded
                : $item;
        } catch (Throwable) {
            return $item;
        }
    }

    private function logFailure(
        string $message,
        AbstractLibraryItemEntity $item,
        Throwable $th,
    ): void {
        $detail = preg_replace(
            '~https?://[^\s"\']+~i',
            '[remote-url]',
            $th->getMessage(),
        ) ?? $th->getMessage();

        $this->logger?->warning($message, [
            'request_id_digest' => hash(
                'sha256',
                (string) $item->getMeta('falai_id'),
            ),
            'exception' => $th::class,
            'error_detail' => mb_substr($detail, 0, 240),
        ]);
    }
}
