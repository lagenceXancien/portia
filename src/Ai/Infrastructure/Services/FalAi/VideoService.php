<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\FalAi;

use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Exceptions\FrameLimitExceededException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\InvalidFrameRolesException;
use Ai\Domain\Exceptions\MediaInputExcludedException;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\State;
use Ai\Domain\Video\VideoServiceInterface;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderImageUpload;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaInspector;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderStorageReader;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderUploadReader;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;
use User\Domain\Entities\UserEntity;
use Traversable;

class VideoService implements VideoServiceInterface
{
    /** How many frames a start/end endpoint takes: the first and the last. */
    private const START_END_FRAME_CAPACITY = 2;

    private ?array $models = null;

    public function __construct(
        private Client $client,
        private Helper $helper,
        private CostCalculator $calc,
        private ModelRegistry $registry,
        private CdnInterface $cdn,
        private EntityManagerInterface $em,
        private KlingVoiceService $klingVoiceService,
        private ?BillingService $billing = null,
    ) {
    }

    #[Override]
    public function generateVideo(
        WorkspaceEntity $workspace,
        UserEntity $user,
        Model $model,
        ?array $params = null
    ): VideoEntity {
        $params ??= [];
        $this->parseDirectory();

        $card = $this->models[$model->value] ?? null;
        if (!$card) {
            throw new DomainException('Unsupported model: ' . $model->value);
        }

        // Refused before the reservation: nothing is held for a request that cannot run.
        if (isset($card['config']['frames'])) {
            $this->assertWithinFrameLimit(
                $this->countFrames($params),
                (int) ($card['config']['frames']['limit'] ?? 1)
            );
        }

        // Same refusal for roles the card cannot honour, before the reservation (#443). The
        // normalized roles are what gets stored with the item.
        $roles = $this->resolveFrameRoles($params, $card, checkMedia: true);
        if ($roles !== null) {
            $params['frame_roles'] = $roles['roles'];
        }

        $this->assertNoExcludedMediaInput($card['config']['media_inputs'] ?? [], $params);

        $requiresPrompt = ($card['config']['prompt'] ?? true) !== false;
        if ($requiresPrompt && !$this->hasPromptInput($params)) {
            throw new DomainException('A prompt is required.');
        }

        // Un lipsync, des bruitages, un agrandissement se paient selon la vidéo fournie.
        $inputSeconds = $this->inputSeconds($params);
        $seconds = $inputSeconds !== null ? ['input_seconds' => $inputSeconds] : [];
        $estimate = $this->calc->estimate($model, params: $params + $seconds);
        if ($this->billing !== null) {
            $this->billing->reserve($workspace, $estimate, $model);
        } else {
            if (!$workspace->hasSufficientCredit($estimate)) {
                throw new InsufficientCreditsException();
            }
            $workspace->allocate($estimate);
        }
        $this->em->flush(); // Save the workspace with the allocated credits

        $storedParams = $params;
        $this->stripSourceVideoParams($storedParams);

        $entity = new VideoEntity(
            $workspace,
            $user,
            $model,
            RequestParams::fromArray($storedParams)
        );

        try {
            [$endpoint, $body] = $this->buildRequestPayload(
                $card,
                $model,
                $params,
                $workspace,
                $user
            );
        } catch (Throwable $th) {
            $this->releaseReservation($workspace, $estimate, $model);
            throw $th;
        }

        $framePath = $this->framePath($card, $params, $endpoint, $body);
        if ($framePath !== null) {
            $entity->addMeta('frame_path', $framePath);
        }

        $query = [];
        $callbackUrl = $this->helper->getCallBackUrl($entity);
        if ($callbackUrl !== null) {
            $query['fal_webhook'] = $callbackUrl;
        }

        try {
            $resp = $this->client->sendRequest(
                'POST',
                $endpoint,
                $body,
                $query
            );
        } catch (Throwable $th) {
            $this->releaseReservation($workspace, $estimate, $model);
            throw $th;
        }

        $content = ProviderResponseReader::read($resp);
        $content = json_decode($content);

        $this->client->queuePath((string) ($content->response_url ?? ''));
        // Only what was really reserved (#703): a workspace on its own provider
        // key, or an Agent's take paid by its mission, reserved nothing here.
        $billable = $this->billing === null || $this->billing->isBillable($workspace, $model);
        $entity->addMeta('reserved_credit', $billable ? $estimate->value : 0);
        // Sa facture, rapportée à cette durée, fera l'estimation suivante (CostCalculator).
        if ($inputSeconds !== null) { $entity->addMeta('input_seconds', $inputSeconds); }
        $entity->addMeta('falai_id', $content->request_id);
        $entity->addMeta('falai_response_url', $content->response_url);

        if (isset($content->status_url)) {
            $this->client->queuePath((string) $content->status_url);
            $entity->addMeta('falai_status_url', $content->status_url);
        }

        if (isset($content->cancel_url)) {
            $this->client->queuePath((string) $content->cancel_url);
            $entity->addMeta('falai_cancel_url', $content->cancel_url);
        }

        $entity->setState(State::QUEUED);

        return $entity;
    }

    /**
     * The reverse of the reservation above, written at once: an error
     * response discards every change left unflushed.
     */
    private function releaseReservation(
        WorkspaceEntity $workspace,
        CreditCount $estimate,
        Model $model,
    ): void {
        if ($this->billing === null) {
            $workspace->unallocate($estimate);
        }
        $this->billing?->release($workspace, $estimate, $model);
        $this->em->flush();
    }

