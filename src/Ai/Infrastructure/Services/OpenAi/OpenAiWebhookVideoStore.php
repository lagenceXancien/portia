<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\ValueObjects\ExternalId;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Presentation\Exceptions\NotFoundException;
use Shared\Infrastructure\CommandBus\Dispatcher;

final class OpenAiWebhookVideoStore
{
    public function __construct(
        private Dispatcher $dispatcher,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** @param callable(VideoEntity):void $operation */
    public function withLockedVideo(
        string $externalId,
        callable $operation,
    ): void {
        $this->entityManager->wrapInTransaction(function () use (
            $externalId,
            $operation,
        ): void {
            $video = $this->findVideo($externalId);
            $this->entityManager->refresh($video, LockMode::PESSIMISTIC_WRITE);
            $operation($video);
        });
    }

    private function findVideo(string $externalId): VideoEntity
    {
        try {
            $entity = $this->dispatcher->dispatch(
                new ReadLibraryItemCommand(
                    new ExternalId('openai/' . $externalId),
                ),
            );
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException();
        }

        if (!$entity instanceof VideoEntity) {
            throw new NotFoundException();
        }

        return $entity;
    }
}
