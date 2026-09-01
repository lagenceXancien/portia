<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\Title\TitleServiceInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Video\VideoServiceInterface;
use Billing\Domain\Services\BillingService;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class GenerateVideoCommandHandler
{
    public function __construct(
        private AiServiceFactoryInterface $factory,
        private WorkspaceRepositoryInterface $wsRepo,
        private UserRepositoryInterface $userRepo,
        private LibraryItemRepositoryInterface $repo,
        private BillingService $billing,
        private LibraryItemReadPolicy $libraryReadPolicy,
    ) {
    }

    public function handle(GenerateVideoCommand $cmd): VideoEntity
    {
        $ws = $cmd->workspace instanceof WorkspaceEntity
            ? $cmd->workspace
            : $this->wsRepo->ofId($cmd->workspace);

        $user = $cmd->user instanceof UserEntity
            ? $cmd->user
            : $this->userRepo->ofId($cmd->user);

        $this->assertSourceIsReadable(
            $cmd->params['source_video_id'] ?? null,
            VideoEntity::class,
            $ws,
            $user,
        );
        $this->assertSourceIsReadable(
            $cmd->params['source_audio_id'] ?? null,
            CompositionEntity::class,
            $ws,
            $user,
        );
        $this->assertFrameUrlsAreBoundToLibraryItems($cmd);
        $this->assertFrameLibraryItemsAreReadable($cmd, $ws, $user);

        if (!$ws->isModelGranted($cmd->model)) {
            throw new ModelNotAccessibleException($cmd->model);
        }

        $this->billing->assertCanConsume($ws, $cmd->model);

        // Create service
        $service = $this->factory->create(
            VideoServiceInterface::class,
            $cmd->model
        );

        // Generate isolated voice
        $entity = $service->generateVideo(
            $ws,
            $user,
            $cmd->model,
            $cmd->params
        );

        if ($cmd->title !== null) {
            $entity->setTitle($cmd->title);
        } elseif (is_null($entity->getTitle()->value) && isset($cmd->params['prompt'])) {
            $service = $this->factory->create(
                TitleServiceInterface::class,
                $ws->getSubscription()
                    ? $ws->getSubscription()->getPlan()->getConfig()->titler->model
                    : new Model('gpt-3.5-turbo')
            );

            $content = new Content($cmd->params['prompt']);
            $titleResp = $service->generateTitle(
                $content,
                $ws->getSubscription()
                    ? $ws->getSubscription()->getPlan()->getConfig()->titler->model
                    : new Model('gpt-3.5-turbo')
            );

            $entity->setTitle($titleResp->title);
            $entity->addCost($titleResp->cost);
        }

        $this->repo->add($entity);
        if ($entity->getCost()->value > 0) {
            $this->billing->consume($ws, $entity->getCost(), $cmd->model);
        }

        return $entity;
    }

    /**
     * @param class-string<VideoEntity|CompositionEntity|ImageEntity> $expectedType
     */
    private function assertSourceIsReadable(
        mixed $sourceId,
        string $expectedType,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): void {
        $sourceId = trim((string) ($sourceId ?? ''));
        if ($sourceId === '') {
            return;
        }

        $id = new Id($sourceId);
        $source = $this->repo->ofId($id);
        if (
            !$source instanceof $expectedType
            || !$this->libraryReadPolicy->isGranted($user, $source, $workspace)
        ) {
            throw new LibraryItemNotFoundException($id);
        }
    }

    private function assertFrameLibraryItemsAreReadable(
        GenerateVideoCommand $cmd,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): void {
        $value = $cmd->params['frame_library_item_ids']
            ?? ($cmd->params['frame_library_item_ids[]'] ?? null);
        if ($value === null || $value === '') {
            return;
        }

        foreach (is_array($value) ? $value : [$value] as $sourceId) {
            $this->assertSourceIsReadable(
                $sourceId,
                ImageEntity::class,
                $workspace,
                $user,
            );
        }
    }

    private function assertFrameUrlsAreBoundToLibraryItems(
        GenerateVideoCommand $cmd,
    ): void {
        $urls = $cmd->params['frame_urls']
            ?? ($cmd->params['frame_urls[]'] ?? null);
        if ($urls === null || $urls === '' || $urls === []) {
            return;
        }

        $ids = $cmd->params['frame_library_item_ids']
            ?? ($cmd->params['frame_library_item_ids[]'] ?? null);
        if ($ids === null || $ids === '' || $ids === []) {
            throw new DomainException(
                'Frame URLs must be resolved from authorized library items.'
            );
        }
    }
}
