<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\FalAi;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\State;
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
    ) {
    }

    public function sync(
        AbstractLibraryItemEntity $item
    ): AbstractLibraryItemEntity {
        if (!$item instanceof ImageEntity && !$item instanceof VideoEntity) {
            return $item;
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
