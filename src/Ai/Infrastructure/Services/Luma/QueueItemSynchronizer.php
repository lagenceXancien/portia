<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Luma;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use stdClass;
use Throwable;

/** Polling is canonical because Luma does not document signed callbacks. */
final class QueueItemSynchronizer
{
    public function __construct(
        private Client $client,
        private VideoWebhookProcessor $videoProcessor,
        private EntityManagerInterface $em,
    ) {
    }

    public function sync(
        AbstractLibraryItemEntity $item
    ): AbstractLibraryItemEntity {
        if (!$item instanceof VideoEntity || !$item->hasMeta('luma_id')) {
            return $item;
        }

        if ($this->isTerminal($item)) {
            return $this->retryTerminalCleanup($item);
        }

        $generationId = trim((string) $item->getMeta('luma_id'));
        if ($generationId === '') {
            return $item;
        }

        try {
            $response = $this->client->sendRequest(
                'GET',
                '/dream-machine/v1/generations/' . rawurlencode($generationId),
            );
            $payload = json_decode(ProviderResponseReader::read($response));
            if (
                !$payload instanceof stdClass
                || !isset($payload->id)
                || !hash_equals($generationId, (string) $payload->id)
            ) {
                return $item;
            }

            return $this->applyPayload($item, $payload, $generationId);
        } catch (Throwable) {
            // Reading a library item must not fail when provider polling is
            // temporarily unavailable or the remote asset policy rejects it.
            return $item;
        }
    }

    private function applyPayload(
        VideoEntity $item,
        stdClass $payload,
        string $generationId,
    ): AbstractLibraryItemEntity {
        try {
            $this->em->getConnection()->transactional(function () use (
                $item,
                $payload,
                $generationId,
            ): void {
                $this->em->refresh($item, LockMode::PESSIMISTIC_WRITE);
                if (
                    !hash_equals(
                        $generationId,
                        trim((string) $item->getMeta('luma_id')),
                    )
                ) {
                    return;
                }

                if ($this->isTerminal($item)) {
                    if ($item->hasMeta('provider_input_object_keys')) {
                        $this->videoProcessor->cleanupProviderInputs($item);
                        $this->em->flush();
                    }
                    return;
                }

                ($this->videoProcessor)($item, $payload);
                $this->em->flush();
            });

            return $item;
        } catch (Throwable) {
            return $this->reloadAfterRollback($item);
        }
    }

    private function retryTerminalCleanup(
        VideoEntity $item
    ): AbstractLibraryItemEntity {
        if (!$item->hasMeta('provider_input_object_keys')) {
            return $item;
        }

        try {
            $this->em->getConnection()->transactional(function () use ($item): void {
                $this->em->refresh($item, LockMode::PESSIMISTIC_WRITE);
                if (
                    $this->isTerminal($item)
                    && $item->hasMeta('provider_input_object_keys')
                ) {
                    $this->videoProcessor->cleanupProviderInputs($item);
                    $this->em->flush();
                }
            });

            return $item;
        } catch (Throwable) {
            // A future read retries deletion without replaying billing.
            return $this->reloadAfterRollback($item);
        }
    }

    private function isTerminal(VideoEntity $item): bool
    {
        return (bool) $item->getMeta('generation_stopped')
            || $item->getState() === State::FAILED
            || (
                $item->getState() === State::COMPLETED
                && $item->getOutputFile() !== null
            );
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
}
