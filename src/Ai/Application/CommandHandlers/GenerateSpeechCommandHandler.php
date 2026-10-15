<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Services\Titler;
use Ai\Application\Commands\GenerateSpeechCommand;
use Ai\Application\Services\OptionalTitleGenerator;
use Ai\Application\Services\PrivateModeContext;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Speech\SpeechServiceInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\RequestParams;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Shared\Infrastructure\FileSystem\CdnInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use Voice\Domain\Entities\VoiceEntity;
use Voice\Domain\Exceptions\VoiceNotAccessibleException;
use Voice\Domain\Services\VoiceUsagePolicy;
use Voice\Domain\VoiceRepositoyInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class GenerateSpeechCommandHandler
{
    public function __construct(
        private Titler $titler,
        private AiServiceFactoryInterface $factory,
        private WorkspaceRepositoryInterface $wsRepo,
        private UserRepositoryInterface $userRepo,
        private VoiceRepositoyInterface $voiceRepo,
        private LibraryItemRepositoryInterface $repo,
        private CdnInterface $cdn,
        private BillingService $billing,
        private VoiceUsagePolicy $voiceUsagePolicy,
        private ?OptionalTitleGenerator $titles = null,
        private ?\Ai\Application\Services\ModelGate $models = null,
        private ?\Ai\Application\Services\ContentGuard $content = null,
        private PrivateModeContext $privateMode = new PrivateModeContext(),
    ) {}

    public function handle(GenerateSpeechCommand $cmd): SpeechEntity
    {
        $ws = $cmd->workspace instanceof WorkspaceEntity
            ? $cmd->workspace
            : $this->wsRepo->ofId($cmd->workspace);

        $user = $cmd->user instanceof UserEntity
            ? $cmd->user
            : $this->userRepo->ofId($cmd->user);

        $voice = $cmd->voice instanceof VoiceEntity
            ? $cmd->voice
            : $this->voiceRepo->ofId($cmd->voice);

        if (!$this->voiceUsagePolicy->isGranted($user, $voice, $ws)) {
            throw new VoiceNotAccessibleException();
        }

        if (!$ws->isModelGranted($voice->getModel())) {
            throw new ModelNotAccessibleException($voice->getModel());
        }

        $this->billing->assertCanConsume($ws, $voice->getModel());
        $this->models?->assertUsable($voice->getModel());
        // g02: the platform's content rules, before any provider sees the request.
        $this->content?->assertAllowed(is_string($cmd->params['prompt'] ?? null) ? $cmd->params['prompt'] : null, 'voice', (string) $ws->getId(), (string) $user->getId(), $voice->getModel()->value);

        $service = $this->factory->create(
            SpeechServiceInterface::class,
            $voice->getModel()
        );

        $resp = $service->generateSpeech(
            $voice,
            $cmd->params
        );

        $resp->audioContent->rewind();
        $content = $resp->audioContent->getContents();

        // Save image to CDN
        $name = $this->cdn->generatePath('mp3', $ws, $user);
        $this->cdn->write($name, $content);

        $file = new FileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($name),
            new Url($this->cdn->getUrl($name)),
            new Size(strlen($content))
        );

        if ($cmd->title !== null) {
            $title = $cmd->title;
            $titleCost = new CreditCount(0);
        } elseif (isset($cmd->params['prompt'])) {
            // The audio already exists and has already been paid for at the
            // provider. A failed title falls back to the same default an
            // untitled request would have got, rather than losing the speech.
            $titleResp = ($this->titles ??= new OptionalTitleGenerator($this->titler))
                ->generate($ws, new Content($cmd->params['prompt']), $user->getLanguage());

            $title = $titleResp?->title ?? 'Untitled Speech';
            $titleCost = $titleResp?->cost ?? new CreditCount(0);
        } else {
            $title = 'Untitled Speech';
            $titleCost = new CreditCount(0);
        }

        /** @var CreditCount */
        $cost = $resp->cost;
        $cost = new CreditCount(
            (float) $cost->value + (float) $titleCost->value
        );

        $entity = new SpeechEntity(
            $ws,
            $user,
            $file,
            $title,
            new Content($cmd->params['prompt'] ?? null),
            $voice,
            RequestParams::fromArray($cmd->params),
            $cost
        );

        $this->privateMode->apply($entity);
        $this->repo->add($entity);
        $this->billing->consume($ws, $cost, $voice->getModel());

        return $entity;
    }
}