    /**
     * @return array{0:string,1:array<string,mixed>}
     */
    private function buildRequestPayload(
        array $card,
        Model $model,
        array $params,
        ?WorkspaceEntity $workspace = null,
        ?UserEntity $user = null
    ): array {
        $endpoint = $card['config']['endpoint'] ?? $model->value;
        $body = [];

        if (isset($params['prompt']) && trim((string) $params['prompt']) !== '') {
            $body['prompt'] = $params['prompt'];
        }

        if (
            isset($params['negative_prompt'])
            && ($card['config']['negative_prompt'] ?? false)
        ) {
            $body['negative_prompt'] = $params['negative_prompt'];
        }

        foreach ($card['config']['params'] ?? [] as $p) {
            if ($this->isProductOnlyParam($p['key'] ?? null)) {
                continue;
            }

            // 23/10: a card may send its default when nothing is chosen, where the provider's own
            // differs and costs more (FLUX Video Upscale: Faithful, fal applies Creative).
            $sendsDefault = ($p['send_default'] ?? false) && array_key_exists('default', $p);
            if (!array_key_exists($p['key'], $params) && !$sendsDefault) {
                continue;
            }

            $val = $this->normalizeParamValue($params[$p['key']] ?? $p['default'], $p);
            if ($val === null) {
                continue;
            }

            $field = $p['field'] ?? $p['key'];
            $body[$field] = $val;
        }

        foreach ($card['config']['json_params'] ?? [] as $p) {
            if ($this->isProductOnlyParam($p['key'] ?? null)) {
                continue;
            }

            if (!array_key_exists($p['key'], $params)) {
                continue;
            }

            $val = $this->normalizeJsonParamValue($params[$p['key']]);
            if ($val !== null) {
                $field = $p['field'] ?? $p['key'];
                $body[$field] = $val;
            }
        }

        // Fields a model always receives, whatever is asked (t16): a detouring on green, in H.264, for the chroma key.
        $body = array_replace($body, $card['config']['fixed'] ?? []);

        $framesConfig = $card['config']['frames'] ?? [];
        if (isset($body['prompt'])) {
            $body['prompt'] = $this->normalizeReferenceTags(
                $body['prompt'],
                $framesConfig
            );
        }

        $frameType = $framesConfig['mode'] ?? $this->resolveFrameType($params, $framesConfig);
        // A reference video or sound sends the call to the reference endpoint:
        // the pictures go with it as references, not as a start frame (27/10).
        if (!isset($framesConfig['mode']) && $this->hasReferenceMedia($params, $card, $framesConfig)) {
            $frameType = 'reference';
        }

        // The roles the user gave decide in place of the deduction above (#443). Without
        // them nothing changes: this branch is skipped and the deduction stands.
        $roles = $this->resolveFrameRoles($params, $card);
        if ($roles !== null) {
            $frameType = $roles['frame_type'];
            $params = $this->reorderFrames($params, $roles['order']);
        }
        $frameUrls = $this->normalizeFrameUrls($params['frame_urls'] ?? []);
        $count = null;
        $urls = [];

        if (
            !empty($params['frame_response_urls'])
            || !empty($params['frame_response_urls[]'])
        ) {
            throw new DomainException(
                'Provider response URLs are not accepted as frame inputs.'
            );
        }

        if (($frameUrls || isset($params['frames'])) && isset($card['config']['frames'])) {
            $i = 0;
            $limit = $card['config']['frames']['limit'] ?? 1;

            if ($frameUrls) {
                $count = count($frameUrls);
                $this->assertWithinFrameLimit($count, $limit);

                foreach ($frameUrls as $url) {
                    $urls[] = $url;
                    $this->assignFrameUrl($body, $url, $count, $frameType, $i, $card['config']['frames']);
                    $i++;
                }
            } else {
                $count = count($params['frames']);
                $this->assertWithinFrameLimit($count, $limit);

                /** @var UploadedFileInterface $frame */
                foreach ($params['frames'] as $frame) {
                    $validated = ProviderImageUpload::fromUploadedFile($frame);

                    $url = $this->client->uploadFileToCdn(
                        $validated->contents,
                        $validated->filename,
                        $validated->contentType,
                    );
                    $urls[] = $url;
                    $this->assignFrameUrl($body, $url, $count, $frameType, $i, $card['config']['frames']);
                    $i++;
                }
            }

            $this->assignFramesToBody($body, $urls, $frameType, $framesConfig);
        }

        if ($count !== null) {
            if (isset($framesConfig["endpoint_{$frameType}"])) {
                $endpoint = $framesConfig["endpoint_{$frameType}"];
            } elseif (isset($framesConfig["endpoint_{$count}"])) {
                $endpoint = $framesConfig["endpoint_{$count}"];
            } elseif (isset($framesConfig['endpoint'])) {
                $endpoint = $framesConfig['endpoint'];
            }
        }

        $hasSourceVideo = $this->hasSourceVideoParams($params);
        $sourceVideoUrl = $this->resolveSourceVideoUrl($params);
        $sourceVideoTarget = trim((string) ($params['source_video_target'] ?? 'media:video')) ?: 'media:video';
        $hasSourceAudio = $this->hasSourceAudioParams($params);
        $sourceAudioUrl = $this->resolveSourceAudioUrl($params);
        $sourceAudioTarget = trim((string) ($params['source_audio_target'] ?? 'media:audio')) ?: 'media:audio';

        if ($hasSourceVideo && !$sourceVideoUrl) {
            throw new DomainException('The source video couldn’t be prepared.');
        }

        if ($hasSourceAudio && !$sourceAudioUrl) {
            throw new DomainException('The source audio couldn’t be prepared.');
        }

        $mediaCount = 0;
        foreach ($card['config']['media_inputs'] ?? [] as $input) {
            $urls = $this->resolveMediaInputUrls(
                $params,
                $input,
                $workspace,
                $user,
                $sourceVideoUrl,
                $sourceVideoTarget,
                $sourceAudioUrl,
                $sourceAudioTarget
            );
            if (!$urls) {
                continue;
            }

            $this->assignMediaUrls($body, $urls, $input);
            $mediaCount += count($urls);

            // Fields an input carries only once it is filled (25/11): Seedance 2.5 edits a video on its
            // reference endpoint with `task: editing`, which must never go without the video to edit.
            if (is_array($input['fixed'] ?? null) && $input['fixed'] !== []) {
                $body = array_replace($body, $input['fixed']);
            }

            if (isset($input['endpoint'])) {
                $endpoint = $input['endpoint'];
            }
        }

        // Backstop of the check made before the reservation: a start or end frame never leaves
        // with reference files, which would send it to the reference endpoint and lose the frame.
        if (
            $roles !== null
            && $roles['frame_type'] !== 'reference'
            && $mediaCount > 0
            && ($framesConfig['roles_exclusive'] ?? false)
        ) {
            throw new InvalidFrameRolesException(
                InvalidFrameRolesException::MIXED_WITH_MEDIA,
                'A start or end image can’t be combined with reference videos or sounds: keep one or the other.'
            );
        }

        // A start frame sent to the reference endpoint has that endpoint's own
        // field name: Kling O3 4K takes image_url on image-to-video but
        // start_image_url on reference-to-video, and would drop the other.
        $referenceImageField = $framesConfig['reference_image_field'] ?? null;
        $startField = $framesConfig['image_field'] ?? 'image_url';
        if ($referenceImageField !== null && $referenceImageField !== $startField
            && $endpoint === ($framesConfig['endpoint_reference'] ?? null) && isset($body[$startField])) {
            $body[$referenceImageField] = $body[$startField];
            unset($body[$startField]);
        }

        $this->assertMediaInputsFit($card['config'], $count ?? 0, $mediaCount);

        if ($workspace && $user) {
            $voiceId = $this->klingVoiceService->resolveVoiceId($card, $params, $workspace, $user);
            if ($voiceId !== null) {
                $body['voice_id'] = $voiceId;
            }
        }

        return [$endpoint, $body];
    }

