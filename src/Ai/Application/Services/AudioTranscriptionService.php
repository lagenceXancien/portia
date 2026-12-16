<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Transcription\TranscriptionServiceInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Transcription;
use Ai\Infrastructure\Services\AudioPreparation;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ElevenLabs\TranscriptionService as ElevenLabsTranscription;
use Ai\Infrastructure\Services\OpenAi\TranscriptionService as OpenAiTranscription;
use Billing\Domain\Services\CreditReservationService;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use InvalidArgumentException;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Infrastructure\Uploads\UploadKind;
use Shared\Infrastructure\Uploads\UploadPolicy;
use Shared\Infrastructure\Uploads\ValidatedUpload;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Ranger un audio, le transcrire, le facturer une fois.
 *
 * Trois entrées s'en servent : la dictée du chat, celle du mode agent, et
 * l'application Réunions. Chacune apporte ensuite ce qui lui est propre — un
 * message, une demande d'agent, un titre et une entité de transcription —
 * mais l'écriture du fichier, la réservation de crédits et le nettoyage en
 * cas d'échec n'existent qu'ici.
 */
class AudioTranscriptionService
{
    /** La limite du Chat, pour un audio comme pour une pièce jointe. */
    public const MAX_BYTES = 25 * 1024 * 1024;

    /**
     * OpenAI stops whisper-1 and gpt-4o-transcribe-diarize on 26/02/2027 (10/11). Each use takes the
     * first model the admin has switched on: the new one once enabled, the old one until then.
     */
    public const MEETING_MODELS = [ElevenLabsTranscription::SCRIBE, OpenAiTranscription::DIARIZE];
    /** Words with their times, for subtitles. */
    public const WORD_MODELS = [ElevenLabsTranscription::SCRIBE, 'whisper-1'];
    /** Text only: dictation. gpt-transcribe gives neither speakers nor times (refused, 10/11). */
    public const TEXT_MODELS = [OpenAiTranscription::TEXT, 'whisper-1'];

    public function __construct(
        private AiServiceFactoryInterface $factory,
        private StreamFactoryInterface $streamFactory,
        private CdnInterface $cdn,
        private ?PrivateStorageInterface $privateStorage = null,
        private ?UploadPolicy $uploadPolicy = null,
        private ?CreditReservationService $reservations = null,
        private ?CostCalculator $costCalculator = null,
        #[Inject('option.billing.charge_for_dictation')]
        private bool $chargeForDictation = true,
        private ?AudioPreparation $preparation = null,
        private ?ModelGate $models = null,
    ) {
    }

    /** The model a use of transcription runs today (one of the lists above). */
    public function modelFor(array $keys): Model
    {
        return $this->models?->firstUsable(...$keys) ?? new Model(end($keys));
    }

    /**
     * Une demande dictée, dans le chat ou en mode agent.
     *
     * @return array{content: Content, cost: CreditCount, file: FileEntity}
     */
    public function dictate(
        UploadedFileInterface $recording,
        WorkspaceEntity $workspace,
        ?UserEntity $user = null,
        string $runId = '',
        ?ValidatedUpload $upload = null,
    ): array {
        $stored = $this->transcribe(
            $recording,
            $workspace,
            $this->modelFor(self::TEXT_MODELS),
            'dictation',
            'chat/audio',
            $runId,
            $user,
            [],
            $upload,
            $this->chargeForDictation
        );

        return [
            'content' => new Content($stored->transcription->text),
            'cost' => $stored->cost,
            'file' => $stored->file,
        ];
    }

