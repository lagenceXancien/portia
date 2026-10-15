<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\GenerateCompositionCommand;
use Ai\Domain\Composition\CompositionServiceInterface;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\ValueObjects\CompositionDetails;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\Title;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\ValueObjects\CreditCount;
use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\BlurhashGenerator;
use Easy\Container\Attributes\Inject;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Shared\Infrastructure\FileSystem\CdnInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class GenerateCompositionCommandHandler
{
    public function __construct(
        private AiServiceFactoryInterface $factory,
        private WorkspaceRepositoryInterface $wsRepo,
        private UserRepositoryInterface $userRepo,
        private LibraryItemRepositoryInterface $repo,
        private CdnInterface $cdn,
        private EventDispatcherInterface $dispatcher,
        private ModelRegistry $registry,

        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,

        private ?BillingService $billing = null,
        private ?\Ai\Application\Services\ModelGate $models = null,
        private ?\Ai\Application\Services\ContentGuard $content = null,
    ) {}

    /**
     * @return CompositionEntity[]
     */
    public function handle(GenerateCompositionCommand $cmd): array
    {
        $ws = $cmd->workspace instanceof WorkspaceEntity
            ? $cmd->workspace
            : $this->wsRepo->ofId($cmd->workspace);

        $user = $cmd->user instanceof UserEntity
            ? $cmd->user
            : $this->userRepo->ofId($cmd->user);

        if ($this->billing !== null) {
            $this->billing->assertCanConsume($ws, $cmd->model);
        } elseif (
            !is_null($ws->getTotalCreditCount()->value)
            && (float) $ws->getTotalCreditCount()->value <= 0
        ) {
            throw new InsufficientCreditsException();
        }
        $this->models?->assertUsable($cmd->model);
        // g02: the platform's content rules, before any provider sees the request.
        $this->content?->assertAllowed(is_string($cmd->params['prompt'] ?? null) ? $cmd->params['prompt'] : null, 'music', (string) $ws->getId(), (string) $user->getId(), $cmd->model->value);

        if (!$ws->isModelGranted($cmd->model) && !$this->isLegacyComposerModelGranted($ws, $cmd->model->value)) {
            throw new ModelNotAccessibleException($cmd->model);
        }

        // Create service
        $service = $this->factory->create(
            CompositionServiceInterface::class,
            $cmd->model
        );

        // Generate isolated voice
        $resp = $service->generateComposition(
            $cmd->model,
            $cmd->params
        );

        $entities = [];
        foreach ($resp as $composition) {
            $entities[] = $this->store($ws, $user, $cmd->model, $cmd->params, $composition);
        }

        return $entities;
    }

    /**
     * Range une musique générée : fichier sur le CDN, élément de Bibliothèque,
     * débit de l'espace. Le veilleur d'un Agent s'en sert quand fal a fini.
     */
    public function store(WorkspaceEntity $ws, UserEntity $user, \Ai\Domain\ValueObjects\Model $model, array $params, \Ai\Domain\Composition\CompositionResponse $composition): CompositionEntity
    {
        $content = '';
        while (!$composition->audioContent->eof()) {
            $content .= $composition->audioContent->read(1);
        }

        // Save output file to CDN
        $extension = preg_replace('/[^a-z0-9]/i', '', $composition->extension) ?: 'mp3';
        $name = $this->cdn->generatePath($extension, $ws, $user);
        $this->cdn->write($name, $content);

        $outputFile = new FileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($name),
            new Url($this->cdn->getUrl($name)),
            new Size(strlen($content))
        );

        $img = $composition->image;
        $imgFile = null;
        if ($img) {
            $width = imagesx($img);
            $height = imagesy($img);

            // Convert image to PNG
            ob_start();
            imagepng($img);
            $content = ob_get_contents(); // read from buffer
            ob_end_clean();

            // Save image to CDN
            $name = $this->cdn->generatePath('png', $ws, $user);
            $this->cdn->write($name, $content);

            $imgFile = new ImageFileEntity(
                new Storage($this->cdn->getAdapterLookupKey()),
                new ObjectKey($name),
                new Url($this->cdn->getUrl($name)),
                new Size(strlen($content)),
                new Width($width),
                new Height($height),
                BlurhashGenerator::generateBlurHash($img, $width, $height),
            );
        }

        /** @var CreditCount */
        $cost = $composition->cost;

        $entity = new CompositionEntity(
            $ws,
            $user,
            $model,
            $composition->title ?? new Title(),
            $composition->details ?? new CompositionDetails(),
            $outputFile,
            $imgFile,
            RequestParams::fromArray($params),
            $cost
        );

        $this->repo->add($entity);
        if ($this->billing !== null) {
            $this->billing->consume($ws, $cost, $model);
        } else {
            $ws->deductCredit($cost, $this->negativeBalance);
            $this->dispatcher->dispatch(new CreditUsageEvent($ws, $cost));
        }

        return $entity;
    }

    private function isLegacyComposerModelGranted(WorkspaceEntity $workspace, string $model): bool
    {
        $subscription = $workspace->getSubscription();
        if (!$subscription) {
            return true;
        }

        $config = $subscription->getPlan()->getConfig();
        if (!$config->composer->isEnabled || $config->models === null) {
            return false;
        }

        $compositionKeys = $this->getEnabledCompositionModelKeys();
        if (!in_array($model, $compositionKeys, true)) {
            return false;
        }

        foreach ($compositionKeys as $key) {
            if (array_key_exists($key, $config->models)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return string[]
     */
    private function getEnabledCompositionModelKeys(): array
    {
        $keys = [];
        foreach ($this->registry->getRegistry()['directory'] ?? [] as $service) {
            foreach ($service['models'] ?? [] as $model) {
                if (($model['type'] ?? null) === 'composition' && ($model['enabled'] ?? false)) {
                    $keys[] = $model['key'];
                }
            }
        }

        return array_values(array_unique($keys));
    }
}
