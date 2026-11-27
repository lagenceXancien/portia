<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Services\Titler;
use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Application\Services\OptionalTitleGenerator;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Application\Services\PrivateModeContext;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\Video\VideoServiceInterface;
use Ai\Infrastructure\Services\InputMediaStore;
use Billing\Domain\Services\BillingService;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class GenerateVideoCommandHandler
{
    public function __construct(
        private Titler $titler,
        private AiServiceFactoryInterface $factory,
        private WorkspaceRepositoryInterface $wsRepo,
        private UserRepositoryInterface $userRepo,
        private LibraryItemRepositoryInterface $repo,
        private BillingService $billing,
        private InputMediaStore $inputs,
        private LibraryItemReadPolicy $libraryReadPolicy,
        private ?OptionalTitleGenerator $titles = null,
        private ?\Ai\Application\Services\ModelGate $models = null,
        private ?\Ai\Application\Services\ContentGuard $content = null,
        private ?\Voice\Application\Services\LikenessConsent $likeness = null,
        private PrivateModeContext $privateMode = new PrivateModeContext(),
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

        \Ai\Domain\Services\SourceParamPolicy::assertDerivedKeysHaveTheirId($cmd->params);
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
        $this->models?->assertUsable($cmd->model);
        // g02: the platform's content rules, before any provider sees the request.
        $this->content?->assertAllowed(is_string($cmd->params['prompt'] ?? null) ? $cmd->params['prompt'] : null, 'video', (string) $ws->getId(), (string) $user->getId(), $cmd->model->value);
        // g02: a model that works on a real person's face or body needs their consent, kept as proof.
        $faceConsent = filter_var($cmd->params['face_consent'] ?? false, FILTER_VALIDATE_BOOLEAN);
        unset($cmd->params['face_consent']);
        if (!$cmd->syntheticFaces && $this->models?->takesAFace($cmd->model)) {
            if (!$faceConsent) {
                throw new \Ai\Domain\Exceptions\ContentRefusedException([], 'Ce modèle travaille sur le visage ou le corps d’une vraie personne : confirmez que c’est vous, ou que vous avez son accord écrit (case à cocher du Studio).');
            }
            $sample = $cmd->params;
            array_walk_recursive($sample, function (&$value) { if ($value instanceof \Psr\Http\Message\UploadedFileInterface) { $value = [$value->getClientFilename(), $value->getSize()]; } });
            $this->likeness?->record($user, $ws, 'face', $cmd->model->value, hash('sha256', (string) json_encode($sample)));
        }

        // Create service
        $service = $this->factory->create(
            VideoServiceInterface::class,
            $cmd->model
        );

        // Before the provider runs, not after: a provider is free to consume
        // the uploaded stream, and some do so destructively. The params
        // themselves go through untouched, so every provider keeps handling
        // its uploads exactly as it does today.
        $files = $this->inputs->storeAll($cmd->params, $ws, $user);

        try {
            $entity = $service->generateVideo(
                $ws,
                $user,
                $cmd->model,
                $cmd->params
            );
        } catch (Throwable $th) {
            $this->inputs->discard($files);
            throw $th;
        }

        if ($cmd->title !== null) {
            $entity->setTitle($cmd->title);
        } elseif (is_null($entity->getTitle()->value) && isset($cmd->params['prompt'])) {
            // The video already exists and has already been paid for at the
            // provider. A title is worth an attempt, never the result.
            $titleResp = ($this->titles ??= new OptionalTitleGenerator($this->titler))
                ->generate($ws, new Content($cmd->params['prompt']), $user->getLanguage());

            if ($titleResp !== null) {
                $entity->setTitle($titleResp->title);
                $entity->addCost($titleResp->cost);
            }
        }

        // Providers vary in what they leave behind -- some store their own
        // request body, all of them leave the upload objects in as `{}`. One
        // overwrite here makes `request_params` mean the same thing
        // everywhere: what the user submitted.
        $entity->setRequestParams(RequestParams::fromArray(
            InputMediaStore::sanitizeParams($cmd->recordedParams ?? $cmd->params)
        ));

        foreach ($files as $file) {
            $entity->addInputFile($file);
        }

        if ($cmd->preset) {
            $entity->setPreset($cmd->preset);
        }

        $this->privateMode->apply($entity);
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
