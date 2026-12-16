<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Services\Titler;
use Ai\Application\Commands\GenerateImageCommand;
use Ai\Application\Services\PrivateModeContext;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Image\ImageServiceInterface;
use Ai\Application\Services\OptionalTitleGenerator;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Infrastructure\Services\InputMediaStore;
use Billing\Domain\Services\BillingService;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class GenerateImageCommandHandler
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

    public function handle(GenerateImageCommand $cmd): ImageEntity
    {
        ini_set('max_execution_time', '0');

        $ws = $cmd->workspace instanceof WorkspaceEntity
            ? $cmd->workspace
            : $this->wsRepo->ofId($cmd->workspace);

        $user = $cmd->user instanceof UserEntity
            ? $cmd->user
            : $this->userRepo->ofId($cmd->user);

        \Ai\Domain\Services\SourceParamPolicy::assertDerivedKeysHaveTheirId($cmd->params);
        $this->assertSourceImageIsReadable($cmd, $ws, $user);

        if (!$ws->isModelGranted($cmd->model)) {
            throw new ModelNotAccessibleException($cmd->model);
        }

        $this->billing->assertCanConsume($ws, $cmd->model);
        $this->models?->assertUsable($cmd->model);
        // g02: the platform's content rules, before any provider sees the request.
        $this->content?->assertAllowed(is_string($cmd->params['prompt'] ?? null) ? $cmd->params['prompt'] : null, 'image', (string) $ws->getId(), (string) $user->getId(), $cmd->model->value);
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

        $service = $this->factory->create(
            ImageServiceInterface::class,
            $cmd->model
        );

        // Before the provider runs, not after: OpenAi\ImageService moves the
        // uploaded file, after which the stream cannot be read again. The
        // params themselves go through untouched, so every provider keeps
        // handling its uploads exactly as it does today.
        $files = $this->inputs->storeAll($cmd->params, $ws, $user);

        try {
            $entity = $service->generateImage(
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
            // The image already exists and has already been paid for at the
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

    private function assertSourceImageIsReadable(
        GenerateImageCommand $cmd,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): void {
        $sourceIds = [];
        $legacyId = trim((string) ($cmd->params['source_image_id'] ?? ''));
        if ($legacyId !== '') {
            $sourceIds[] = $legacyId;
        }

        $listed = $cmd->params['source_image_ids']
            ?? ($cmd->params['source_image_ids[]'] ?? []);
        foreach (is_array($listed) ? $listed : [$listed] as $sourceId) {
            $sourceId = is_scalar($sourceId) ? trim((string) $sourceId) : '';
            if ($sourceId !== '') {
                $sourceIds[] = $sourceId;
            }
        }

        foreach (array_unique($sourceIds) as $sourceId) {
            $id = new Id($sourceId);
            $source = $this->repo->ofId($id);
            if (
                !$source instanceof ImageEntity
                || !$this->libraryReadPolicy->isGranted($user, $source, $workspace)
            ) {
                throw new LibraryItemNotFoundException($id);
            }
        }
    }
}
