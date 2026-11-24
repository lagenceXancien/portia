<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\FalAi;

use Ai\Application\Commands\GenerateSpeechCommand;
use Ai\Domain\Entities\FalKlingVoiceEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\DomainException;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderAudioUpload;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderStorageReader;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use Voice\Domain\Entities\VoiceEntity;
use Voice\Domain\VoiceRepositoyInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

class KlingVoiceService
{
    public const MODE_AUTO = 'auto';
    public const MODE_AVATAWORK = 'avatawork';
    public const MODE_RECORD = 'record';
    public const MODE_UPLOAD = 'upload';

    public const SOURCE_AVATAWORK = 'avatawork_voice';
    public const SOURCE_RECORDING = 'recording';
    public const SOURCE_UPLOAD = 'upload';

    private const CREATE_VOICE_ENDPOINT = '/fal-ai/kling-video/create-voice';
    /** The tariff key of a clone (g01): fal bills 0.007 USD per voice. */
    public const CLONE_MODEL = 'fal-ai/kling-video/create-voice';
    private const AVATAWORK_SAMPLE_PROMPT = 'Hello, this is my Avatawork voice sample '
        . 'for cinematic video narration. I will speak clearly for a few seconds '
        . 'so the video model can learn the tone, rhythm, and natural character '
        . 'of this voice.';

    public function __construct(
        private Client $client,
        private CdnInterface $cdn,
        private EntityManagerInterface $em,
        private Dispatcher $dispatcher,
        private VoiceRepositoyInterface $voiceRepo,
        private ?\Ai\Infrastructure\Services\CostCalculator $calculator = null,
        private ?\Billing\Domain\Services\BillingService $billing = null,
        private ?\Voice\Application\Services\LikenessConsent $consent = null,
        #[\Easy\Container\Attributes\Inject('option.features.voiceover.is_voice_cloning_enabled')]
        private bool $cloningEnabled = false,
    ) {
    }

    public function resolveVoiceId(
        array $card,
        array $params,
        WorkspaceEntity $workspace,
        UserEntity $user
    ): ?string {
        if (!$this->shouldResolveVoice($card, $params)) {
            return null;
        }

        $mode = (string) ($params['voice_mode'] ?? self::MODE_AUTO);
        if ($mode === self::MODE_AUTO || $mode === '') {
            return null;
        }

        $sourceId = trim((string) ($params['voice_source_id'] ?? ''));
        if ($sourceId === '') {
            throw new DomainException('Choose or prepare a voice before generating audio.');
        }

        $prepared = $this->findPreparedVoiceById($sourceId, $workspace, $user);
        if ($prepared) {
            return $prepared->getFalVoiceId();
        }

        if ($mode === self::MODE_AVATAWORK) {
            return $this->prepareFromAvataworkVoice($workspace, $user, $sourceId)->getFalVoiceId();
        }

        throw new DomainException('Prepare the voice sample before generating audio.');
    }

    public function prepareFromAvataworkVoice(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $voiceId
    ): FalKlingVoiceEntity {
        /** @var VoiceEntity $voice */
        $voice = $this->voiceRepo->ofId(new Id($voiceId));
        $sourceHash = hash('sha256', implode(':', [
            self::SOURCE_AVATAWORK,
            $voiceId,
            (string) ($voice->getSampleUrl()->value ?? ''),
        ]));

        $cached = $this->findCachedVoice($workspace, self::SOURCE_AVATAWORK, $sourceHash);
        if ($cached) {
            return $cached;
        }

        $cmd = new GenerateSpeechCommand($workspace, $user, $voice);
        $cmd->param('prompt', self::AVATAWORK_SAMPLE_PROMPT);
        $cmd->title('Kling voice sample');

        /** @var SpeechEntity $speech */
        $speech = $this->dispatcher->dispatch($cmd);
        $file = $speech->getOutputFile();
        $audioContent = ProviderStorageReader::read(
            $this->cdn,
            $file->getObjectKey()->value,
            25 * 1024 * 1024,
        );
        $validated = ProviderAudioUpload::fromBytes(
            $audioContent,
            'audio/mpeg',
            'avatawork-voice-sample.mp3',
        );
        $audioUrl = $this->uploadVoiceSampleToFalCdn(
            $validated->contents,
            $validated->filename,
            $validated->contentType,
        );

        $entity = $this->createKlingVoice(
            $workspace,
            $user,
            self::SOURCE_AVATAWORK,
            $voiceId,
            $sourceHash,
            $audioUrl,
            $voice->getName()->value
        );

        $this->em->flush();

        return $entity;
    }