    #[Override]
    public function supportsModel(Model $model): bool
    {
        $this->parseDirectory();
        return array_key_exists($model->value, $this->models);
    }

    #[Override]
    public function getSupportedModels(): Traversable
    {
        $this->parseDirectory();

        foreach ($this->models as $key => $model) {
            yield new Model($key);
        }
    }

    /**
     * Which endpoint of a card takes the frames the user actually attached.
     *
     * Two things send a card to its reference endpoint: an invite addressing
     * them as `@image1 …`, or simply more of them than the start/end endpoint
     * accepts. Without the second rule, five references with no tag were
     * assembled as references but posted to the image-to-video endpoint, which
     * takes two — the body and the endpoint disagreed.
     */
    private function resolveFrameType(array $params, array $framesConfig): string
    {
        $frameType = $params['frame_type'] ?? 'auto';
        $frameCount = $this->countFrames($params);

        if (
            ($framesConfig['reference_auto'] ?? false)
            && $frameCount > 0
            && ($frameType === 'auto' || $frameType === '')
            && (
                $this->promptHasReferenceTags((string) ($params['prompt'] ?? ''), $framesConfig)
                || $frameCount > self::START_END_FRAME_CAPACITY
            )
        ) {
            return 'reference';
        }

        return $frameType === '' ? 'auto' : $frameType;
    }

    /**
     * The role the user gave to each image, checked against the card (#443).
     *
     * Null when no roles came: the deduction of resolveFrameType() then stands, untouched.
     * Otherwise the roles decide, and what cannot be honoured is refused here, before any
     * reservation or provider call, so a wrong or doubly billed request cannot leave:
     * a role the card does not list, a count that differs from the images, more than one start
     * or end image, an end image without a start image, a start or end image next to reference
     * images (the provider takes one or the other), or next to reference videos or sounds when
     * the card says it excludes them (`roles_exclusive`).
     *
     * @return array{roles:list<string>,frame_type:string,order:list<int>}|null `order` lists, for each
     *         slot sent to the provider, the index of the image in the request (start before end).
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity) one refusal per rule, read from top to bottom
     * @SuppressWarnings(PHPMD.NPathComplexity) same
     * @SuppressWarnings(PHPMD.BooleanArgumentFlag) the files are only looked at before the reservation
     */
    private function resolveFrameRoles(array $params, array $card, bool $checkMedia = false): ?array
    {
        $raw = $params['frame_roles'] ?? null;
        if ($raw === null || $raw === '' || $raw === []) {
            return null;
        }

        $framesConfig = $card['config']['frames'] ?? [];
        $allowed = $framesConfig['roles'] ?? [];
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new InvalidFrameRolesException(
                InvalidFrameRolesException::NOT_A_LIST,
                'The image roles must be a list, one per image.'
            );
        }
        if ($allowed === []) {
            throw new InvalidFrameRolesException(
                InvalidFrameRolesException::NO_ROLES,
                'This model does not take a role for each image.'
            );
        }

        $roles = [];
        foreach ($raw as $role) {
            $role = is_string($role) ? strtolower(trim($role)) : '';
            if (!in_array($role, $allowed, true)) {
                throw new InvalidFrameRolesException(
                    InvalidFrameRolesException::UNKNOWN_ROLE,
                    sprintf('This model takes the image roles: %s.', implode(', ', $allowed)),
                    array_values($allowed),
                );
            }
            $roles[] = $role;
        }

