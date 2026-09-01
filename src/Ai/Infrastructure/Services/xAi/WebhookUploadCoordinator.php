<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\xAi;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\ValueObjects\State;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Presentation\Exceptions\NotFoundException;
use Psr\Container\ContainerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

/** Serializes replay checks and the upload transition under a database lock. */
final class WebhookUploadCoordinator
{
    private WebhookUploadStateGuard $states;

    public function __construct(
        private Dispatcher $dispatcher,
        private ContainerInterface $container,
        private EntityManagerInterface $entityManager,
    ) {
        $this->states = new WebhookUploadStateGuard();
    }

    public function process(WebhookUpload $upload): void
    {
        $this->entityManager->wrapInTransaction(
            function () use ($upload): void {
                $this->processLocked($upload);
            }
        );
    }

    private function processLocked(WebhookUpload $upload): void
    {
        $entity = $this->readVideo($upload->itemId);
        $this->entityManager->refresh(
            $entity,
            LockMode::PESSIMISTIC_WRITE
        );
        if (
            $entity->getState() === State::COMPLETED
            || hash_equals(
                (string) $entity->getMeta('xai_upload_digest'),
                $upload->replayDigest,
            )
        ) {
            return;
        }

        $this->states->assertProcessable($entity);

        /** @var VideoUploadProcessor $processor */
        $processor = $this->container->get(VideoUploadProcessor::class);
        $processor($entity, $upload->videoContent);
        $entity->addMeta('xai_upload_digest', $upload->replayDigest);
    }

    private function readVideo(string $itemId): VideoEntity
    {
        try {
            $entity = $this->dispatcher->dispatch(
                new ReadLibraryItemCommand($itemId)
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