    public function prepareFromUploadedAudio(
        WorkspaceEntity $workspace,
        UserEntity $user,
        UploadedFileInterface $file,
        string $sourceType,
        ?string $label = null,
        bool $consented = false,
    ): FalKlingVoiceEntity {
        // g01: a person's voice is cloned only with the admin's switch on, their stored consent,
        // within the plan's voice cap, and paid.
        if (!$this->cloningEnabled) {
            throw new DomainException('Le clonage de voix est désactivé sur cette plateforme.');
        }
        if (!$consented) {
            throw new DomainException('Confirmez que cette voix est la vôtre, ou que vous avez l’accord écrit de la personne, avant de la cloner.');
        }
        $sourceType = $sourceType === self::SOURCE_RECORDING ? self::SOURCE_RECORDING : self::SOURCE_UPLOAD;
        $validated = ProviderAudioUpload::fromUploadedFile($file);
        $contents = $validated->contents;

        $sourceHash = hash('sha256', $contents);
        $cached = $this->findCachedVoice($workspace, $sourceType, $sourceHash);
        if ($cached) {
            return $cached;
        }
        $this->assertWithinVoiceCap($workspace);
        if (!$this->consent) {
            throw new DomainException('Le consentement ne peut pas être conservé : le clonage est refusé.');
        }
        $this->consent->record($user, $workspace, 'voice', 'kling', $sourceHash);

        $audioUrl = $this->uploadVoiceSampleToFalCdn(
            $contents,
            $validated->filename,
            $validated->contentType,
        );

        $entity = $this->createKlingVoice(
            $workspace,
            $user,
            $sourceType,
            null,
            $sourceHash,
            $audioUrl,
            $label ?: ($sourceType === self::SOURCE_RECORDING ? 'Recorded voice' : 'Uploaded voice sample')
        );

        $this->em->flush();

        return $entity;
    }

    public function toSafeArray(FalKlingVoiceEntity $voice): array
    {
        return [
            'id' => (string) $voice->getId(),
            'label' => $voice->getLabel(),
            'status' => $voice->getStatus(),
            'source_type' => $voice->getSourceType(),
        ];
    }

    /** Voices cloned from a person's audio count with the plan's cloned voices (0 = cloning off). */
    private function assertWithinVoiceCap(WorkspaceEntity $workspace): void
    {
        $cap = $workspace->getSubscription()?->getPlan()->getConfig()->voiceover->cap;
        if (!$workspace->getSubscription() || $cap === 0) {
            throw new DomainException('Le clonage de voix n’est pas inclus dans votre forfait.');
        }
        if ($cap === null) {
            return;
        }
        $cloned = (int) $this->em->createQueryBuilder()->select('COUNT(v.id)')->from(FalKlingVoiceEntity::class, 'v')
            ->where('v.workspace = :workspace')->andWhere('v.sourceType IN (:types)')
            // As bytes: the entity never matched its binary id, so the cap counted no cloned voice (27/10).
            ->setParameter(
                'workspace',
                $workspace->getId()->getValue()->getBytes(),
                \Doctrine\DBAL\ParameterType::BINARY,
            )
            ->setParameter('types', [self::SOURCE_UPLOAD, self::SOURCE_RECORDING])
            ->getQuery()->getSingleScalarResult();
        if ($workspace->getVoiceCount() + $cloned >= $cap) {
            throw new DomainException('Votre forfait a atteint son nombre de voix clonées.');
        }
    }