        if (count($roles) !== $this->countFrames($params)) {
            throw new InvalidFrameRolesException(
                InvalidFrameRolesException::COUNT,
                'Send one role per image, in the order of the images.'
            );
        }

        $counts = array_count_values($roles);
        $start = $counts['start'] ?? 0;
        $end = $counts['end'] ?? 0;
        $reference = $counts['reference'] ?? 0;
        if ($start > 1 || $end > 1) {
            throw new InvalidFrameRolesException(
                InvalidFrameRolesException::TOO_MANY,
                'Only one image can be the start and one the end.'
            );
        }
        if ($end === 1 && $start === 0) {
            throw new InvalidFrameRolesException(
                InvalidFrameRolesException::END_WITHOUT_START,
                'An end image needs a start image.'
            );
        }
        if ($start + $end > 0 && $reference > 0) {
            throw new InvalidFrameRolesException(
                InvalidFrameRolesException::MIXED_WITH_REFERENCES,
                'A start or end image can’t be combined with reference images: keep one or the other.'
            );
        }

        $keyFrames = $start + $end > 0;
        $excludesMedia = $framesConfig['roles_exclusive'] ?? false;
        if ($keyFrames && $checkMedia && $excludesMedia && $this->hasAnyMediaInput($params, $card)) {
            throw new InvalidFrameRolesException(
                InvalidFrameRolesException::MIXED_WITH_MEDIA,
                'A start or end image can’t be combined with reference videos or sounds: keep one or the other.'
            );
        }

        $order = array_keys($roles);
        if ($keyFrames) {
            $order = array_values(array_filter([
                array_search('start', $roles, true),
                array_search('end', $roles, true),
            ], 'is_int'));
        }

