<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Services\SourceParamPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\InvalidFrameRolesException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use File\Domain\Entities\FileEntity;
use File\Infrastructure\FileService;
use finfo;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\AiProviderException;
use Presentation\Exceptions\AiProviderUnreachableException;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Ai\Domain\Exceptions\FrameLimitExceededException;
use Ai\Domain\Exceptions\MediaInputExcludedException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Resources\Api\VideoResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Preset\Application\Services\PresetRequestComposer;
use Preset\Domain\Exceptions\InputRequirementException;
use Preset\Domain\ValueObjects\Type;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use Ramsey\Uuid\Exception\InvalidUuidStringException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Throwable;

#[Route(path: '/videos', method: RequestMethod::POST)]
class VideoApi extends AiServicesApi implements
    RequestHandlerInterface
{
    private const MAX_PROVIDER_FRAME_BYTES = 25 * 1024 * 1024;

    /** What a name pointing to a file ends in: what the cards' mime lists take, and the usual others. */
    private const MEDIA_EXTENSIONS = [
        'mp4', 'm4v', 'mov', 'qt', 'webm', 'mkv', 'avi', 'mpeg', 'mpg', 'gif',
        'png', 'jpg', 'jpeg', 'webp', 'avif', 'heic', 'heif', 'bmp', 'tif', 'tiff', 'svg',
        'mp3', 'wav', 'm4a', 'aac', 'ogg', 'oga', 'opus', 'flac',
    ];

    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private LibraryItemRepositoryInterface $library,
        private CdnInterface $cdn,
        private LibraryItemAccessControl $libraryAccess,
        private FileService $files,
        private StreamFactoryInterface $streams,
        private UploadedFileFactoryInterface $uploadedFiles,
        private PresetAccessControl $presets,
        private PresetRequestComposer $composer,
        private ?\Presentation\Services\StudioFeatureGate $features = null,
        private ?\Presentation\Services\ProjectFiling $filing = null,
        private ?ModelRegistry $registry = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);
        // Closed by the plan, closed here too, not only on its page (r01).
        $this->features?->assert($ws, 'video');

        $this->validateRequest($request);
        // The project chosen on the Studio's page, checked before anything is generated (lot 2 of « Projets »).
        $folder = $this->filing?->folder($request);

        $payload = (object) $request->getParsedBody();
        $frameUrls = $payload->frame_urls ?? ($payload->{'frame_urls[]'} ?? null);
        if ($frameUrls) {
            throw new UnprocessableEntityException(
                'Frame capability URLs are not accepted. Use authorized library item IDs.',
                'frame_urls',
            );
        }

        // `video` is a key the server writes for a provider, never one a client sends: the service no
        // longer places it, so a request carrying it would run, and be billed, without that video (#723).
        $this->refuseRawVideo($payload, $request->getUploadedFiles());
        // Same for text on a media input of the model's card. A locked preset names its model later:
        // the check is repeated once it is known.
        // The uploads are counted here without the place a source video or voice takes: that one comes
        // once the source is resolved and its 404s are said (below).
        if (empty($payload->preset)) {
            $this->refuseUnplacedMedia((string) ($payload->model ?? ''), (array) $payload, []);
            $this->refuseUnplacedMedia((string) ($payload->model ?? ''), $request->getUploadedFiles(), []);
        }

        $cmd = new GenerateVideoCommand(
            $ws,
            $user,
            (string) ($payload->model ?? ''),
        );

        foreach ($payload as $key => $value) {
            // `images` and `frames` are uploads, and arrive through
            // getUploadedFiles() below. A client echoing a stored value back
            // would otherwise land a string where a list of files is expected.
            // `frame_roles` is validated and set below, once the frames are in their final order.
            $skipped = [
                'images', 'frames', 'preset', 'work_folder_id', 'project_style', 'frame_roles', 'frame_roles[]',
            ];
            if (in_array($key, $skipped, true)) {
                continue;
            }

            // Object keys, URLs and file types of a source are written by
            // resolveSource*() below, from an id it has checked. Sent by the
            // client, they would point the provider at any stored file (R-A1).
            if (SourceParamPolicy::isServerOnly($key)) {
                continue;
            }

            $cmd->param($key, $value);
        }

        // « Avec le style du projet » (lot 8 of « Projets »): its colours and tone join the prompt.
        if ($this->filing !== null && is_string($cmd->params['prompt'] ?? null)) {
            $cmd->param('prompt', $this->filing->styledPrompt($request, $folder, $cmd->params['prompt']));
        }

        $this->resolveSourceVideo($cmd, $payload, $ws, $user);
        $this->resolveSourceAudio($cmd, $payload, $ws, $user);
        // The places a source video or voice takes on an input count against its limit: said now it is
        // resolved (a stranger's id was a 404 above), before any file is read.
        if (empty($payload->preset)) {
            $this->refuseUnplacedMedia((string) ($payload->model ?? ''), $request->getUploadedFiles(), $cmd->params);
        }

        $frameResponseUrls = $payload->frame_response_urls ?? ($payload->{'frame_response_urls[]'} ?? null);
        if ($frameResponseUrls) {
            throw new UnprocessableEntityException(
                'Provider response URLs are not accepted. Use authorized library item IDs.',
                'frame_response_urls',
            );
        }

        $libraryFrames = $this->resolveFrameLibraryItems($payload, $ws, $user);
        $uploadedFrames = array_values($request->getUploadedFiles()['frames'] ?? []);

        $orderedFrames = $this->orderFrames($libraryFrames, $uploadedFrames, $payload);
        foreach ($orderedFrames as $frame) {
            $cmd->frame($frame);
        }

        $roles = $this->frameRoles($payload, count($orderedFrames));
        if ($roles !== null) {
            $cmd->param('frame_roles', $roles);
        }

        foreach ($request->getUploadedFiles() as $key => $files) {
            if ($key === 'frames' || SourceParamPolicy::isServerOnly($key)) {
                continue;
            }

            $cmd->param($key, is_array($files) ? array_values($files) : [$files]);
        }

        if (!empty($payload->preset)) {
            // Resolved and gated before composing: a preset the workspace may
            // not use must not get as far as contributing a prompt.
            $cmd->preset = $this->presets->denyUnlessPlanGrants(
                (string) $payload->preset,
                $ws,
                Type::VIDEO_GENERATION
            );

            try {
                ['model' => $model, 'params' => $cmd->params, 'recorded' => $cmd->recordedParams] =
                    $this->composer->compose($cmd->preset, $cmd->params, (string) $cmd->model->value);
            } catch (InputRequirementException $th) {
                throw new UnprocessableEntityException(
                    $th->describe(),
                    param: 'frames',
                    previous: $th
                );
            }

            $cmd->model = new Model($model);
            // A locked preset names its own model, known only now: the params as composed (what the client
            // sent, uploads included, and what the preset pins) are checked against it.
            $this->refuseUnplacedMedia($cmd->model->value, $cmd->params, $cmd->params);
            // Only when a source video came along: a stray target without one is ignored, with or without a preset.
            if (
                trim((string) ($cmd->params['source_video_id'] ?? '')) !== ''
                && is_string($cmd->params['source_video_target'] ?? null)
            ) {
                $this->assertSourceVideoFitsModel($cmd->model->value, $cmd->params['source_video_target']);
            }
            if (
                trim((string) ($cmd->params['source_audio_id'] ?? '')) !== ''
                && is_string($cmd->params['source_audio_target'] ?? null)
            ) {
                $this->assertSourceAudioFitsModel($cmd->model->value, $cmd->params['source_audio_target']);
            }
        }

        try {
            /** @var VideoEntity */
            $video = $this->dispatcher->dispatch($cmd);
        } catch (FrameLimitExceededException $th) {
            throw new UnprocessableEntityException(
                __('This model accepts at most :max image(s); :sent were sent.', [':max' => $th->limit, ':sent' => $th->sent]),
                'frames',
                $th
            );
        } catch (InvalidFrameRolesException $th) {
            throw new UnprocessableEntityException($this->frameRolesMessage($th), 'frame_roles', $th);
        } catch (MediaInputExcludedException $th) {
            // #706: Seedance 2.5 edits one video; its reference videos cannot go with it.
            throw new UnprocessableEntityException(
                __('“:excluded” and “:input” can’t be sent together on this model: remove one or the other.', [
                    ':excluded' => $th->excludedLabel,
                    ':input' => $th->inputLabel,
                ]),
                'media_' . $th->excluded,
                $th
            );
        } catch (ApiException | DomainException $th) {
            throw new AiProviderException($th);
        } catch (ClientExceptionInterface $th) {
            throw new AiProviderUnreachableException($th);
        }

        $this->filing?->file($folder, $video, $user);

        return new JsonResponse(new VideoResource($video));
    }

    /**
     * The role of each image (`frame_roles`: start, end or reference), one per frame in the final
     * order. Null when none were sent, which leaves the server's own deduction untouched. Which
     * roles a model takes, and which combinations, is the model card's to say: VideoService
     * refuses the rest with the same 422 before reserving anything.
     *
     * @return list<string>|null
     */
    private function frameRoles(object $payload, int $frameCount): ?array
    {
        $raw = $payload->frame_roles ?? ($payload->{'frame_roles[]'} ?? null);
        if ($raw === null || $raw === '' || $raw === []) {
            return null;
        }

        $roles = is_array($raw) ? array_values($raw) : [$raw];
        foreach ($roles as $role) {
            if (!is_string($role) || !in_array(strtolower(trim($role)), ['start', 'end', 'reference'], true)) {
                throw new UnprocessableEntityException(
                    __('An image role is start, end or reference.'),
                    'frame_roles',
                );
            }
        }

        if (count($roles) !== $frameCount) {
            throw new UnprocessableEntityException(
                __('Send one role per image, in the order of the images.'),
                'frame_roles',
            );
        }

        return array_map(static fn (string $role): string => strtolower(trim($role)), $roles);
    }

    private function frameRolesMessage(InvalidFrameRolesException $error): string
    {
        return match ($error->reason) {
            InvalidFrameRolesException::NOT_A_LIST => __('The image roles must be a list, one per image.'),
            InvalidFrameRolesException::NO_ROLES => __('This model does not take a role for each image.'),
            InvalidFrameRolesException::UNKNOWN_ROLE => __(
                'This model takes the image roles: :roles.',
                [':roles' => implode(', ', $error->allowed)]
            ),
            InvalidFrameRolesException::COUNT => __('Send one role per image, in the order of the images.'),
            InvalidFrameRolesException::TOO_MANY => __('Only one image can be the start and one the end.'),
            InvalidFrameRolesException::END_WITHOUT_START => __('An end image needs a start image.'),
            InvalidFrameRolesException::MIXED_WITH_REFERENCES =>
                __('A start or end image can’t be combined with reference images: keep one or the other.'),
            default =>
                __('A start or end image can’t be combined with reference videos or sounds: keep one or the other.'),
        };
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            // A locked template supplies its own model, so the client need
            // not -- and must not be trusted to -- name one.
            'model' => 'required_without:preset|string',
            'preset' => 'nullable|uuid',
            'source_video_id' => 'sometimes|uuid',
            'source_audio_id' => 'sometimes|uuid',
        ]);
    }

    private function resolveSourceVideo(
        GenerateVideoCommand $cmd,
        object $payload,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): void {
        $sourceVideoId = trim((string) ($payload->source_video_id ?? ''));
        if ($sourceVideoId === '') {
            return;
        }

        try {
            $source = $this->library->ofId(new Id($sourceVideoId));
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'source_video_id');
        }

        if (!$source instanceof VideoEntity) {
            throw new NotFoundException(param: 'source_video_id');
        }

        try {
            $this->libraryAccess->denyUnlessGranted(
                Permission::LIBRARY_ITEM_READ,
                $user,
                $source
            );
        } catch (NotFoundException) {
            throw new NotFoundException(param: 'source_video_id');
        }

        if (!$source->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'source_video_id');
        }

        // Said after the 404s above, so a foreign item stays a 404, and before the file is looked at.
        // A locked preset picks the model later; the check is repeated once it is known.
        $target = trim((string) ($payload->source_video_target ?? '')) ?: 'media:video';
        if (empty($payload->preset)) {
            $this->assertSourceVideoFitsModel($cmd->model->value, $target);
        }

        $file = $source->getOutputFile();
        if (!$file instanceof FileEntity) {
            throw new UnprocessableEntityException(
                'Source video does not have an editable output file.',
                'source_video_id'
            );
        }

        $url = $file->getUrl()->value;
        if ($file->getStorage()->value === $this->cdn->getAdapterLookupKey()) {
            $url = $this->cdn->getTemporaryUrl($file->getObjectKey()->value, 3600);
            $cmd->param('source_video_object_key', $file->getObjectKey()->value);
            $cmd->param('source_video_filename', basename($file->getObjectKey()->value));
            $cmd->param('source_video_content_type', $this->videoContentType($file->getExtension()));
        }

        if (!$url) {
            throw new UnprocessableEntityException(
                'Source video URL could not be resolved.',
                'source_video_id'
            );
        }

        $cmd->param('source_video_url', $url);
        $cmd->param('source_video_target', $target);
    }

    /**
     * A source video goes to one named input of the model. One the model does not have used to be
     * dropped without a word while the generation ran, and was billed, without it (#723).
     */
    private function assertSourceVideoFitsModel(string $model, string $target): void
    {
        $inputs = $this->videoInputKeys($model);
        if ($inputs === null) {
            return;
        }

        foreach ($inputs as $key) {
            if (in_array($target, [$key, 'media:' . $key], true)) {
                return;
            }
        }

        throw new UnprocessableEntityException(
            $inputs === []
                ? __('This model has no video input: it can’t take a source video.')
                : __('“:target” is not a video input of this model. Send source_video_target as one of: :inputs.', [
                    ':target' => $target,
                    ':inputs' => implode(', ', array_map(static fn (string $key): string => 'media:' . $key, $inputs)),
                ]),
            'source_video_target',
        );
    }

    /**
     * The keys of the inputs of a model's card that take a video; null when the registry has no such
     * model, which the generation itself refuses.
     *
     * @return list<string>|null
     */
    private function videoInputKeys(string $model): ?array
    {
        $inputs = $this->mediaInputs($model);

        return $inputs === null
            ? null
            : array_keys(array_filter($inputs, static fn (array $input): bool => $input['video']));
    }

    /**
     * Every media input of a model's card, by key, with whether it takes a video (a `video/*` mime, or
     * "video" in its key when it declares none) and how many files it takes; null when the registry has
     * no such model.
     *
     * @return array<string,array{video:bool,audio:bool,limit:int}>|null
     */
    private function mediaInputs(string $model): ?array
    {
        $card = $this->videoCard($model);
        if ($card === null) {
            return null;
        }

        $inputs = [];
        foreach ($card['config']['media_inputs'] ?? [] as $input) {
            $key = (string) ($input['key'] ?? $input['field'] ?? '');
            $mimes = (array) ($input['mime'] ?? []);
            $videoMimes = array_filter($mimes, static fn ($mime): bool => str_starts_with((string) $mime, 'video/'));
            $audioMimes = array_filter($mimes, static fn ($mime): bool => str_starts_with((string) $mime, 'audio/'));
            if ($key !== '') {
                $inputs[$key] = [
                    'video' => $mimes === [] ? str_contains($key, 'video') : $videoMimes !== [],
                    'audio' => $mimes === [] ? str_contains($key, 'audio') : $audioMimes !== [],
                    'limit' => (int) ($input['limit'] ?? 1),
                ];
            }
        }

        return $inputs;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function videoCard(string $model): ?array
    {
        if ($this->registry === null || $model === '') {
            return null;
        }

        foreach ($this->registry['directory'] ?? [] as $service) {
            foreach ($service['models'] ?? [] as $card) {
                if (($card['key'] ?? null) === $model && ($card['type'] ?? null) === 'video') {
                    return $card;
                }
            }
        }

        return null;
    }

    /**
     * Files go to a media input of the model's card as `media_<key>` uploads, and nowhere else: that is the
     * only place VideoService reads them. Whatever else a request puts on a media input would run, and be
     * billed, without it (#723), so it is refused, naming the field:
     * - text on `<key>` or `media_<key>`, or a file under the bare `<key>`;
     * - a `media_<key>` for a key the card has no input for, and a bare name that is an input of other
     *   video cards (a setting of this card with such a name, like Wan 3.0's `audio`, is not concerned);
     * - more files than the input takes, a source video or voice aimed at it counting for one.
     * Keys the server resolves itself (`source_*`, frames) are not concerned.
     *
     * @param array<array-key,mixed> $fields what is checked: the client's text, its uploads, or composed params
     * @param array<array-key,mixed> $sources the params that say whether a source video or voice is aimed at an input
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity) one refusal per rule above, read from top to bottom
     * @SuppressWarnings(PHPMD.NPathComplexity) same
     */
    private function refuseUnplacedMedia(string $model, array $fields, array $sources): void
    {
        $card = $this->videoCard($model);
        if ($card === null) {
            return;
        }

        $inputs = $this->mediaInputs($model) ?? [];
        $settings = array_column(
            [...($card['config']['params'] ?? []), ...($card['config']['json_params'] ?? [])],
            null,
            'key'
        );
        $taken = [];
        foreach (['video', 'audio'] as $kind) {
            if (trim((string) ($sources["source_{$kind}_id"] ?? '')) !== '') {
                $taken[] = trim((string) ($sources["source_{$kind}_target"] ?? '')) ?: 'media:' . $kind;
            }
        }

        $count = [];
        $sentAs = [];
        foreach ($fields as $name => $value) {
            if (!is_string($name) || $value === null || $value === '' || $value === []) {
                continue;
            }

            $base = str_ends_with($name, '[]') ? substr($name, 0, -2) : $name;
            $isMedia = str_starts_with($base, 'media_');
            $key = $isMedia ? substr($base, 6) : $base;

            // A setting of the card takes its own values: a file there is dropped (VideoService keeps only
            // one of the setting's options) and the generation runs without it.
            if (!$isMedia && isset($settings[$base]) && !isset($inputs[$base])) {
                if ($this->isAFileForASetting($value, $settings[$base])) {
                    $field = $this->inputNamedLike($inputs, $base);
                    $params = [':key' => $name, ':field' => 'media_' . $field . '[]'];
                    throw new UnprocessableEntityException(
                        $field === null
                            ? __('“:key” is a setting that takes one of its values, not a file.', $params)
                            : __('“:key” is a setting, not a file: upload the file in :field.', $params),
                        $name,
                    );
                }

                continue;
            }

            if (!isset($inputs[$key])) {
                // A bare name that is another card's input key may be that card's setting (Wan 3.0 `audio=true`
                // is one, and is ignored here): only an upload or a file reference is a file sent to nowhere.
                $elsewhere = !$isMedia
                    && !isset($settings[$base])
                    && $this->couldBeAFile($value)
                    && $this->isAVideoInputKey($base);
                if ($isMedia || $elsewhere) {
                    throw new UnprocessableEntityException(
                        __('This model has no “:key” input.', [':key' => $name]),
                        $name,
                    );
                }

                continue;
            }

            $items = is_array($value) ? $value : [$value];
            $uploads = array_filter($items, static fn (mixed $item): bool => $item instanceof UploadedFileInterface);
            if (!$isMedia || count($uploads) !== count($items)) {
                $params = [':key' => $name, ':field' => 'media_' . $key . '[]'];
                throw new UnprocessableEntityException(
                    $inputs[$key]['video']
                        ? __('“:key” takes files: upload them in :field, or use source_video_id.', $params)
                        : __('“:key” takes files: upload them in :field.', $params),
                    $name,
                );
            }

            $count[$key] = ($count[$key] ?? 0) + count($uploads);
            $sentAs[$key] = $name;
        }

        foreach ($count as $key => $files) {
            $aimedHere = static fn (string $target): bool => in_array($target, [$key, 'media:' . $key], true);
            $files += count(array_filter($taken, $aimedHere));
            if ($files > $inputs[$key]['limit']) {
                throw new UnprocessableEntityException(
                    __('“:key” takes at most :limit file(s) in all; :sent were sent.', [
                        ':key' => $sentAs[$key],
                        ':limit' => $inputs[$key]['limit'],
                        ':sent' => $files,
                    ]),
                    $sentAs[$key],
                );
            }
        }
    }

    /**
     * An upload, or a string that points to a file: an address (`<scheme>://`, `data:`, `blob:`), a library
     * id (a UUID) or a name ending in a media extension. `true`, `0`, `1`, `16:9`, `v1.5`, `mp4` and plain
     * words are settings: every pattern is anchored.
     */
    private function couldBeAFile(mixed $value): bool
    {
        $address = '^\s*([a-z][a-z0-9+.-]*://|data:|blob:)';
        $uuid = '^\s*[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\s*$';
        $name = '\.(' . implode('|', self::MEDIA_EXTENSIONS) . ')\s*$';
        foreach (is_array($value) ? $value : [$value] as $item) {
            if ($item instanceof UploadedFileInterface) {
                return true;
            }

            if (is_string($item) && preg_match("~$address|$uuid|$name~i", $item) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether what is sent under a setting's name is a file the setting cannot take: any upload, and for a
     * setting that lists its values, a file reference that is not one of them.
     *
     * @param array<string,mixed> $setting
     */
    private function isAFileForASetting(mixed $value, array $setting): bool
    {
        $allowed = array_column($setting['options'] ?? [], 'value');
        foreach (is_array($value) ? $value : [$value] as $item) {
            if ($item instanceof UploadedFileInterface) {
                return true;
            }

            if ($allowed !== [] && $this->couldBeAFile($item) && !in_array($item, $allowed, false)) {
                return true;
            }
        }

        return false;
    }

    /** The key of the first media input whose name contains the setting's (`audio` and `reference_audios`). */
    private function inputNamedLike(array $inputs, string $setting): ?string
    {
        foreach (array_keys($inputs) as $key) {
            if (str_contains((string) $key, $setting)) {
                return (string) $key;
            }
        }

        return null;
    }

    /** Whether a bare name is the key of a media input of some video card. */
    private function isAVideoInputKey(string $name): bool
    {
        foreach ($this->registry['directory'] ?? [] as $service) {
            foreach ($service['models'] ?? [] as $card) {
                if (($card['type'] ?? null) !== 'video') {
                    continue;
                }
                foreach ($card['config']['media_inputs'] ?? [] as $input) {
                    if (($input['key'] ?? $input['field'] ?? null) === $name) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param array<string,mixed> $uploads
     */
    private function refuseRawVideo(object $payload, array $uploads): void
    {
        $empty = static fn (mixed $value): bool => $value === null || $value === '' || $value === [];
        if ($empty($payload->video ?? null) && $empty($uploads['video'] ?? null)) {
            return;
        }

        throw new UnprocessableEntityException(
            __('The “video” field is not accepted. Use source_video_id, or upload the file in a media_* field.'),
            'video',
        );
    }

    private function resolveSourceAudio(
        GenerateVideoCommand $cmd,
        object $payload,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): void {
        $sourceAudioId = trim((string) ($payload->source_audio_id ?? ''));
        if ($sourceAudioId === '') {
            return;
        }

        try {
            $source = $this->library->ofId(new Id($sourceAudioId));
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'source_audio_id');
        }

        if (!$source instanceof CompositionEntity) {
            throw new NotFoundException(param: 'source_audio_id');
        }

        try {
            $this->libraryAccess->denyUnlessGranted(
                Permission::LIBRARY_ITEM_READ,
                $user,
                $source
            );
        } catch (NotFoundException) {
            throw new NotFoundException(param: 'source_audio_id');
        }

        if (!$source->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'source_audio_id');
        }

        // As for the video: after the 404s, before the file is looked at; a locked preset's model comes later.
        $target = trim((string) ($payload->source_audio_target ?? '')) ?: 'media:audio';
        if (empty($payload->preset)) {
            $this->assertSourceAudioFitsModel($cmd->model->value, $target);
        }

        $file = $source->getOutputFile();
        if (!$file instanceof FileEntity) {
            throw new UnprocessableEntityException(
                'Source audio does not have an output file.',
                'source_audio_id'
            );
        }

        $url = $file->getUrl()->value;
        if ($file->getStorage()->value === $this->cdn->getAdapterLookupKey()) {
            $url = $this->cdn->getTemporaryUrl($file->getObjectKey()->value, 3600);
            $cmd->param('source_audio_object_key', $file->getObjectKey()->value);
            $cmd->param('source_audio_filename', basename($file->getObjectKey()->value));
            $cmd->param('source_audio_content_type', $this->audioContentType($file->getExtension()));
        }

        if (!$url) {
            throw new UnprocessableEntityException(
                'Source audio URL could not be resolved.',
                'source_audio_id'
            );
        }

        $cmd->param('source_audio_url', $url);
        $cmd->param('source_audio_target', $target);
    }

    /**
     * A source voice goes to one named audio input of the model, as a source video goes to a video input:
     * aimed at one the model has not, it was placed nowhere and the generation ran without it (#723).
     */
    private function assertSourceAudioFitsModel(string $model, string $target): void
    {
        $inputs = $this->mediaInputs($model);
        if ($inputs === null) {
            return;
        }

        $audio = array_keys(array_filter($inputs, static fn (array $input): bool => $input['audio']));
        foreach ($audio as $key) {
            if (in_array($target, [$key, 'media:' . $key], true)) {
                return;
            }
        }

        throw new UnprocessableEntityException(
            $audio === []
                ? __('This model has no audio input: it can’t take a source voice.')
                : __(
                    '“:target” is not an audio input of this model. Send source_audio_target as one of: :inputs.',
                    [':target' => $target, ':inputs' => 'media:' . implode(', media:', $audio)],
                ),
            'source_audio_target',
        );
    }

    /**
     * The frames picked from the library, in the order the ids were sent.
     *
     * @return list<UploadedFileInterface>
     */
    private function resolveFrameLibraryItems(
        object $payload,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): array {
        $frames = [];
        $value = $payload->frame_library_item_ids
            ?? ($payload->{'frame_library_item_ids[]'} ?? null);
        if ($value === null || $value === '') {
            return $frames;
        }

        $ids = is_array($value) ? array_values($value) : [$value];
        if ($ids === [] || count($ids) > 16) {
            throw new UnprocessableEntityException(
                'Between one and sixteen library frames are allowed.',
                'frame_library_item_ids',
            );
        }

        foreach ($ids as $id) {
            $id = is_scalar($id) ? trim((string) $id) : '';
            if ($id === '') {
                throw new NotFoundException(param: 'frame_library_item_ids');
            }

            try {
                $libraryId = new Id($id);
            } catch (InvalidUuidStringException) {
                throw new NotFoundException(param: 'frame_library_item_ids');
            }

            try {
                $source = $this->library->ofId($libraryId);
            } catch (LibraryItemNotFoundException) {
                throw new NotFoundException(param: 'frame_library_item_ids');
            }

            if (!$source instanceof ImageEntity) {
                throw new NotFoundException(param: 'frame_library_item_ids');
            }

            try {
                $this->libraryAccess->denyUnlessGranted(
                    Permission::LIBRARY_ITEM_READ,
                    $user,
                    $source,
                );
            } catch (NotFoundException) {
                throw new NotFoundException(param: 'frame_library_item_ids');
            }

            if (!$source->getWorkspace()->getId()->equals($workspace->getId())) {
                throw new NotFoundException(param: 'frame_library_item_ids');
            }

            $file = $source->getOutputFile();
            if (!$file instanceof FileEntity) {
                throw new UnprocessableEntityException(
                    'A selected library frame does not have an output file.',
                    'frame_library_item_ids',
                );
            }

            $frames[] = $this->providerFrame($file);
        }

        return $frames;
    }

    /**
     * Interleave library frames and uploads into the order the studio showed.
     *
     * Frame order is not cosmetic: for the eleven two-frame models it decides
     * which image is the start and which is the end, and the models that expose
     * `@image1 … @imageN` are addressed by index from the prompt. Library frames
     * used to be assembled before every upload, so a user could not put an
     * uploaded start image ahead of a library end image.
     *
     * `frame_library_item_positions` carries the 0-based slot each library frame
     * occupies in the final list. Omitted or malformed, the previous behaviour
     * stands — library frames first — so older clients keep working.
     *
     * @param list<UploadedFileInterface> $libraryFrames
     * @param list<UploadedFileInterface> $uploadedFrames
     * @return list<UploadedFileInterface>
     */
    private function orderFrames(
        array $libraryFrames,
        array $uploadedFrames,
        object $payload,
    ): array {
        if ($libraryFrames === [] || $uploadedFrames === []) {
            return array_merge($libraryFrames, $uploadedFrames);
        }

        $raw = $payload->frame_library_item_positions
            ?? ($payload->{'frame_library_item_positions[]'} ?? null);

        if ($raw === null || $raw === '') {
            return array_merge($libraryFrames, $uploadedFrames);
        }

        $positions = is_array($raw) ? array_values($raw) : [$raw];
        $total = count($libraryFrames) + count($uploadedFrames);

        if (count($positions) !== count($libraryFrames)) {
            throw new UnprocessableEntityException(
                'Frame positions must describe every library frame.',
                'frame_library_item_positions',
            );
        }

        $slots = [];
        foreach ($positions as $position) {
            if (!is_numeric($position)) {
                throw new UnprocessableEntityException(
                    'Frame positions must be whole numbers.',
                    'frame_library_item_positions',
                );
            }

            $slot = (int) $position;
            if ($slot < 0 || $slot >= $total || isset($slots[$slot])) {
                throw new UnprocessableEntityException(
                    'Frame positions must be unique and within the frame count.',
                    'frame_library_item_positions',
                );
            }

            $slots[$slot] = true;
        }

        $ordered = [];
        foreach ($positions as $index => $position) {
            $ordered[(int) $position] = $libraryFrames[$index];
        }

        // Uploads fill the slots the library frames did not claim, in the order
        // they arrived.
        $uploads = $uploadedFrames;
        for ($slot = 0; $slot < $total; $slot++) {
            if (!isset($ordered[$slot])) {
                $ordered[$slot] = array_shift($uploads);
            }
        }

        ksort($ordered);

        return array_values($ordered);
    }

    private function providerFrame(FileEntity $file): UploadedFileInterface
    {
        $declaredSize = $file->getSize()->value;
        if (
            $declaredSize < 1
            || $declaredSize > self::MAX_PROVIDER_FRAME_BYTES
        ) {
            throw new UnprocessableEntityException(
                'A selected library frame is empty or too large.',
                'frame_library_item_ids',
            );
        }

        try {
            $contents = $this->files->getFileContents($file);
        } catch (Throwable $error) {
            throw new UnprocessableEntityException(
                'A selected library frame could not be read.',
                'frame_library_item_ids',
                $error,
            );
        }

        $size = strlen($contents);
        if ($size < 1 || $size > self::MAX_PROVIDER_FRAME_BYTES) {
            throw new UnprocessableEntityException(
                'A selected library frame is empty or too large.',
                'frame_library_item_ids',
            );
        }

        $mime = strtolower((string) (new finfo(FILEINFO_MIME_TYPE))
            ->buffer($contents));
        $extension = match ($mime) {
            'image/gif' => 'gif',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new UnprocessableEntityException(
                'A selected library frame is not a supported image.',
                'frame_library_item_ids',
            ),
        };

        return $this->uploadedFiles->createUploadedFile(
            $this->streams->createStream($contents),
            $size,
            UPLOAD_ERR_OK,
            'provider-library-frame.' . $extension,
            $mime,
        );
    }

    private function videoContentType(string $extension): string
    {
        return match (strtolower($extension)) {
            'mov', 'qt' => 'video/quicktime',
            'webm' => 'video/webm',
            'm4v' => 'video/x-m4v',
            'gif' => 'image/gif',
            default => 'video/mp4',
        };
    }

    private function audioContentType(string $extension): string
    {
        return match (strtolower($extension)) {
            'wav' => 'audio/wav',
            'm4a' => 'audio/mp4',
            'aac' => 'audio/aac',
            'ogg' => 'audio/ogg',
            'webm' => 'audio/webm',
            default => 'audio/mpeg',
        };
    }
}