    private function createKlingVoice(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $sourceType,
        ?string $sourceId,
        string $sourceHash,
        string $audioUrl,
        string $label
    ): FalKlingVoiceEntity {
        // g01: a clone is paid like any generation; without a tariff it would be free, so it is refused.
        $model = new \Ai\Domain\ValueObjects\Model(self::CLONE_MODEL);
        if ($this->calculator && !$this->calculator->isPriced($model)) {
            throw new DomainException('Le clonage de voix n’a pas encore de tarif : il est fermé pour l’instant.');
        }
        $this->billing?->assertCanConsume($workspace, $model);
        try {
            $resp = $this->client->sendSynchronousRequest(
                'POST',
                self::CREATE_VOICE_ENDPOINT,
                ['voice_url' => $audioUrl]
            );
        } catch (Throwable $th) {
            throw new ApiException(
                'Kling could not use this voice sample. Use a clean single-voice audio between 5 and 30 seconds.',
                previous: $th
            );
        }

        $content = json_decode(ProviderResponseReader::read($resp), true);
        $falVoiceId = is_array($content) ? trim((string) ($content['voice_id'] ?? '')) : '';
        if ($falVoiceId === '') {
            throw new ApiException('Kling didn’t return a usable voice.');
        }

        $entity = new FalKlingVoiceEntity(
            $workspace,
            $user,
            $sourceType,
            $sourceId,
            $sourceHash,
            $falVoiceId,
            $audioUrl,
            $label
        );

        $this->em->persist($entity);
        if ($this->calculator && $this->billing) {
            $this->billing->consume($workspace, $this->calculator->calculate(1, $model), $model);
        }

        return $entity;
    }

    private function findCachedVoice(
        WorkspaceEntity $workspace,
        string $sourceType,
        string $sourceHash
    ): ?FalKlingVoiceEntity {
        $voice = $this->em->getRepository(FalKlingVoiceEntity::class)->findOneBy([
            'workspace' => $workspace,
            'sourceType' => $sourceType,
            'sourceHash' => $sourceHash,
            'status' => FalKlingVoiceEntity::STATUS_READY,
        ]);

        return $voice instanceof FalKlingVoiceEntity ? $voice : null;
    }

    private function findPreparedVoiceById(
        string $id,
        WorkspaceEntity $workspace,
        UserEntity $user
    ): ?FalKlingVoiceEntity {
        try {
            $voice = $this->em->find(FalKlingVoiceEntity::class, new Id($id));
        } catch (Throwable) {
            return null;
        }

        if (!$voice instanceof FalKlingVoiceEntity) {
            return null;
        }

        if (!$voice->getWorkspace()->getId()->equals($workspace->getId())) {
            return null;
        }

        if (!$voice->getUser()->getId()->equals($user->getId())) {
            return null;
        }

        return $voice->getStatus() === FalKlingVoiceEntity::STATUS_READY ? $voice : null;
    }

    private function shouldResolveVoice(array $card, array $params): bool
    {
        if (!filter_var($params['generate_audio'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        $features = $card['config']['product']['features'] ?? [];
        if (in_array('voice', $features, true)) {
            return true;
        }

        foreach ($card['config']['params'] ?? [] as $param) {
            if (($param['key'] ?? null) === 'generate_audio') {
                return true;
            }
        }

        return false;
    }

    private function uploadVoiceSampleToFalCdn(
        string $contents,
        string $filename,
        string $contentType
    ): string {
        try {
            return $this->client->uploadFileToCdn(
                $contents,
                $filename,
                $contentType
            );
        } catch (Throwable $th) {
            throw new ApiException(
                'Unable to upload the voice sample for Kling. Please try again.',
                previous: $th
            );
        }
    }
}