    /**
     * Range l'audio et le transcrit. L'échec libère les crédits réservés et
     * efface ce qui venait d'être écrit ; la suite de l'appelant, si elle
     * échoue, appelle `discard()`.
     *
     * @param array<string,mixed> $params
     */
    public function transcribe(
        UploadedFileInterface $file,
        WorkspaceEntity $workspace,
        Model $model,
        string $operation,
        string $folder,
        string $correlationId,
        ?UserEntity $user = null,
        array $params = [],
        ?ValidatedUpload $upload = null,
        bool $charge = true,
        bool $meeting = false,
    ): StoredTranscription {
        // A meeting may exceed the provider's 25 MB when ffmpeg can prepare it (t05, 28/09), or when the
        // provider hears a whole meeting at once (Scribe: 3 GB, 10 h per file).
        $whole = $model->value === ElevenLabsTranscription::SCRIBE;
        $prepared = $this->preparation?->available() === true;
        $long = $meeting && ($prepared || $whole);
        $upload ??= $this->uploadPolicy?->validate($file, $long ? UploadKind::MEETING : UploadKind::AUDIO);
        if ($upload === null) {
            $size = $file->getSize();
            if ($size !== null && $size > self::MAX_BYTES) {
                throw new InvalidArgumentException('The file exceeds the 25 MB limit for the chat.');
            }
        }

        $ext = $upload?->extension
            ?? strtolower(pathinfo((string) $file->getClientFilename(), PATHINFO_EXTENSION));
        if ($upload !== null) {
            $contents = $upload->contents;
        } else {
            $stream = $file->getStream();
            $stream->rewind();
            $contents = $stream->getContents();
        }

        $private = $this->privateStorage !== null;
        $name = $private
            ? $folder . '/' . Uuid::uuid4()->toString() . '.' . $ext
            : $this->cdn->generatePath($ext, $workspace, $user);
        $storage = $private ? $this->privateStorage : $this->cdn;
        $storage->write($name, $contents);
        $discard = function () use ($storage, $name): void {
            if ($storage->fileExists($name)) {
                $storage->delete($name);
            }
        };

        // The real length when ffmpeg can read it: what is reserved is what will be billed.
        $seconds = $long && $prepared ? $this->preparation->duration($contents, $ext) : null;
        $reservation = $this->reserve($workspace, $model, $operation, $correlationId, $seconds);

        try {
            $service = $this->factory->create(
                TranscriptionServiceInterface::class,
                $model
            );

            $parts = $long && !$whole && self::needsParts($seconds, $contents)
                ? $this->preparation->parts($contents, $ext)
                : [['bytes' => $contents, 'offset' => 0.0,
                    'filename' => $upload?->filename ?? (string) $file->getClientFilename(),
                    // Same normalisation the transcription API path applies:
                    // the browser records dictation into a WebM container
                    // that finfo reports as video/webm, which the provider
                    // rejects.
                    'mime_type' => $upload?->providerAudioMimeType() ?? (string) $file->getClientMediaType()]];
            [$transcription, $total] = self::merge($this->hear($service, $model, $parts, $params));

            $cost = $charge ? $total : new CreditCount(0);
            $this->reservations?->settle($reservation, $workspace, $cost, $model);

            return new StoredTranscription(
                $transcription,
                $cost,
                new FileEntity(
                    new Storage($private
                        ? PrivateStorageInterface::LOOKUP_KEY
                        : $this->cdn->getAdapterLookupKey()),
                    new ObjectKey($name),
                    $private ? new Url() : new Url($this->cdn->getUrl($name)),
                    new Size($upload?->size ?? $file->getSize())
                ),
                $discard
            );
        } catch (Throwable $th) {
            $this->reservations?->release($reservation, $workspace);
            $discard();

            throw $th;
        }
    }

    /**
     * Each part heard, with its offset. The first part's voices become references for the others (t05):
     * « A » stays the same person. The others are heard at once when the provider can (27/10).
     *
     * @param list<array{bytes: string, offset: float, filename: string, mime_type: string}> $parts
     * @return list<array{0: float, 1: \Ai\Domain\Transcription\GenerateTranscriptionResponse}>
     */
    private function hear(TranscriptionServiceInterface $service, Model $model, array $parts, array $params): array
    {
        $one = fn (array $part, array $params) => $service->generateTranscription(
            $model,
            $this->streamFactory->createStream($part['bytes']),
            ['filename' => $part['filename'], 'mime_type' => $part['mime_type']] + $params,
        );
        $first = array_shift($parts);
        $response = $one($first, $params);
        $heard = [[$first['offset'], $response]];
        if ($parts === []) {
            return $heard;
        }
        $known = $this->voices($first['bytes'], $response->transcription);
        $params += $known !== [] ? ['known_speakers' => $known] : [];
        if ($service instanceof OpenAiTranscription) {
            foreach ($service->generateTranscriptions($model, $parts, $params) as $i => $answer) {
                $heard[] = [$parts[$i]['offset'], $answer];
            }

            return $heard;
        }
        foreach ($parts as $part) {
            $heard[] = [$part['offset'], $one($part, $params)];
        }

        return $heard;
    }