        return ['roles' => $roles, 'frame_type' => $keyFrames ? 'auto' : 'reference', 'order' => $order];
    }

    /** Reference videos or sounds, or a video to edit, given with the request. */
    private function hasAnyMediaInput(array $params, array $card): bool
    {
        if ($this->hasSourceVideoParams($params) || $this->hasSourceAudioParams($params)) {
            return true;
        }

        foreach ($card['config']['media_inputs'] ?? [] as $input) {
            $key = $input['key'] ?? '';
            if ($key !== '' && (!empty($params[$key]) || !empty($params['media_' . $key]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Puts the frames of a request in the order of `$order` (start before end).
     *
     * @param list<int> $order
     */
    private function reorderFrames(array $params, array $order): array
    {
        $urls = $this->normalizeFrameUrls($params['frame_urls'] ?? []);
        if ($urls) {
            $params['frame_urls'] = array_map(static fn (int $index) => $urls[$index], $order);

            return $params;
        }

        if (is_array($params['frames'] ?? null)) {
            $frames = array_values($params['frames']);
            $params['frames'] = array_map(static fn (int $index) => $frames[$index], $order);
        }

        return $params;
    }

    /**
     * The path really taken, stored with the item so its details can show it (#443): the endpoint
     * called and the role of each image, in the order they were sent. The roles are the user's when
     * given, else those the server deduced; recorded only for a card that has roles.
     *
     * @return array{endpoint:string,source:string,roles?:list<string>}|null
     */
    private function framePath(array $card, array $params, string $endpoint, array $body): ?array
    {
        $count = $this->countFrames($params);
        if ($count === 0 || !isset($card['config']['frames'])) {
            return null;
        }

        $path = ['endpoint' => $endpoint, 'source' => 'deduced'];
        $given = $params['frame_roles'] ?? null;
        if (is_array($given) && $given !== []) {
            $path['source'] = 'user';
            $path['roles'] = array_values($given);
        } elseif (($card['config']['frames']['roles'] ?? []) !== []) {
            $path['roles'] = isset($body['image_urls'])
                ? array_fill(0, $count, 'reference')
                : ($count === 1 ? ['start'] : ['start', 'end']);
        }

        return $path;
    }

    /**
     * What a card's references endpoint refuses, said before the call (09/11).
     *
     * MiniMax H3 takes 9 images, 3 videos and 3 sounds but 12 files in all, and
     * its references endpoint has no start or end frame: fal would reject the
     * first and silently drop the second.
     */
    private function assertMediaInputsFit(array $config, int $frameCount, int $mediaCount): void
    {
        $limit = $config['media_inputs_limit'] ?? null;
        if ($limit !== null && $mediaCount > (int) $limit) {
            throw new DomainException(
                sprintf('This model takes at most %d reference files in all.', (int) $limit)
            );
        }

        if ($frameCount > 0 && $mediaCount > 0 && ($config['frames']['excludes_media_inputs'] ?? false)) {
            throw new DomainException(
                'This model can’t combine key frames with references: keep one or the other.'
            );
        }
    }

    /**
     * An input whose card lists `excludes` takes the provider field alone (#706). Seedance 2.5's video
     * to edit and its reference videos both write `video_urls`, and fal describes an edit as modifying
     * "a reference video", with no way to tell it from extra references: the pair is refused here,
     * before a file is uploaded to fal or a credit reserved, not sent with the references overwritten.
     */
    private function assertNoExcludedMediaInput(array $inputs, array $params): void
    {
        $filled = fn (array $input): bool => !empty($params['media_' . ($input['key'] ?? '')])
            || $this->sourceFills($input, $params, 'video')
            || $this->sourceFills($input, $params, 'audio');

        foreach ($inputs as $input) {
            if (empty($input['excludes']) || !$filled($input)) {
                continue;
            }

            foreach ($inputs as $other) {
                if (in_array($other['key'] ?? null, (array) $input['excludes'], true) && $filled($other)) {
                    throw new MediaInputExcludedException(
                        (string) $other['key'],
                        (string) ($other['label'] ?? $other['key']),
                        (string) $input['key'],
                        (string) ($input['label'] ?? $input['key']),
                    );
                }
            }
        }
    }

    /** Whether the Library source video (or sound) goes to this input, as resolveMediaInputUrls() places it. */
    private function sourceFills(array $input, array $params, string $kind): bool
    {
        $present = $kind === 'video' ? $this->hasSourceVideoParams($params) : $this->hasSourceAudioParams($params);
        if (!$present) {
            return false;
        }

        $target = trim((string) ($params["source_{$kind}_target"] ?? '')) ?: "media:{$kind}";
        $key = (string) ($input['key'] ?? '');

        return in_array($target, [$key, 'media:' . $key], true);
    }

    private function hasReferenceMedia(array $params, array $card, array $framesConfig): bool
    {
        $endpoint = $framesConfig['endpoint_reference'] ?? null;
        foreach ($card['config']['media_inputs'] ?? [] as $input) {
            $mimes = (array) ($input['mime'] ?? []);
            $untimed = array_filter($mimes, fn ($mime) => !preg_match('#^(video|audio)/#', (string) $mime));
            $timed = $mimes !== [] && !$untimed;
            if (
                $timed
                && $endpoint !== null
                && ($input['endpoint'] ?? null) === $endpoint
                && ($this->holdsUploads($params['media_' . ($input['key'] ?? '')] ?? null)
                    || $this->sourceVideoFills($params, (string) ($input['key'] ?? '')))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A video taken from the Library (or any source the server resolved) fills the input it
     * targets, as an uploaded one does (#705): Seedance 2.5 edits it on its reference endpoint,
     * where the pictures beside it are read from `image_urls`, never as start/end frames.
     */
    private function sourceVideoFills(array $params, string $key): bool
    {
        $target = trim((string) ($params['source_video_target'] ?? 'media:video')) ?: 'media:video';

        return $key !== ''
            && $this->hasSourceVideoParams($params)
            && in_array($target, [$key, 'media:' . $key], true);
    }

    /**
     * Only a real upload fills a media input (uploadFiles): a text value on `media_<key>` is placed nowhere,
     * so it must not send the call to the reference endpoint either (#723).
     */
    private function holdsUploads(mixed $value): bool
    {
        foreach (is_array($value) ? $value : [$value] as $file) {
            if ($file instanceof UploadedFileInterface) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extra frames used to be cut off silently while the generation was still
     * charged; the card says how many it takes, so more is refused.
     */
    private function assertWithinFrameLimit(int $count, int $limit): void
    {
        if ($count > $limit) {
            throw new FrameLimitExceededException($count, $limit);
        }
    }

    private function countFrames(array $params): int
    {
        $urls = $this->normalizeFrameUrls($params['frame_urls'] ?? []);
        if ($urls) {
            return count($urls);
        }

        return is_array($params['frames'] ?? null) ? count($params['frames']) : 0;
    }

    private function promptHasReferenceTags(string $prompt, array $framesConfig): bool
    {
        if (preg_match('/[@#](?i)(image|element|video|audio)\d+/', $prompt)) {
            return true;
        }

        return false;
    }

    private function normalizeReferenceTags(string $prompt, array $framesConfig): string
    {
        $referenceMode = $framesConfig['reference_mode'] ?? null;
        $referenceTag = $framesConfig['reference_tag'] ?? null;
        $elementsAlso = (bool) ($framesConfig['elements_also'] ?? false);

        if ($referenceMode === 'image_urls' || $referenceTag === 'Image' || $elementsAlso) {
            $prompt = preg_replace('/[@#]image(\d+)/i', '@Image$1', $prompt) ?? $prompt;
            $prompt = preg_replace_callback(
                '/[@#](video|audio)(\d+)/i',
                fn (array $match): string => '@' . ucfirst(strtolower($match[1])) . $match[2],
                $prompt
            ) ?? $prompt;
        }

        if ($referenceMode === 'elements' || $referenceTag === 'Element' || $elementsAlso) {
            $prompt = preg_replace('/[@#]element(\d+)/i', '@Element$1', $prompt) ?? $prompt;

            if ($referenceMode === 'elements') {
                $prompt = preg_replace('/[@#]image(\d+)/i', '@Element$1', $prompt) ?? $prompt;
            }
        }

        return $prompt;
    }

    /**
     * @param string[] $urls
     */
    private function assignFramesToBody(
        array &$body,
        array $urls,
        string $frameType,
        array $framesConfig
    ): void {
        $count = count($urls);
        $referenceMode = $framesConfig['reference_mode'] ?? null;
        $imageField = $framesConfig['image_field'] ?? 'image_url';
        $endImageField = $framesConfig['end_image_field'] ?? 'end_image_url';
        $customImageFields = isset($framesConfig['image_field']);
        $elementStartIndex = (int) ($framesConfig['element_start_index'] ?? 0);
        $elementsAlso = (bool) ($framesConfig['elements_also'] ?? false);

        if ($referenceMode === 'elements') {
            $this->assignElementFrames(
                $body,
                $urls,
                $frameType,
                $imageField,
                $endImageField,
                $elementStartIndex,
                $framesConfig
            );

            return;
        }

        if ($frameType === 'reference' || ($referenceMode === 'image_urls' && $count > 2)) {
            $body['image_urls'] = $urls;

            if ($elementsAlso && $this->bodyPromptHasElementTags($body)) {
                $body['elements'] = $this->buildElements(
                    $urls,
                    (bool) ($framesConfig['elements_reference_urls'] ?? false)
                );
            }

            return;
        }

        if ($count === 1 && $frameType !== 'reference') {
            $body[$imageField] = $urls[0];
            return;
        }

        if ($count === 2 && $frameType !== 'reference') {
            if ($customImageFields) {
                $body[$imageField] = $urls[0];
                $body[$endImageField] = $urls[1];
                return;
            }

            $body['first_frame_url'] = $urls[0];
            $body[$imageField] = $urls[0];
            $body['last_frame_url'] = $urls[1];
            $body['tail_image_url'] = $urls[1];
            $body[$endImageField] = $urls[1];
            return;
        }

        $body['image_urls'] = $urls;
    }

    /**
     * @param string[] $urls
     */
    private function assignElementFrames(
        array &$body,
        array $urls,
        string $frameType,
        string $imageField,
        string $endImageField,
        int $elementStartIndex,
        array $framesConfig
    ): void {
        $withReferenceUrls = (bool) ($framesConfig['elements_reference_urls'] ?? false);

        if ($frameType === 'reference') {
            // Kling v3 i2v always requires a start frame alongside elements.
            $body[$imageField] = $urls[0];
            $body['elements'] = $this->buildElements($urls, $withReferenceUrls);

            return;
        }

        $elementUrls = [];

        foreach ($urls as $i => $url) {
            if ($elementStartIndex > 0 && $i < $elementStartIndex) {
                if ($i === 0) {
                    $body[$imageField] = $url;
                } elseif ($i === 1) {
                    $body[$endImageField] = $url;
                }
                continue;
            }

            if ($elementStartIndex === 0 || $i >= $elementStartIndex) {
                $elementUrls[] = $url;
            }
        }

        if ($elementUrls !== []) {
            $body['elements'] = $this->buildElements($elementUrls, $withReferenceUrls);
        }
    }

    /**
     * @param string[] $urls
     * @return array<int, array<string, mixed>>
     */
    private function buildElements(array $urls, bool $withReferenceUrls = false): array
    {
        $elements = [];

        foreach ($urls as $url) {
            $element = ['frontal_image_url' => $url];

            if ($withReferenceUrls) {
                $element['reference_image_urls'] = [$url];
            }

            $elements[] = $element;
        }

        return $elements;
    }

    private function bodyPromptHasElementTags(array $body): bool
    {
        return isset($body['prompt']) && preg_match('/@Element\d+/', $body['prompt']) === 1;
    }

    private function parseDirectory(): void
    {
        if ($this->models !== null) {
            return;
        }

        $services = array_filter($this->registry['directory'], fn($service) => $service['key'] === 'falai');

        if (count($services) === 0) {
            $this->models = [];
            return;
        }

        $service = array_values($services)[0];
        $models = array_filter($service['models'], fn($model) => $model['type'] === 'video');

        $this->models = array_reduce($models, function ($carry, $model) {
            $carry[$model['key']] = $model;
            return $carry;
        }, []);
    }

    private function hasPromptInput(array $params): bool
    {
        if (isset($params['prompt']) && trim((string) $params['prompt']) !== '') {
            return true;
        }

        return isset($params['multi_prompt'])
            && $this->normalizeJsonParamValue($params['multi_prompt']) !== null;
    }

    private function normalizeParamValue(mixed $value, array $config): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        $allowed = array_map(fn($o) => $o['value'], $config['options'] ?? []);
        if ($allowed) {
            if (!in_array($value, $allowed, false)) {
                return null;
            }

            // Send the option's own value rather than the submitted string, so
            // an endpoint that takes an integer (or an "auto"-or-integer enum)
            // gets an integer.
            $value = $allowed[array_search($value, $allowed, false)];
        }

        return $this->castParamValue($value, $config['type'] ?? 'string');
    }

    private function isProductOnlyParam(?string $key): bool
    {
        return in_array($key, [
            'voice_id',
            'voice_mode',
            'voice_source_id',
        ], true);
    }

    private function castParamValue(mixed $value, string $type): mixed
    {
        if ($value === 'true' || $value === true) {
            return true;
        }

        if ($value === 'false' || $value === false) {
            return false;
        }

        return match ($type) {
            'integer' => (int) $value,
            'number', 'float' => (float) $value,
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'json', 'array', 'object', 'list' => $this->normalizeJsonParamValue($value),
            default => $value,
        };
    }

    private function normalizeJsonParamValue(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_array($value)) {
            return $value;
        }

        if (!is_string($value)) {
            return null;
        }

        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    /**
     * @return string[]
     */
    private function resolveMediaInputUrls(
        array $params,
        array $input,
        ?WorkspaceEntity $workspace,
        ?UserEntity $user,
        ?string $sourceVideoUrl = null,
        ?string $sourceVideoTarget = null,
        ?string $sourceAudioUrl = null,
        ?string $sourceAudioTarget = null
    ): array {
        $key = $input['key'] ?? $input['field'] ?? null;
        if (!$key) {
            return [];
        }

        $limit = $input['limit'] ?? 1;
        $fileKey = 'media_' . $key;
        $urls = [];
        $sourceVideoTarget = trim((string) ($sourceVideoTarget ?? '')) ?: 'media:video';
        $sourceAudioTarget = trim((string) ($sourceAudioTarget ?? '')) ?: 'media:audio';

        if (
            $sourceVideoUrl
            && in_array($sourceVideoTarget, [$key, 'media:' . $key], true)
        ) {
            $urls[] = $sourceVideoUrl;
        }

        if (
            $sourceAudioUrl
            && in_array($sourceAudioTarget, [$key, 'media:' . $key], true)
        ) {
            $urls[] = $sourceAudioUrl;
        }

        if (isset($params[$fileKey])) {
            $urls = array_merge(
                $urls,
                $this->uploadFiles(
                    $params[$fileKey],
                    max(0, $limit - count($urls)),
                    $input['mime'] ?? [],
                )
            );
        }

        // No `$params[$key]` branch: a URL a client puts on the input key was never checked against
        // a workspace. Inputs are uploads (`media_<key>`) or the server-resolved source above (R-A1).

        return array_slice(array_values(array_unique($urls)), 0, $limit);
    }

    /**
     * @return string[]
     */
    private function uploadFiles(
        mixed $files,
        int $limit,
        array $allowedContentTypes = [],
    ): array {
        if ($limit <= 0) {
            return [];
        }

        if (!is_array($files)) {
            $files = [$files];
        }

        $urls = [];

        foreach ($files as $file) {
            if (!$file instanceof UploadedFileInterface) {
                continue;
            }

            $contentType = $this->normalizeUploadedContentType(
                $file->getClientMediaType(),
            );
            $allowed = array_map(
                fn(mixed $type): string => $this->normalizeUploadedContentType(
                    is_string($type) ? $type : null,
                ),
                $allowedContentTypes,
            );
            if ($allowed !== [] && !in_array($contentType, $allowed, true)) {
                throw new DomainException('This file type isn’t allowed.');
            }

            if (str_starts_with($contentType, 'image/')) {
                $validated = ProviderImageUpload::fromUploadedFile($file);
                $contents = $validated->contents;
                $contentType = $validated->contentType;
                $filename = $validated->filename;
            } else {
                [, $maxBytes] = $this->uploadedMediaPolicy($contentType);
                $contents = ProviderUploadReader::read($file, $maxBytes);
                $media = str_starts_with($contentType, 'audio/')
                    ? ProviderMediaInspector::inspectAudio($contents, $contentType)
                    : ProviderMediaInspector::inspectVideo($contents, $contentType);
                $contentType = $media->contentType;
                $extension = $media->extension;

                $clientExtension = strtolower(pathinfo(
                    str_replace('\\', '/', (string) $file->getClientFilename()),
                    PATHINFO_EXTENSION,
                ));
                if ($clientExtension !== '' && $clientExtension !== $extension) {
                    throw new DomainException('This file extension isn’t valid.');
                }

                $filename = 'provider-media.' . $extension;
            }

            // Fal's bounded storage endpoint avoids publishing arbitrary
            // client uploads from Avatawork's own webroot.
            $urls[] = $this->client->uploadFileToCdn(
                $contents,
                $filename,
                $contentType,
            );

            if (count($urls) >= $limit) {
                break;
            }
        }

        return $urls;
    }

    private function normalizeUploadedContentType(?string $contentType): string
    {
        $contentType = strtolower(trim(strtok((string) $contentType, ';') ?: ''));

        return match ($contentType) {
            'audio/mp3' => 'audio/mpeg',
            'audio/x-m4a' => 'audio/mp4',
            'audio/x-wav' => 'audio/wav',
            'image/jpg' => 'image/jpeg',
            'image/x-png' => 'image/png',
            default => $contentType,
        };
    }

    /** @return array{string,int} Safe extension and maximum byte size. */
    private function uploadedMediaPolicy(string $contentType): array
    {
        return match ($contentType) {
            'audio/aac' => ['aac', 50 * 1024 * 1024],
            'audio/flac' => ['flac', 50 * 1024 * 1024],
            'audio/mpeg' => ['mp3', 50 * 1024 * 1024],
            'audio/mp4' => ['m4a', 50 * 1024 * 1024],
            'audio/ogg' => ['ogg', 50 * 1024 * 1024],
            'audio/wav' => ['wav', 50 * 1024 * 1024],
            'audio/webm' => ['webm', 50 * 1024 * 1024],
            'video/mp4' => ['mp4', 128 * 1024 * 1024],
            'video/quicktime' => ['mov', 128 * 1024 * 1024],
            'video/webm' => ['webm', 128 * 1024 * 1024],
            'video/x-m4v' => ['m4v', 128 * 1024 * 1024],
            default => throw new DomainException(
                'Uploaded provider media type is not supported.'
            ),
        };
    }

    /**
     * La durée de la vidéo fournie : envoyée avec la demande (media_<clé>), ou prise dans la
     * Bibliothèque par le Studio (source_video_object_key, sur le CDN). Null si inconnue.
     */
    private function inputSeconds(array $params): ?float
    {
        $seconds = \Ai\Infrastructure\Services\MediaDuration::ofInputs($params);
        $key = trim((string) ($params['source_video_object_key'] ?? ''));
        if ($key !== '') {
            try {
                $stream = $this->cdn->readStream($key);
                try { $source = \Ai\Infrastructure\Services\MediaDuration::seconds($stream); }
                finally { if (is_resource($stream)) { fclose($stream); } }
                if ($source !== null) { $seconds = max($seconds ?? 0.0, $source); }
            } catch (Throwable) {
                // Illisible : l'estimation garde le prix d'une génération.
            }
        }

        return $seconds;
    }

    private function hasSourceVideoParams(array $params): bool
    {
        foreach (['source_video_id', 'source_video_url', 'source_video_object_key'] as $key) {
            if (trim((string) ($params[$key] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    private function hasSourceAudioParams(array $params): bool
    {
        foreach (['source_audio_id', 'source_audio_url', 'source_audio_object_key'] as $key) {
            if (trim((string) ($params[$key] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    private function resolveSourceVideoUrl(array $params): ?string
    {
        $objectKey = trim((string) ($params['source_video_object_key'] ?? ''));
        if ($objectKey !== '') {
            $contents = ProviderStorageReader::read(
                $this->cdn,
                $objectKey,
                128 * 1024 * 1024,
            );
            if ($contents !== '') {
                $media = ProviderMediaInspector::inspectVideo(
                    $contents,
                    trim((string) ($params['source_video_content_type'] ?? 'video/mp4'))
                        ?: 'video/mp4',
                );
                return $this->client->uploadFileToCdn(
                    $contents,
                    'provider-source-video.' . $media->extension,
                    $media->contentType,
                );
            }
        }

        return $this->normalizeUrlList($params['source_video_url'] ?? null)[0] ?? null;
    }

    private function resolveSourceAudioUrl(array $params): ?string
    {
        $objectKey = trim((string) ($params['source_audio_object_key'] ?? ''));
        if ($objectKey !== '') {
            $contents = ProviderStorageReader::read(
                $this->cdn,
                $objectKey,
                50 * 1024 * 1024,
            );
            if ($contents !== '') {
                $media = ProviderMediaInspector::inspectAudio(
                    $contents,
                    trim((string) ($params['source_audio_content_type'] ?? 'audio/mpeg'))
                        ?: 'audio/mpeg',
                );
                return $this->client->uploadFileToCdn(
                    $contents,
                    'provider-source-audio.' . $media->extension,
                    $media->contentType,
                );
            }
        }

        return $this->normalizeUrlList($params['source_audio_url'] ?? null)[0] ?? null;
    }

    private function stripSourceVideoParams(array &$params): void
    {
        foreach (array_keys($params) as $key) {
            $key = (string) $key;
            if (
                str_starts_with($key, 'source_video_')
                || str_starts_with($key, 'source_audio_')
                || str_starts_with($key, 'media_')
                || in_array($key, [
                    'frame_library_item_ids',
                    'frame_library_item_ids[]',
                    'frame_response_urls',
                    'frame_response_urls[]',
                    'frame_urls',
                    'frame_urls[]',
                    'frames',
                    'voice_id',
                    'voice_source_id',
                ], true)
            ) {
                unset($params[$key]);
            }
        }
    }

    /**
     * @return string[]
     */
    private function normalizeUrlList(mixed $value): array
    {
        if (!is_array($value)) {
            $value = $value ? [$value] : [];
        }

        return array_values(array_filter(array_map(function ($url) {
            $url = trim((string) $url);

            if (str_starts_with($url, 'data:')) {
                return $url;
            }

            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

            return in_array($scheme, ['http', 'https'], true)
                && filter_var($url, FILTER_VALIDATE_URL) !== false
                && $this->isProviderAccessibleUrl($url)
                    ? $url
                    : null;
        }, $value)));
    }

    private function isProviderAccessibleUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }

        if (in_array($host, ['localhost', '127.0.0.1', '::1', 'lvh.me'], true)) {
            return false;
        }

        return !str_ends_with($host, '.localhost')
            && !str_ends_with($host, '.lvh.me');
    }

    private function assignMediaUrls(array &$body, array $urls, array $config): void
    {
        if (!$urls) {
            return;
        }

        $field = $config['field'] ?? null;
        $limit = $config['limit'] ?? 1;
        $structure = $config['structure'] ?? 'urls';

        if (!$field) {
            $field = $limit > 1 ? 'image_urls' : 'image_url';
        }

        if ($structure === 'objects') {
            $urlKey = $config['url_key'] ?? 'image_url';
            $defaults = $config['defaults'] ?? [];

            $body[$field] = array_map(
                fn(string $url) => array_merge([$urlKey => $url], $defaults),
                $urls
            );
            return;
        }

        if (($config['multiple'] ?? false) || $limit > 1) {
            $body[$field] = $urls;
            return;
        }

        $body[$field] = $urls[0];
    }

    /**
     * @return string[]
     */
    private function normalizeFrameUrls(mixed $value): array
    {
        if (!is_array($value)) {
            $value = $value ? [$value] : [];
        }

        return array_values(array_filter(array_map(function ($url) {
            $url = trim((string) $url);
            return $this->isSupportedImageInput($url) ? $url : null;
        }, $value)));
    }

    private function isSupportedImageInput(string $value): bool
    {
        if (str_starts_with($value, 'data:image/')) {
            return preg_match('/^data:image\/[a-z0-9.+-]+;base64,/i', $value) === 1;
        }

        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true)
            && filter_var($value, FILTER_VALIDATE_URL) !== false;
    }

    private function assignFrameUrl(
        array &$body,
        string $url,
        int $count,
        string $frameType,
        int $index,
        array $config = []
    ): void {
        if ($count == 1 && $frameType !== 'reference') {
            $body[$config['field'] ?? 'image_url'] = $url;
            return;
        }

        if ($count == 2 && $frameType !== 'reference') {
            if (isset($config['first_field']) || isset($config['last_field'])) {
                if ($index == 0) {
                    $body[$config['first_field'] ?? 'image_url'] = $url;
                    return;
                }

                if ($index == 1) {
                    $body[$config['last_field'] ?? 'end_image_url'] = $url;
                    return;
                }
            }

            if ($index == 0) {
                $body['first_frame_url'] = $url;
                $body['image_url'] = $url;
                return;
            }

            if ($index == 1) {
                $body['last_frame_url'] = $url;
                $body['tail_image_url'] = $url;
                $body['end_image_url'] = $url;
                return;
            }
        }

        $field = $config['reference_field'] ?? 'image_urls';

        if (!isset($body[$field])) {
            $body[$field] = [];
        }

        $body[$field][] = $url;
    }
}