    /**
     * Cut when too long for the provider, or when the length can't be read (a browser recording):
     * a 67 min meeting under 24 MB went whole and was refused (27/10).
     */
    private static function needsParts(?float $seconds, string $contents): bool
    {
        return $seconds === null || $seconds > AudioPreparation::PART_SECONDS
            || strlen($contents) > AudioPreparation::PART_MAX_BYTES;
    }

    /**
     * Up to four voices of a part, 2 to 10 s each from the speaker's longest turn,
     * named speaker_A… so they cannot be mistaken for the letters of new voices.
     *
     * @return array<string,string> name => data URL
     */
    private function voices(string $bytes, Transcription $part): array
    {
        $longest = [];
        foreach ($part->segments as $segment) {
            $speaker = $segment['speaker'] ?? null;
            $length = $segment['end'] - $segment['start'];
            if ($speaker === null || $length < 2.0) { continue; }
            if (!isset($longest[$speaker]) || $length > $longest[$speaker]['end'] - $longest[$speaker]['start']) { $longest[$speaker] = $segment; }
        }
        $voices = [];
        foreach (array_slice($longest, 0, 4, true) as $speaker => $segment) {
            $clip = $this->preparation?->clip($bytes, 'webm', $segment['start'], min(10.0, $segment['end'] - $segment['start']));
            if ($clip !== null) { $voices['speaker_' . $speaker] = 'data:audio/webm;base64,' . base64_encode($clip); }
        }
        return $voices;
    }

    /**
     * One transcription from the parts of a long meeting: timestamps shifted by
     * each part's offset, costs added.
     *
     * @param list<array{0: float, 1: \Ai\Domain\Transcription\GenerateTranscriptionResponse}> $responses
     * @return array{0: Transcription, 1: CreditCount}
     */
    private static function merge(array $responses): array
    {
        if (count($responses) === 1) { return [$responses[0][1]->transcription, $responses[0][1]->cost]; }
        $texts = []; $segments = []; $duration = 0.0; $cost = 0.0; $language = null;
        foreach ($responses as [$offset, $response]) {
            $part = $response->transcription;
            $texts[] = trim($part->text);
            $language ??= $part->language;
            $duration = max($duration, $offset + (float) $part->duration);
            $cost += (float) $response->cost->value;
            foreach ($part->segments as $segment) {
                $shifted = ['start' => $segment['start'] + $offset, 'end' => $segment['end'] + $offset] + $segment;
                // A reference voice gets its letter back; a voice first heard in this part is marked with it (« 2·A »).
                if (isset($segment['speaker']) && $offset > 0) {
                    $shifted['speaker'] = str_starts_with($segment['speaker'], 'speaker_')
                        ? substr($segment['speaker'], 8)
                        : (int) round($offset / AudioPreparation::PART_SECONDS + 1) . '·' . $segment['speaker'];
                }
                $segments[] = $shifted;
            }
        }
        return [new Transcription(implode("\n", $texts), $language, $duration, $segments), new CreditCount($cost)];
    }

    private function reserve(
        WorkspaceEntity $workspace,
        Model $model,
        string $operation,
        string $correlationId,
        ?float $seconds = null,
    ): ?string {
        if ($this->reservations === null || $this->costCalculator === null) {
            return null;
        }

        return $this->reservations->reserve(
            $workspace,
            $seconds !== null ? $this->costCalculator->calculate($seconds, $model) : $this->costCalculator->estimate($model),
            $model,
            $operation,
            $correlationId
        );
    }
}
