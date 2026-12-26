<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Application\CommandHandlers\GenerateCompositionCommandHandler;
use Ai\Application\Commands\{GenerateImageCommand, GenerateSpeechCommand, GenerateVideoCommand};
use Ai\Domain\Entities\{AbstractLibraryItemEntity, CompositionEntity, ImageEntity, SpeechEntity, VideoEntity};
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Services\SourceParamPolicy;
use Ai\Infrastructure\Services\FalAi\CompositionService;
use Voice\Application\Commands\ListVoicesCommand;
use Voice\Domain\Entities\VoiceEntity;
use Ai\Domain\ValueObjects\{Model, State};
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\{StudioBrief, StudioPrompt};
use Preset\Application\Commands\ListPresetsCommand;
use Preset\Application\Services\PresetRequestComposer;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\InputRequirementException;
use Preset\Domain\ValueObjects\{Scope, Status, Type};
use Presentation\AccessControls\PresetAccessControl;
use User\Domain\Entities\UserEntity;
use Ai\Infrastructure\Services\FalAi\QueueItemSynchronizer;
use Billing\Domain\Services\BillingService;
use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\FileService;
use Laminas\Diactoros\{Stream, UploadedFile};
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use Shared\Infrastructure\Services\ModelRegistry;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Les générations d'images et de vidéos lancées par un Agent.
 *
 * L'Agent choisit un modèle du forfait, envoie la génération et reprend la main
 * aussitôt : fal la fait tourner, et son résultat arrive plus tard. Le travail de
 * l'Agent la paie, une seule fois, dans son plafond : l'espace n'est ni réservé ni
 * débité par la génération elle-même (`paid_by_mission`).
 *
 * ponytail: modèles fal seulement ; les autres fournisseurs viendront avec leur
 * facturation au retour.
 */
final class MissionMedia
{
    public const MODELS = 'media_models';
    public const IMAGE = 'generate_image';
    public const VIDEO = 'generate_video';
    public const VOICE = 'generate_voice';
    public const MUSIC = 'generate_music';
    public const MOUNT = 'mount_takes';
    public const FONT_EXTENSIONS = ['ttf', 'otf', 'woff', 'woff2'];
    public const KEEP = 'keep_output';
    /** The work a person left on an edit without rendering it (t30): one per edit, apart from its versions. */
    public const DRAFT = 'timeline_draft';
    public const REVIEW = 'review_cut';
    public const RENDER = 'render_timeline';
    public const READ_TIMELINE = 'read_timeline';
    public const WORK = 'read_work';
    public const CARD = 'render_card';
    public const RENDER_JOB = 'render_job';
    /** Meta of a card an Agent drew for its own edit: kept out of the Library lists. */
    public const WORKING_CARD = 'agent_working_card';
    private const RENDER_WORKER = 'render_worker';
    /** This server's measured render speed (t24), for the time a render is announced to take. */
    private const RENDER_RATE = 'render_rate';
    /** A shot detoured by AI, its subject on plain green for the chroma key (t16): no green screen needed at the shoot. */
    public const MATTING = 'bria/video/background-removal/v3';
    /** The finished film enlarged at the very end (t18): Proteus keeps titles, logos and faces as they are. */
    public const UPSCALER = 'fal-ai/topaz/upscale/video';
    public const TIER = 'choose_tier';
    public const ESTIMATE = 'estimate_production';
    /**
     * Production tiers chosen at the brief (t15, 30/09). Names are provisional and carry no price: the cost
     * is the providers' real cost, estimated from the shot list. max_seconds is the work's time limit.
     */
    public const TIERS = [
        'brouillon' => ['label' => 'Brouillon', 'max_seconds' => 1800, 'drafts' => 1, 'hero_drafts' => 1, 'resolution' => '720p',
            'finish' => 'montage simple, son de base, sans étalonnage'],
        'pro' => ['label' => 'Pro', 'max_seconds' => 5400, 'drafts' => 2, 'hero_drafts' => 3, 'resolution' => '1080p',
            'finish' => 'couleurs accordées entre les plans, niveau sonore mesuré'],
        'agence' => ['label' => 'Agence', 'max_seconds' => 10800, 'drafts' => 4, 'hero_drafts' => 8, 'resolution' => '1080p, 4K par agrandissement si le brief le demande',
            'finish' => 'complète : couleurs accordées, look, grain, mixage, sous-titres, déclinaisons'],
    ];
    /** The operation id of a render the person asked for in the editor (t16 lot 6). */
    public const PERSON_EDIT = 'person-edit';
    public const HANDLERS = [self::MODELS, self::IMAGE, self::VIDEO, self::VOICE, self::MUSIC, self::MOUNT, self::KEEP, self::REVIEW, self::RENDER, self::READ_TIMELINE, self::WORK, self::CARD, self::TIER, self::ESTIMATE];
    /** What watching a cut costs, reserved before the call; the real cost replaces it. */
    private const REVIEW_ESTIMATE = 30.0;
    /** The model that watches a cut when the platform names none (t14, 28/09: it caught a cap turning gold that Flash Lite missed). */
    private const REVIEW_MODEL = 'openrouter/~google/gemini-flash-latest';

    /** Les entrées déclarées par les modèles (product.required_inputs) que l'Agent sait fournir. */
    private const FEEDABLE = ['prompt', 'image', 'start_image', 'end_image', 'reference_images', 'video', 'audio', 'mask', 'garment_image', 'model_image'];
    /** Celles qui passent par les images d'entrée (frames en vidéo, images en image) plutôt que par une entrée nommée. */
    private const IMAGE_SLOTS = ['image', 'start_image', 'end_image', 'reference_images'];

    /** Ce que la génération reçoit par d'autres voies, jamais depuis les réglages de l'Agent. */
    private const RESERVED_PARAMS = ['prompt', 'images', 'frames', 'preset', 'frame_urls', 'frame_library_item_ids',
        'frame_library_item_positions', 'source_video_id', 'source_audio_id',
        // g02: only the person consents to a real face, in the Studio; the Agent never sets it.
        'face_consent'];

    public function __construct(
        private MissionAccess $access,
        private ModelRegistry $registry,
        private CostCalculator $calculator,
        private Dispatcher $dispatcher,
        private BillingService $billing,
        private EntityManagerInterface $em,
        private FileService $files,
        private MissionStore $store,
        private QueueItemSynchronizer $fal,
        private CompositionService $music,
        private GenerateCompositionCommandHandler $compositions,
        private ?\AgentWork\Infrastructure\Anthropic\Resources $claudeFiles = null,
        private ?\AgentWork\Infrastructure\Anthropic\ManagedAgentsClient $claude = null,
        private ?\Preset\Application\Services\StylePlanService $stylePlans = null,
        private ?MissionArtifacts $artifacts = null,
        private ?\Ai\Infrastructure\Services\AudioPreparation $preparation = null,
        private ?\Ai\Infrastructure\Services\Custom\Client $viewer = null,
        #[\Easy\Container\Attributes\Inject('option.agents.review_model')]
        private ?string $reviewModel = null,
        private ?\Ai\Infrastructure\Services\Editing\TimelineRenderer $renderer = null,
        private ?\Ai\Application\Services\AudioTranscriptionService $transcriber = null,
        #[\Easy\Container\Attributes\Inject('config.dirs.cache')]
        private ?string $cacheDir = null,
        private ?StudioFeatures $features = null,
        private ?SafeFileRemover $removal = null,
    ) {}

    private function removal(): SafeFileRemover
    {
        return $this->removal ??= new SafeFileRemover();
    }

    /** Entre deux interrogations de fal pour une même prise. */
    private const CHECK_SECONDS = 15;

    /** How long a take back waits for the others of its batch before being handed to the Agent (t08). */
    private const GATHER_SECONDS = 120;

    /**
     * Le veilleur : chaque passage de la boucle demande à fal où en sont les prises
     * de ce travail, reporte le coût réel de celles qui sont revenues et dépose un
     * message pour que l'Agent reprenne avec leurs résultats.
     *
     * Sans lui, rien côté serveur ne relit une génération fal quand les webhooks
     * sont coupés : seul un écran ouvert le faisait.
     */
    public function watch(array $mission): void
    {
        $finished = [];
        $pending = false;
        foreach ($this->takes($mission) as [$operation, $take]) {
            if (time() - (int) ($operation['payload']['take_checked_at'] ?? 0) < self::CHECK_SECONDS) { $pending = true; continue; }
            $error = null;
            if ($take['kind'] === 'output') {
                // Un fichier gardé du bac à sable : Anthropic le publie peu après la fin du tour.
                try { $item = $this->kept($mission, (string) $take['path']); } catch (MissionException $e) { [$error, $item] = [$e->getMessage(), null]; }
                $since = (int) ($operation['payload']['keep_since'] ?? time());
                if ($item === null && $error === null && time() - $since < 180) {
                    $operation['payload'] += ['keep_since' => $since];
                    $operation['payload']['take_checked_at'] = time();
                    $this->store->save($operation);
                    $pending = true;
                    continue;
                }
                $error ??= $item ? null : 'aucun fichier « ' . $take['path'] . ' » dans /mnt/session/outputs/.';
                if ($item) { $take['kind'] = MissionArtifacts::kind($item); }
            } elseif ($take['kind'] === 'render') {
                // An edit rendered by the render worker (t15): the film, its version and its loudness, or why it failed.
                $job = $this->store->get((string) $take['take_id'], $mission['workspace_id']);
                if (in_array($job['status'], ['pending', 'active'], true)) {
                    $operation['payload']['take_checked_at'] = time();
                    $this->store->save($operation);
                    $pending = true;
                    continue;
                }
                $render = $job['payload']['result'] ?? null;
                $item = $render ? $this->em->find(AbstractLibraryItemEntity::class, $render['take_id']) : null;
                $error = $item ? null : 'le rendu a échoué : ' . ($job['payload']['error'] ?? 'raison inconnue');
                $take['kind'] = 'video';
                if ($render) { $take['render'] = ['name' => $job['payload']['name'], 'revision' => $render['revision'], 'duration' => $render['duration'], 'loudness' => $render['loudness']]; }
            } elseif ($take['kind'] === 'audio') {
                $item = $this->collectMusic($mission, (string) $take['take_id']);
                if (is_string($item)) { [$error, $item] = [$item, null]; }
                elseif ($item === null) {
                    $operation['payload']['take_checked_at'] = time();
                    $this->store->save($operation);
                    $pending = true;
                    continue;
                }
            } else {
                try { $item = $this->em->find(AbstractLibraryItemEntity::class, $take['take_id']); } catch (\Throwable) { $item = null; }
                if ($item instanceof AbstractLibraryItemEntity && self::pending($item)) { $item = $this->fal->sync($item); }
            }
            if ($item instanceof AbstractLibraryItemEntity && self::pending($item)) {
                $operation['payload']['take_checked_at'] = time();
                $this->store->save($operation);
                $pending = true;
                continue;
            }
            $finished[] = [$operation, $take, $item, $error];
        }
        if ($finished === []) { return; }
        // t08 (02/10): each message wakes the Agent, and each of its requests reads its whole context again
        // (≈ 25 credits on a spot). A take back while others of the batch are still on their way waits for
        // them, two minutes at most, and they all come back in one message.
        $oldest = min(array_map(fn ($f) => (int) ($f[0]['payload']['take_ready_at'] ?? time()), $finished));
        if ($pending && time() - $oldest < self::GATHER_SECONDS) {
            foreach ($finished as [$operation]) {
                if (!isset($operation['payload']['take_ready_at'])) { $operation['payload']['take_ready_at'] = time(); $this->store->save($operation); }
            }
            return;
        }
        $settled = [];
        foreach ($finished as [$operation, $take, $item, $error]) {
            $settled[] = $this->settle($mission, $operation, $take, $item, $error) + ['item' => $item] + array_intersect_key($take, ['render' => true]);
        }

        // Each finished image or video comes with a small contact sheet (t14, 28/09): the
        // Agent sees its takes as they arrive, without mounting them or spending turns on ffmpeg.
        $sheets = [];
        foreach ($settled as $i => $t) {
            if (count($sheets) < self::SHEETS_PER_MESSAGE && $t['status'] === 'ready' && ($sheet = $this->sheet($mission, $t['item'], $t['kind'])) !== null) {
                $sheets[] = $sheet; $settled[$i]['sheet'] = count($sheets);
            }
        }
        $lines = array_map(fn ($t) => '- ' . $t['take_id'] . ' (' . $t['kind'] . ') : '
            . ($t['status'] === 'ready' ? 'prête' : 'échouée — ' . $t['error']) . ', ' . $t['credits'] . ' crédits'
            . (isset($t['sheet']) ? ' — planche contact ' . $t['sheet'] . ' ci-jointe' : '')
            . (isset($t['render']) ? ' — montage « ' . $t['render']['name'] . ' », version ' . $t['render']['revision'] . ', ' . $t['render']['duration'] . ' s, niveau '
                . json_encode($t['render']['loudness'], JSON_UNESCAPED_UNICODE) . ' (à citer à la livraison) ; visionne-le avec review_cut' : ''), $settled);
        $this->store->create('command', $mission['workspace_id'], $mission['owner_id'], 'media-results:' . implode(',', array_column($settled, 'take_id')),
            ['type' => 'message', 'text' => "Résultats de génération :\n" . implode("\n", $lines)
                . ($sheets !== [] ? "\nRegarde chaque planche jointe avec la grille de take-review avant d'utiliser la prise ; note ton verdict en une ligne par prise." : '')
                . ($this->waiting($mission) ? "\nD'autres prises sont encore en cours ; leurs résultats suivront." : '')
                . "\n" . self::budgetLine($this->budget($mission), $mission)
                . "\nPoursuis le travail à partir de ces résultats."] + ($sheets !== [] ? ['images' => $sheets] : []), $mission['id']);
    }

    /**
     * A model that watches the cut, picture and sound, and says what is wrong with
     * timestamps (t14, 28/09): the one check that sees the film as a viewer does.
     *
     * @return array{output:string,credits:float}
     */
    /**
     * The edit as data, rendered on the server (t16 lot 1, 28/09): the Agent writes a
     * timeline of its takes (clips, transitions, titles in the brand's typeface, logo,
     * music and voice) and gets the film back as a take. Fixing a shot is changing a
     * line and rendering again; every version of the timeline is kept.
     */
    /**
     * Every take of a timeline written into $dir, with the rules of the work's own takes and
     * sources (t16): its file name there, its length, its title and its kind.
     *
     * @return array<string, array{file: string, duration: ?float, title: string, kind: string}>
     */
    public function timelineMedia(array $mission, array $timeline, string $dir): array
    {
        [$workspace, $user] = $this->access->identities($mission);
        $media = [];
        foreach (\Ai\Application\Editing\Timeline::takes($timeline) as $n => $id) {
            [$item, $file] = $this->usable($mission, $workspace, $user, $id);
            $local = $this->local($file);
            $name = "media$n.{$local['extension']}";
            // A link to the kept copy when the disk allows it, a copy otherwise: ffmpeg only reads it.
            if (!@link($local['path'], $dir . DIRECTORY_SEPARATOR . $name)) { copy($local['path'], $dir . DIRECTORY_SEPARATOR . $name); }
            $media[$id] = ['file' => $name, 'duration' => $local['duration'],
                'title' => (string) ($item->getTitle()?->value ?? $id), 'kind' => $local['kind'],
                // A voice-over is heard over the music (t17); other sounds are music unless the timeline says otherwise.
                'role' => $item instanceof SpeechEntity ? 'voice' : null];
        }
        return $media;
    }

    /**
     * Whether most of these videos stand upright (02/10): a page's film takes their shape, as the
     * Agent does once it sees them. Null when none can be measured.
     *
     * @param list<\Ai\Domain\Entities\VideoEntity> $videos
     */
    public function upright(array $videos): ?bool
    {
        $votes = 0;
        foreach ($videos as $video) {
            $file = $video->getOutputFile();
            $size = $file ? $this->preparation?->frameSize($this->local($file)['path']) : null;
            if ($size !== null && $size[0] !== $size[1]) { $votes += $size[1] > $size[0] ? 1 : -1; }
        }
        return $votes === 0 ? null : $votes > 0;
    }

    /**
     * A take's file on this server's disk (t24), read from the storage once and kept, as a take never
     * changes: each render used to download every take of its edit again. Its kind and length are kept
     * beside it. A file left unused for a week goes as new ones come in.
     *
     * @return array{path: string, extension: string, kind: string, duration: ?float}
     */
    private function local(\File\Domain\Entities\AbstractFileEntity $file): array
    {
        $extension = preg_replace('/[^a-z0-9]/', '', strtolower((string) ($file->getExtension() ?: 'bin'))) ?: 'bin';
        $dir = rtrim($this->cacheDir ?: $this->removal()->temporaryDirectory(), '/\\') . DIRECTORY_SEPARATOR . 'takes';
        $path = $dir . DIRECTORY_SEPARATOR . preg_replace('/[^A-Za-z0-9-]/', '', (string) $file->getId()) . '.' . $extension;
        $known = is_file($path) ? json_decode((string) @file_get_contents($path . '.json'), true) : null;
        if (is_array($known)) { @touch($path); return ['path' => $path] + $known; }
        @mkdir($dir, 0775, true);
        $bytes = $this->files->getFileContents($file);
        $kind = explode('/', strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes)))[0];
        $known = ['extension' => $extension, 'kind' => $kind, 'duration' => in_array($kind, ['video', 'audio'], true) ? $this->preparation?->duration($bytes, $extension) : null];
        // Written aside, then renamed: two renders of one edit never read half a file.
        $partial = $path . '.' . bin2hex(random_bytes(4));
        file_put_contents($partial, $bytes);
        rename($partial, $path);
        file_put_contents($partial, json_encode($known, JSON_THROW_ON_ERROR));
        rename($partial, $path . '.json');
        // ponytail: pruned by age on one write in twenty; a size cap if a week of takes outgrows the disk.
        if (random_int(1, 20) === 1) {
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $meta) {
                $take = substr($meta, 0, -5);
                if ((@filemtime($take) ?: 0) < time() - 7 * 86400) {
                    $purpose = $this->cacheDir ? FileRemovalPurpose::CACHE : FileRemovalPurpose::TEMPORARY;
                    $this->removal()->removeFile($take, $purpose);
                    $this->removal()->removeFile($meta, $purpose);
                }
            }
        }
        return ['path' => $path] + $known;
    }

    /** This work, then those it goes on from in the same session: what they made is still at hand. */
    private static function lineage(array $mission): array
    {
        return [$mission['id'], ...($mission['payload']['session_base']['works'] ?? [])];
    }

    private static function madeHere(AbstractLibraryItemEntity $item, array $mission): bool
    {
        return in_array($item->getMeta('agent_mission_id'), self::lineage($mission), true)
            && $item->getState()->isSuccess();
    }

    /** The versions of the edits made there. */
    private static function timelines(MissionStore $store, array $mission): iterable
    {
        foreach (self::lineage($mission) as $work) {
            yield from $store->all('timeline', $mission['workspace_id'], $work);
        }
    }

    /** The latest version of an edit (by name, or the latest of all), newest revision first. */
    public function latestTimeline(array $mission, ?string $name = null): ?array
    {
        $latest = null;
        foreach (self::timelines($this->store, $mission) as $row) {
            if ($name !== null && ($row['payload']['name'] ?? '') !== $name) { continue; }
            if ($latest === null || ($name !== null ? ($row['payload']['revision'] ?? 0) > ($latest['payload']['revision'] ?? 0) : strcmp($row['id'], $latest['id']) > 0)) { $latest = $row; }
        }
        return $latest;
    }

    /**
     * The edit as it stands (t16 lot 6, 29/09): the Agent reads it before touching it again, and when the
     * person retouched it in the editor, what they changed, line by line. Free.
     */
    private function readTimeline(array $mission, array $arguments): array
    {
        $name = trim((string) ($arguments['name'] ?? '')) ?: null;
        $row = $this->latestTimeline($mission, $name);
        if ($row === null) { throw new MissionException('media_timeline_unknown', 422, $name ? "Aucun montage « $name » dans ce travail." : 'Aucun montage dans ce travail : écris-en un avec render_timeline.'); }
        $payload = $row['payload'];
        $answer = ['name' => $payload['name'], 'revision' => $payload['revision'], 'author' => $payload['author'] ?? 'agent',
            'take_id' => $payload['take_id'], 'duration' => $payload['duration'], 'timeline' => $payload['timeline']];
        if (($payload['author'] ?? 'agent') === 'person') {
            $previous = null;
            foreach (self::timelines($this->store, $mission) as $other) {
                if (($other['payload']['name'] ?? '') === $payload['name'] && ($other['payload']['revision'] ?? 0) === $payload['revision'] - 1) { $previous = $other; }
            }
            $answer['person_changes'] = $previous ? \Ai\Application\Editing\Timeline::changes($previous['payload']['timeline'], $payload['timeline']) : [];
            $answer['note'] = 'La personne a retouché ce montage dans l’éditeur. Garde ses choix ; pour une nouvelle modification, pars de cette timeline et relance render_timeline avec base_revision ' . $payload['revision'] . '.';
        }
        return ['output' => json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'credits' => 0.0];
    }

    /**
     * What this work has already produced (t25). A resumed work opens a session without memory, and the
     * Agent had no way to find its own takes again: on 30/09, 22 paid shots had to be handed back by hand.
     */
    private function readWork(array $mission): array
    {
        $kinds = [self::IMAGE => 'image', self::VIDEO => 'video', self::VOICE => 'voice', self::MUSIC => 'music'];
        $timelines = [];
        foreach ($this->store->all('timeline', $mission['workspace_id'], $mission['id']) as $timeline) {
            $name = (string) ($timeline['payload']['name'] ?? '');
            if (($timelines[$name]['revision'] ?? 0) < ($timeline['payload']['revision'] ?? 0)) { $timelines[$name] = $timeline['payload']; }
        }
        $edited = json_encode(array_column($timelines, 'timeline'));
        $takes = []; $failed = 0; $decisions = [];
        foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            $name = $operation['payload']['name'] ?? ''; $arguments = $operation['payload']['arguments'] ?? [];
            $output = json_decode((string) ($operation['payload']['result']['output'] ?? ''), true);
            if ($name === 'ask_user' && $operation['status'] === 'done' && is_array($output)) {
                $decisions[] = ['question' => $arguments['question'] ?? '', 'answer' => implode(' ; ', array_filter([...(array) ($output['selected'] ?? []), $output['text'] ?? '']))];
                foreach ((array) ($output['more'] ?? []) as $more) {
                    $decisions[] = ['question' => $more['question'] ?? '', 'answer' => implode(' ; ', array_filter([...(array) ($more['selected'] ?? []), $more['text'] ?? '']))];
                }
                continue;
            }
            if (!isset($kinds[$name]) || $operation['status'] !== 'done') { continue; }
            $take = $operation['payload']['take'] ?? (is_array($output) ? $output : null);
            if (!is_array($take) || empty($take['take_id'])) { continue; }
            if (($take['status'] ?? '') === 'failed') { $failed++; continue; }
            $takes[] = array_filter(['take_id' => (string) $take['take_id'], 'kind' => $kinds[$name], 'status' => ($take['status'] ?? '') === 'ready' ? 'ready' : 'pending',
                'title' => mb_substr(trim((string) ($arguments['title'] ?? '')), 0, 120), 'model' => $arguments['model'] ?? null, 'duration' => $arguments['duration'] ?? null,
                'prompt' => mb_substr(trim((string) ($arguments['prompt'] ?? $arguments['text'] ?? '')), 0, 200),
                'in_edit' => str_contains((string) $edited, (string) $take['take_id']) ?: null], fn ($value) => $value !== null && $value !== '');
        }
        // Dans l'ordre où elles ont été lancées (identifiants ordonnés dans le temps), comme dans le fil.
        usort($takes, fn ($a, $b) => strcmp($a['take_id'], $b['take_id']));
        $messages = [];
        foreach ($this->store->list('item', $mission['workspace_id'], $mission['id'], 500) as $item) {
            if (($item['payload']['item']['type'] ?? '') !== 'message') { continue; }
            $text = trim(implode("\n", array_column(array_filter((array) ($item['payload']['item']['content'] ?? []), fn ($part) => isset($part['text'])), 'text')));
            if ($text !== '') { $messages[] = mb_substr($text, 0, 1500); }
        }
        $answer = [
            'tier' => $this->store->get($mission['id'])['payload']['tier'] ?? null,
            'decisions' => $decisions,
            'takes' => $takes, 'failed_takes' => $failed,
            'edits' => array_values(array_map(fn ($t) => ['name' => $t['name'], 'revision' => $t['revision'], 'author' => $t['author'] ?? 'agent', 'take_id' => $t['take_id'], 'duration' => $t['duration']], $timelines)),
            'deliverables' => array_values(array_filter(array_map(fn ($a) => $a['payload']['path'] ?? null, iterator_to_array($this->store->all('artifact', $mission['workspace_id'], $mission['id']), false)))),
            // ponytail: ses derniers messages tiennent lieu de notes ; remonter ses fichiers de travail (scénario, découpage) dans le bac à sable s'ils manquent.
            // La liste rend les plus récents d'abord : les six derniers, remis dans l'ordre.
            'your_last_messages' => array_reverse(array_slice($messages, 0, 6)),
            'note' => 'Tout ce qui est « ready » est produit et payé : ne le régénère pas. Regarde les prises avec mount_takes, reprends un montage avec read_timeline, '
                . 'termine ce qui manque et livre. ' . self::budgetLine($this->budget($mission), $mission),
        ];
        return ['output' => json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'credits' => 0.0];
    }

    /** Video shots were produced and no film was handed over: the work is not done (t25). */
    public static function undelivered(MissionStore $store, array $mission): bool
    {
        foreach ($store->all('artifact', $mission['workspace_id'], $mission['id']) as $artifact) {
            $path = strtolower((string) ($artifact['payload']['path'] ?? ''));
            if (($artifact['payload']['kind'] ?? '') === 'video' || preg_match('/\.(mp4|mov|webm)$/D', $path)) { return false; }
        }
        foreach ($store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            if (($operation['payload']['name'] ?? '') === self::VIDEO && ($operation['payload']['take']['status'] ?? '') === 'ready') { return true; }
        }
        return false;
    }

    /** review_cut passes in one work before a film may leave with its remaining defects named (t14). */
    public const REVIEW_PASSES = 2;

    /** Whether this server can watch a film (review_cut): without it, nothing waits on a review. */
    public function canReview(): bool
    {
        return $this->viewer !== null && $this->preparation !== null;
    }

    /**
     * The films review_cut has not passed (t14): the last render of each of the Agent's edits, and any other
     * video handed over, never watched, or watched with something to fix and not watched again. A shot
     * delivered on its own is not a film: its contact sheet was its look. Empty once the work has used its
     * review passes: the film then leaves with its defects named.
     *
     * @return list<string> the films' take ids
     */
    public static function unreviewed(MissionStore $store, array $mission): array
    {
        $shots = []; $verdicts = []; $passes = 0;
        foreach ($store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            $output = json_decode((string) ($operation['payload']['result']['output'] ?? ''), true);
            if (($operation['payload']['name'] ?? '') === self::VIDEO) {
                $take = $operation['payload']['take'] ?? $output;
                if (!empty($take['take_id'])) { $shots[(string) $take['take_id']] = true; }
            }
            if (($operation['payload']['name'] ?? '') === self::REVIEW && $operation['status'] === 'done' && is_array($output)) {
                $passes++;
                $verdicts[(string) ($operation['payload']['arguments']['take_id'] ?? '')] = $output['verdict'] ?? 'to_fix';
            }
        }
        if ($passes >= self::REVIEW_PASSES) { return []; }
        // The last version of each edit the Agent rendered, delivered or put on a page (02/10: write_page, no deliverable).
        $latest = [];
        foreach ($store->all('timeline', $mission['workspace_id'], $mission['id']) as $version) {
            $v = $version['payload'];
            if (($v['author'] ?? 'agent') === 'person' || empty($v['take_id'])) { continue; }
            if ((int) ($v['revision'] ?? 0) >= (int) ($latest[$v['name'] ?? '']['revision'] ?? -1)) { $latest[$v['name'] ?? ''] = $v; }
        }
        $films = [];
        foreach ($latest as $v) { if (($verdicts[(string) $v['take_id']] ?? null) !== 'ok') { $films[(string) $v['take_id']] = true; } }
        foreach ($store->all('artifact', $mission['workspace_id'], $mission['id']) as $artifact) {
            $id = (string) ($artifact['payload']['library_item_id'] ?? '');
            if ($artifact['status'] !== 'done' || $id === '' || ($artifact['payload']['kind'] ?? '') !== 'video' || isset($shots[$id])) { continue; }
            if (($verdicts[$id] ?? null) !== 'ok') { $films[$id] = true; }
        }
        return array_keys($films);
    }

    /**
     * A card drawn by the server (idea from Fal Agent, 29/09): end card, app screen, price, legal
     * line. Its text comes from a font, letter for letter, which no image model promises. Free.
     */
    private function renderCard(array $mission, array $arguments): array
    {
        try { $card = \Ai\Infrastructure\Services\Editing\CardRenderer::normalize($arguments['card'] ?? null); }
        catch (\InvalidArgumentException $error) { throw new MissionException('media_card_invalid', 422, $error->getMessage()); }
        $name = trim((string) preg_replace('/[^\p{L}\p{N}_-]+/u', '-', (string) ($arguments['name'] ?? 'carte')), '-') ?: 'carte';
        [$workspace, $user] = $this->access->identities($mission);
        $dir = $this->removal()->temporaryDirectory() . DIRECTORY_SEPARATOR . 'card-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        try {
            $files = [];
            foreach (\Ai\Infrastructure\Services\Editing\CardRenderer::takes($card) as $n => $id) {
                [, $file] = $this->usable($mission, $workspace, $user, $id);
                $files[$id] = $dir . DIRECTORY_SEPARATOR . "take$n." . strtolower((string) ($file->getExtension() ?: 'bin'));
                file_put_contents($files[$id], $this->files->getFileContents($file));
            }
            try { $png = (new \Ai\Infrastructure\Services\Editing\CardRenderer())->render($card, $files); }
            catch (\RuntimeException $error) { throw new MissionException('media_card_failed', 422, 'La carte n’a pas pu être dessinée : ' . $error->getMessage()); }
        } finally {
            $this->removal()->removeDirectory($dir, FileRemovalPurpose::TEMPORARY);
        }
        $take = $this->artifacts?->take($mission, $name . '.png', $png);
        if ($take === null) { throw new MissionException('media_card_failed', 422, 'La carte n’a pas pu être rangée.'); }
        // A working card (a black filler, an end card to edit in): the work's, not the Library's, until delivered (02/10).
        $take->addMeta(self::WORKING_CARD, true);
        $this->em->flush();
        return ['output' => json_encode(['take_id' => (string) $take->getId(), 'kind' => 'image', 'status' => 'ready', 'name' => $name,
            'width' => $card['width'], 'height' => $card['height'],
            'note' => 'Carte dessinée par le serveur, texte exact. Place-la dans la timeline comme un plan (take, out = sa durée ; au format du film, sinon elle est rognée), livre-la telle quelle, ou donne-la en image de départ d’un plan vidéo. Pour la corriger, change la ligne et relance render_card.'],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
    }

    private function render(array $mission, array $arguments, string $operationId = ''): array
    {
        if (!$this->renderer?->available() || !$this->preparation) { throw new MissionException('media_render_unavailable', 503, 'Le montage sur le serveur n’est pas disponible ici : monte dans le bac à sable (mount_takes).'); }
        try { $timeline = \Ai\Application\Editing\Timeline::normalize($arguments['timeline'] ?? null); }
        catch (\InvalidArgumentException $error) { throw new MissionException('media_timeline_invalid', 422, $error->getMessage()); }
        $name = trim((string) preg_replace('/[^\p{L}\p{N}_-]+/u', '-', (string) ($arguments['name'] ?? 'montage')), '-') ?: 'montage';
        $author = $operationId === self::PERSON_EDIT ? 'person' : 'agent';
        // Never from an older version when the person retouched it (t16 lot 6): the Agent reads it first.
        $latest = $this->latestTimeline($mission, $name);
        if ($author === 'agent' && ($latest['payload']['author'] ?? 'agent') === 'person' && (int) ($arguments['base_revision'] ?? 0) !== (int) $latest['payload']['revision']) {
            throw self::retouched($latest);
        }
        // The version this edit starts from: a retouch the person renders after it wins over the Agent's (t24).
        $base = (int) ($arguments['base_revision'] ?? ($latest['payload']['revision'] ?? 0));
        $expected = \Ai\Infrastructure\Services\Editing\TimelineRenderer::expectedSeconds($timeline, [], $this->renderRate());
        // A pass of the Agent lasts 5 minutes at most, and a minute of film takes about 3 (t15, 30/09): with a
        // render worker running, the Agent's edit waits in line and comes back like a generated take.
        if ($author === 'agent' && $this->renderWorkerAlive()) {
            $payload = ['mission_id' => $mission['id'], 'name' => $name, 'timeline' => $timeline, 'author' => $author, 'expected_seconds' => $expected, 'base_revision' => $base];
            $job = $this->store->create(self::RENDER_JOB, $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':' . $name . ':' . MissionStore::fingerprint($timeline), $payload, $mission['id']);
            // The same edit failed before (a restart, a take given back since): it is tried again, not reported failed at once (t24).
            if ($job['status'] === 'failed') { $job = $this->store->save(['status' => 'pending', 'next_at' => 0, 'payload' => $payload] + $job); }
            return ['output' => json_encode(['take_id' => $job['id'], 'kind' => 'render', 'status' => 'queued', 'name' => $name, 'expected_seconds' => $expected,
                'note' => 'Montage lancé sur le serveur, environ ' . max(1, (int) round($expected / 60)) . ' min. Le film arrive dans un prochain message, avec sa version et sa mesure de niveau : termine ton tour en attendant, ne le relance pas.'],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
        }
        // On the spot: the person's browser waits up to 15 min; the Agent's pass, less than 5.
        $film = $this->produce($mission, $timeline, $name, $author, $author === 'person' ? 840 : min(270, max(110, 2 * $expected)), null, $author === 'agent' ? $base : null);

        return ['output' => json_encode(['take_id' => $film['take_id'], 'kind' => 'video', 'status' => 'ready', 'name' => $name, 'revision' => $film['revision'],
            'version_id' => $film['version_id'], 'duration' => $film['duration'], 'loudness' => $film['loudness'],
            'note' => 'Film monté sur le serveur. loudness est la mesure du fichier livré (EBU R128) : cite-la dans la note de livraison. Visionne-le (review_cut), puis pour corriger un plan modifie seulement sa ligne dans la timeline et relance render_timeline avec le même name.'],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
    }

    /**
     * An edit started without rendering it (t27, « Monter en vidéo »): the first version has no film
     * yet; the editor opens on it at once and the person renders when it suits them.
     */
    public function startEdit(array $mission, array $timeline, string $name): array
    {
        try { $timeline = \Ai\Application\Editing\Timeline::normalize($timeline); }
        catch (\InvalidArgumentException $error) { throw new MissionException('media_timeline_invalid', 422, $error->getMessage()); }

        $version = self::recordVersion($this->store, $mission, $name, ['timeline' => $timeline, 'take_id' => null, 'duration' => null, 'author' => 'person', 'loudness' => null]);
        $this->markUsed($mission, $name, $version['id'], $timeline);

        return $version;
    }

    /**
     * A page's film edited without an Agent (e24): the person's own render, on the spot,
     * its first version kept like any edit's, so the editor reopens it.
     *
     * @return array{take_id: string, version_id: string, revision: int, duration: float, loudness: ?array}
     */
    public function renderForPerson(array $mission, array $timeline, string $name = 'film'): array
    {
        if (!$this->renderer?->available()) { throw new MissionException('media_render_unavailable', 503, __('Films are not edited on this server.')); }
        try { $timeline = \Ai\Application\Editing\Timeline::normalize($timeline); }
        catch (\InvalidArgumentException $error) { throw new MissionException('media_timeline_invalid', 422, $error->getMessage()); }

        return $this->produce($mission, $timeline, $name, 'person', 840);
    }

    /**
     * The film rendered, kept as a take and recorded as the next version of its edit. An Agent's edit
     * ($base: the version it started from) gives way to a retouch the person rendered meanwhile (t24),
     * checked before the render and again before the film is kept.
     *
     * @return array{take_id: string, version_id: string, revision: int, duration: float, loudness: ?array}
     */
    private function produce(array $mission, array $timeline, string $name, string $author, int $timeout, ?\Closure $tick = null, ?int $base = null): array
    {
        $yield = function () use ($mission, $name, $base): void {
            $newer = $base === null ? null : $this->newerThan($mission, $name, $base);
            if (($newer['payload']['author'] ?? null) === 'person') { throw self::retouched($newer); }
            if ($base !== null && $this->draftOf($mission, $name) !== null) {
                throw new MissionException('media_timeline_draft', 422, 'La personne a enregistré des modifications non rendues sur ce montage (un brouillon) : ne rends pas par-dessus. Dis-lui de rendre son brouillon ou de l’abandonner dans l’éditeur, puis reprends à partir de sa version.');
            }
        };
        $yield();
        $started = microtime(true);
        $dir = $this->removal()->temporaryDirectory() . DIRECTORY_SEPARATOR . 'timeline-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        try {
            $media = $this->timelineMedia($mission, $timeline, $dir);
            try { $film = $this->renderer->render($timeline, $media, $dir, $timeout, false, $tick); }
            catch (\RuntimeException $error) {
            // The tool's output is for the logs; the person reads what to do (r17).
            error_log('media render failed: ' . mb_substr($error->getMessage(), 0, 2000));
            throw new MissionException('media_render_failed', 422, function_exists('__') ? __('The film couldn’t be rendered. Try again; if it fails again, change or shorten the shot that stops it.') : 'media_render_failed');
        }
        } finally {
            $this->removal()->removeDirectory($dir, FileRemovalPurpose::TEMPORARY);
        }
        $seconds = microtime(true) - $started;
        $yield();
        $take = $this->artifacts?->take($mission, $name . '.mp4', $film['bytes']);
        if ($take === null) { throw new MissionException('media_render_failed', 422, 'Le film rendu n’a pas pu être rangé.'); }
        if (($film['light'] ?? null) !== null) { $this->artifacts->lightCopy($mission, $take, $film['light']); }
        // Every version is kept: the person's retouches and the Agent's next pass start from the last one.
        $version = self::recordVersion($this->store, $mission, $name, ['timeline' => $timeline, 'take_id' => (string) $take->getId(), 'duration' => $film['duration'],
            'author' => $author, 'loudness' => $film['loudness'] ?? null, 'render_seconds' => (int) round($seconds)]);
        // The film knows its edit (t27): « Reprendre le montage » from the Library opens this version again.
        $take->addMeta('montage', ['mission_id' => $mission['id'], 'name' => $name, 'timeline_id' => $version['id']]);
        $this->markUsed($mission, $name, $version['id'], $timeline);
        $this->learnRate($seconds, \Ai\Infrastructure\Services\Editing\TimelineRenderer::workload($timeline, array_map(fn ($m) => $m['duration'], $media)));

        return ['take_id' => (string) $take->getId(), 'version_id' => $version['id'], 'revision' => $version['payload']['revision'], 'duration' => $film['duration'], 'loudness' => $film['loudness'] ?? null];
    }

    /**
     * A rendered film recorded as the next version of its edit (t24). The number is taken where it is written:
     * two renders ending together each get their own, where both used to claim the same one and the second
     * film was lost, and a missing version no longer makes the count land on an existing one.
     *
     * @param array{take_id: ?string} $version
     */
    public static function recordVersion(MissionStore $store, array $mission, string $name, array $version): array
    {
        $taken = [];
        foreach (self::timelines($store, $mission) as $known) {
            if (($known['payload']['name'] ?? '') === $name) {
                $taken[] = (int) ($known['payload']['revision'] ?? 0);
            }
        }
        for ($revision = max([0, ...$taken]) + 1, $tries = 0; $tries < 50; $revision++, $tries++) {
            $row = $store->create('timeline', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':' . $name . ':' . $revision,
                ['name' => $name, 'revision' => $revision] + $version, $mission['id'], 'done');
            // create() hands back the row already there when another render took this number first.
            if (($row['payload']['take_id'] ?? null) === $version['take_id']) {
                $draft = $store->byKey(self::DRAFT, $mission['workspace_id'], self::draftKey($mission, $name));
                if ($draft !== null) { $store->delete($draft['id']); }
                return $row;
            }
        }
        throw new MissionException('media_render_failed', 422, 'La version rendue n’a pas pu être numérotée.');
    }

    private static function draftKey(array $mission, string $name): string { return 'draft:' . $mission['id'] . ':' . $name; }

    /** What was left unrendered on an edit, whoever it was shown to (t30). */
    public function draftOf(array $mission, string $name): ?array
    {
        return $this->store->byKey(self::DRAFT, $mission['workspace_id'], self::draftKey($mission, $name));
    }

    /**
     * The edit as it stands, kept apart from its versions (t30): « Save the draft », and the automatic save a few
     * seconds after a change, both come here. Only the newest version of an edit takes a draft; an edit put back as it
     * was clears it. Nothing is rendered and nothing is billed.
     *
     * @return array{saved: bool, saved_at?: int, cleared?: bool, reason?: string}
     */
    public function saveDraft(array $mission, array $version, mixed $timeline, string $userId): array
    {
        if (!is_array($timeline)) { throw new MissionException('media_timeline_invalid', 422, 'Le montage envoyé est vide.'); }
        try { $timeline = \Ai\Application\Editing\Timeline::normalize($timeline); }
        catch (\InvalidArgumentException $error) { throw new MissionException('media_timeline_invalid', 422, $error->getMessage()); }
        $name = (string) $version['payload']['name'];
        $latest = $this->latestTimeline($mission, $name);
        if ($latest === null || $latest['id'] !== $version['id']) { return ['saved' => false, 'reason' => 'not_latest']; }

        $draft = $this->draftOf($mission, $name);
        if (json_encode($timeline) === json_encode(\Ai\Application\Editing\Timeline::normalize($version['payload']['timeline']))) {
            if ($draft !== null) { $this->store->delete($draft['id']); }
            return ['saved' => false, 'cleared' => true];
        }
        $payload = ['name' => $name, 'base_id' => $version['id'], 'base_revision' => (int) ($version['payload']['revision'] ?? 1), 'timeline' => $timeline,
            'user_id' => $userId, 'saved_at' => time()];
        if ($draft !== null) {
            $draft['payload'] = $payload;
            $this->store->save($draft);
        } else {
            $this->store->create(self::DRAFT, $mission['workspace_id'], $mission['owner_id'], self::draftKey($mission, $name), $payload, $mission['id'], 'done');
        }

        return ['saved' => true, 'saved_at' => $payload['saved_at']];
    }

    /**
     * What the person may throw away from the list of drafts (t30): the unrendered changes of an edit that has a film, or a
     * montage never rendered that they started themselves (« Montage » or a page's film). Never an Agent's prepared montage.
     */
    public static function discardable(array $mission, array $version): string
    {
        if (($version['payload']['take_id'] ?? null) !== null) { return 'changes'; }

        return !empty($mission['payload']['montage']) || !empty($mission['payload']['page_film']) ? 'montage' : '';
    }

    /** @return array{discarded: string} */
    public function discard(array $mission, array $version): array
    {
        $name = (string) $version['payload']['name'];
        $latest = $this->latestTimeline($mission, $name);
        if ($latest === null || $latest['id'] !== $version['id']) { throw new MissionException('timeline_not_latest', 409, 'Une version plus récente de ce montage existe.'); }
        $kind = self::discardable($mission, $version);
        if ($kind === '') { throw new MissionException('timeline_not_discardable', 422, 'Ce montage a été préparé par l’Agent : il ne se supprime pas d’ici.'); }

        $draft = $this->draftOf($mission, $name);
        if ($draft !== null) { $this->store->delete($draft['id']); }
        if ($kind === 'montage') { $this->store->delete($version['id']); }

        return ['discarded' => $kind];
    }

    /** The newest version of an edit, when it is newer than $base: someone rendered it meanwhile (t24). */
    public function newerThan(array $mission, string $name, int $base): ?array
    {
        $latest = $this->latestTimeline($mission, $name);
        return $latest !== null && (int) ($latest['payload']['revision'] ?? 0) > $base ? $latest : null;
    }

    private static function retouched(array $version): MissionException
    {
        return new MissionException('media_timeline_retouched', 422, 'La personne a retouché ce montage (version ' . $version['payload']['revision'] . ') : relis-le avec read_timeline, garde ses choix et relance render_timeline avec base_revision ' . $version['payload']['revision'] . '.');
    }

    /** Seconds of rendering per unit of work on this server, learnt from its last renders (t24). */
    public function renderRate(): float
    {
        return (float) ($this->store->byKey(self::RENDER_RATE, 'platform', 'rate')['payload']['rate'] ?? \Ai\Infrastructure\Services\Editing\TimelineRenderer::RATE);
    }

    /** A render's time weighed into this server's rate, the last ones counting most. */
    private function learnRate(float $seconds, float $workload): void
    {
        if ($workload <= 0.0) { return; }
        $measured = max(0.2, min(30.0, ($seconds - \Ai\Infrastructure\Services\Editing\TimelineRenderer::START) / $workload));
        try {
            $row = $this->store->create(self::RENDER_RATE, 'platform', 'platform', 'rate', ['rate' => $measured, 'renders' => 0], null, 'done');
            $renders = (int) ($row['payload']['renders'] ?? 0);
            $row['payload'] = ['rate' => round($renders === 0 ? $measured : 0.7 * (float) $row['payload']['rate'] + 0.3 * $measured, 3), 'renders' => $renders + 1];
            $this->store->save($row);
        } catch (MissionException) { /* two renders ending together: one measure is enough */ }
    }

    /**
     * The tier the person chose at the brief (t15): its drafts per shot, resolution and finish for the Agent,
     * and its time limit for the work. Free.
     */
    private function chooseTier(array $mission, array $arguments): array
    {
        $key = strtolower(trim((string) ($arguments['tier'] ?? '')));
        if (!isset(self::TIERS[$key])) { throw new MissionException('media_tier_unknown', 422, 'tier : ' . implode(', ', array_keys(self::TIERS)) . '.'); }
        $tier = self::TIERS[$key];
        $this->store->transaction(function () use ($mission, $key) {
            $fresh = $this->store->get($mission['id']); $fresh['payload']['tier'] = $key; $this->store->save($fresh);
        });
        return ['output' => json_encode(['tier' => $key] + $tier + ['note' => sprintf('Palier %s retenu : le travail peut durer %s h de travail effectif (l’attente des générations et du rendu ne compte pas). '
            . 'Fais %d brouillon(s) par plan et %d pour un plan héros en basse définition, garde le meilleur avec la grille de take-review, puis une seule version finale en %s. Finition : %s.',
            $tier['label'], round($tier['max_seconds'] / 3600, 1), $tier['drafts'], $tier['hero_drafts'], $tier['resolution'], $tier['finish'])], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
    }

    /**
     * What a shot list will cost, line by line, with the same calculator that reserves each generation (t15):
     * the plan shown to the person and the budget are the real prices, not the Agent's arithmetic. Free.
     */
    private function estimateProduction(array $mission, array $arguments): array
    {
        $lines = $arguments['lines'] ?? null;
        if (!is_array($lines) || $lines === [] || !array_is_list($lines) || count($lines) > 80) { throw new MissionException('media_estimate_invalid', 422, 'lines : une liste de 1 à 80 lignes.'); }
        $tools = [self::IMAGE, self::VIDEO, self::MUSIC, self::VOICE];
        $out = []; $total = 0.0;
        foreach ($lines as $n => $line) {
            $tool = is_array($line) ? (string) ($line['tool'] ?? '') : '';
            if (!in_array($tool, $tools, true)) { throw new MissionException('media_estimate_invalid', 422, "lines[$n].tool : " . implode(', ', $tools) . '.'); }
            $count = max(1, min(200, (int) ($line['count'] ?? 1)));
            $args = is_array($line['arguments'] ?? null) ? $line['arguments'] : [];
            // A voice is priced by its text: a length is enough to plan it.
            if ($tool === self::VOICE && !isset($args['text']) && isset($line['characters'])) { $args['text'] = str_repeat('a', max(1, min(20000, (int) $line['characters']))); }
            $unit = round($this->estimate($mission, $tool, $args), 2);
            $out[] = ['label' => mb_substr((string) ($line['label'] ?? $tool), 0, 120), 'count' => $count, 'unit_credits' => $unit, 'credits' => round($unit * $count, 2)]
                + ($unit <= 0.0 ? ['warning' => 'Prix inconnu : vérifie le modèle et ses réglages avec list_media_models.'] : []);
            $total += $unit * $count;
        }
        $budget = $this->budget($mission);
        // The Agent's own thinking came to 42 % of the generations on a 30-shot spot (t15, 30/09): left out, the plan
        // shown to the person was 20 % short. ponytail: one measured ratio; learn it per Agent once more works are logged.
        $reasoning = round(0.4 * $total, 2);
        return ['output' => json_encode(['lines' => $out, 'total_credits' => round($total, 2), 'reasoning_estimate' => $reasoning,
            'total_with_reasoning' => round($total + $reasoning, 2), 'budget_left' => $budget['left'],
            'note' => 'Prix des générations au tarif réel ; reasoning_estimate est ta réflexion et ton montage (≈ 40 % des générations). Montre dans le plan une ligne « Réalisation (réflexion, montage) » à ce montant, et annonce total_with_reasoning comme total.'],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
    }

    /** A render worker gave a sign of life in the last minute (bin/render-worker.php). */
    private function renderWorkerAlive(): bool
    {
        $beat = $this->store->byKey(self::RENDER_WORKER, 'platform', 'worker');
        return $beat !== null && (int) $beat['updated_at'] >= time() - 60;
    }

    /**
     * The render worker's pass (t15): a sign of life, then the oldest edit waiting in line, rendered without
     * the 5-minute limit of an Agent's pass. A render cut short by a restart starts again once, then fails.
     *
     * @return bool whether an edit was rendered
     */
    public function renderNext(?\Closure $beat = null): bool
    {
        $alive = $this->store->create(self::RENDER_WORKER, 'platform', 'platform', 'worker', ['host' => gethostname() ?: ''], null, 'active');
        if (time() - (int) $alive['updated_at'] >= 20) { $this->store->save($alive); }
        foreach ($this->store->due(self::RENDER_JOB, 1) as $job) {
            $lease = $this->store->claim($job['id'], 120);
            if ($lease === null) { return false; }
            $job = $this->store->get($job['id']);
            try {
                $mission = $this->store->get((string) $job['payload']['mission_id'], $job['workspace_id']);
                $result = $this->produce($mission, $job['payload']['timeline'], $job['payload']['name'], $job['payload']['author'], 7200,
                    function () use ($job, $lease, $beat) { $this->store->renewLease($job['id'], $lease, 120); if ($beat) { $beat(); } },
                    // Queued before t24, a job has no base: it is rendered as before.
                    isset($job['payload']['base_revision']) ? (int) $job['payload']['base_revision'] : null);
                $job = $this->store->get($job['id']); $job['status'] = 'done'; $job['payload']['result'] = $result;
            } catch (\Throwable $error) {
                $job = $this->store->get($job['id']);
                $job['payload']['attempts'] = (int) ($job['payload']['attempts'] ?? 0) + 1;
                $job['payload']['error'] = mb_substr($error instanceof MissionException ? ($error->detail ?: $error->reason) : $error->getMessage(), 0, 300);
                if ($error instanceof MissionException || $job['payload']['attempts'] >= 2) { $job['status'] = 'failed'; } else { $job['next_at'] = time() + 30; }
            } finally {
                $this->store->save($job);
                $this->store->release($job['id'], $lease);
            }
            return true;
        }
        return false;
    }

    private function review(array $mission, array $arguments): array
    {
        if (!$this->viewer || !$this->preparation) { throw new MissionException('media_review_unavailable', 503, 'Le visionnage du montage n’est pas disponible sur ce serveur.'); }
        [$workspace, $user] = $this->access->identities($mission);
        [, $file] = $this->usable($mission, $workspace, $user, (string) ($arguments['take_id'] ?? ''));
        $bytes = $this->files->getFileContents($file);
        if (!str_starts_with(strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes)), 'video/')) {
            throw new MissionException('media_review_video_only', 422, 'review_cut regarde une vidéo : donne le take_id du film monté (keep_output).');
        }
        $preview = $this->preparation->videoPreview($bytes, (string) ($file->getExtension() ?: 'mp4'));
        if ($preview === null || strlen($preview) > 20 * 1024 * 1024) { throw new MissionException('media_review_unavailable', 503, 'Le film n’a pas pu être préparé pour le visionnage.'); }
        $model = new Model($this->reviewModel ?: self::REVIEW_MODEL);
        $brief = trim((string) ($arguments['brief'] ?? ''));
        $response = $this->viewer->sendRequest($model, 'POST', '/chat/completions', [
            'model' => preg_replace('#^[^/]+/#', '', $model->value),
            'messages' => [['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => "You review a video ad before delivery, as an agency's film supervisor. Watch it and listen to it.\n"
                    . ($brief !== '' ? "The brief and what matters: " . mb_substr($brief, 0, 3000) . "\n" : '')
                    . "List, with timestamps (mm:ss), only real problems, most serious first: products, characters or objects that change "
                    . "shape, color or material between shots; wrong, garbled or unwanted text, logo or label; faces, hands, morphing, unnatural "
                    . "motion; jump cuts, bad continuity, a shot held too long or too short; sound: silence, abrupt start or end, music drowning "
                    . "the voice, loudness, sync. For each: timestamp, what is wrong, how to fix it. Then one line on the rhythm and one on the "
                    . "sound. Answer in French, at most 250 words. Say plainly when you see no problem; never invent one.\n"
                    . "End with one last line, exactly « VERDICT: OK » when nothing must be fixed before delivery, otherwise « VERDICT: À CORRIGER »."],
                ['type' => 'video_url', 'video_url' => ['url' => 'data:video/mp4;base64,' . base64_encode($preview)]],
            ]]],
            'max_tokens' => 1500,
        ], timeout: 180);
        $body = json_decode((string) $response->getBody(), true);
        $notes = trim((string) ($body['choices'][0]['message']['content'] ?? ''));
        if ($notes === '') { throw new MissionException('media_review_failed', 502, 'Le visionnage n’a rien rendu : relance-le une fois, puis livre en le disant.'); }
        $credits = (float) $this->calculator->calculate((int) ($body['usage']['prompt_tokens'] ?? 0), $model, CostCalculator::INPUT)->value
            + (float) $this->calculator->calculate((int) ($body['usage']['completion_tokens'] ?? 0), $model, CostCalculator::OUTPUT)->value;
        // t14: the verdict the delivery check reads; without one, the film is taken as having something to fix.
        $verdict = preg_match('/VERDICT\s*:\s*OK\b/iu', $notes) ? 'ok' : 'to_fix';
        $notes = trim((string) preg_replace('/^.*VERDICT\s*:.*$/imu', '', $notes));

        return ['output' => json_encode(['notes' => $notes, 'verdict' => $verdict,
            'note' => $verdict === 'ok' ? 'Rien à corriger avant livraison : livre ce film.'
                : 'Corrige ce qui est un défaut (régénère ou retouche le plan, puis remonte), revois le nouveau film (deux visionnages au plus dans ce travail), et cite ce qui reste dans la note de livraison.'],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => round($credits, 4)];
    }

    /** At most this many sheets ride on one results message. */
    private const SHEETS_PER_MESSAGE = 8;

    /**
     * A small JPEG of a finished take, for an Agent that can look at images; null when
     * the engine cannot, the server has no ffmpeg, or the take is not a picture.
     *
     * @return null|array{media_type: string, data: string}
     */
    private function sheet(array $mission, mixed $item, string $kind): ?array
    {
        if (!$this->preparation || !in_array($kind, ['image', 'video'], true) || !$item instanceof AbstractLibraryItemEntity
            || ($mission['payload']['configuration']['profile']['capabilities']['images'] ?? false) !== true) { return null; }
        try {
            $file = method_exists($item, 'getOutputFile') ? $item->getOutputFile() : null;
            if ($file === null) { return null; }
            $jpeg = $this->preparation->contactSheet($this->files->getFileContents($file), (string) ($file->getExtension() ?: ($kind === 'video' ? 'mp4' : 'png')), $kind === 'video');
        } catch (\Throwable) { return null; }
        // The same ceiling as the images a person gives the Agent (MissionInputs).
        return $jpeg !== null && $jpeg !== '' && strlen($jpeg) <= 750 * 1024 ? ['media_type' => 'image/jpeg', 'data' => base64_encode($jpeg)] : null;
    }

    /**
     * Où en est le budget du travail, réflexion comprise. L'Agent ne voit pas le coût
     * de ses propres jetons : le 22/09, il annonçait 1 411 crédits pour 2 004,75 débités.
     *
     * @param float $pending Un coût déjà exécuté mais pas encore compté par la passerelle.
     * @return array{cap:float,reasoning:float,generations:float,left:float}
     */
    public function budget(array $mission, float $pending = 0.0): array
    {
        $p = $this->store->get($mission['id'])['payload'];
        $cap = (float) ($p['credit_cap'] ?? 0);
        // Même compte que le plafond du fournisseur (MissionService::committed) : les actions ne sont pas deux fois dans la réflexion.
        $generations = (float) ($p['tool_committed_credits'] ?? 0) + $pending;
        $reasoning = MissionService::committed($p) - (float) ($p['tool_committed_credits'] ?? 0);

        return ['cap' => round($cap, 2), 'reasoning' => round($reasoning, 2), 'generations' => round($generations, 2),
            'left' => round(max(0.0, $cap - $reasoning - $generations), 2)];
    }

    /** @param array{cap:float,reasoning:float,generations:float,left:float} $budget */
    private static function budgetLine(array $budget, array $mission): string
    {
        // Recette 27/09 : le film monté, le budget s'est épuisé au moment de le ranger (montage et livraison ≈ 20 % du plafond).
        $reserve = (int) ceil(max(250, $budget['cap'] * 0.2));
        $line = sprintf('Budget du travail : %s crédits sur %s engagés (ta réflexion %s, générations %s) ; il reste %s crédits. '
            . 'Garde toujours %s crédits pour assembler et livrer : en dessous, ne crée plus rien, livre avec ce que tu as.',
            $budget['reasoning'] + $budget['generations'], $budget['cap'], $budget['reasoning'], $budget['generations'], $budget['left'], $reserve);
        // Recette 27/09 : croyant 745 crédits le tout, il a monté une « vidéo » de 4 images fixes, sans un plan animé.
        if (!empty($mission['payload']['auto_budget']) && ($slice = (float) ($mission['payload']['budget_slice'] ?? 0)) > 0) {
            $line .= sprintf(' Ce plafond s’étend de lui-même par tranches de %s crédits : ne renonce pas à ce que la demande exige (une vidéo a des plans animés) '
                . 'pour tenir dans cette tranche, mais ne dépense rien au-delà du nécessaire.', round($slice));
        }
        return $line;
    }

    /**
     * Remet une image ou une vidéo terminée de ce travail comme livrable. Elle est
     * déjà dans la Bibliothèque : le livrable la désigne, sans recopier le fichier.
     */
    public function deposit(array $mission, string $takeId, string $filename): array
    {
        $take = $this->take($mission, $takeId);
        $takeId = (string) $take->getId();
        // A card delivered as it is joins the Library like any delivered take.
        if ($take->getMeta(self::WORKING_CARD)) { $take->removeMeta(self::WORKING_CARD); $this->em->flush(); }
        $file = $take->getOutputFile();
        $extension = strtolower($file->getExtension() ?: match (true) { $take instanceof ImageEntity => 'png', $take instanceof VideoEntity => 'mp4', default => 'mp3' });
        $name = trim(pathinfo($filename, PATHINFO_FILENAME)) ?: 'prise-' . substr($takeId, -8);

        return $this->store->transaction(function () use ($mission, $takeId, $name, $extension, $take, $file) {
            $artifact = $this->store->create('artifact', $mission['workspace_id'], $mission['owner_id'], 'take:' . $takeId, [
                'path' => mb_substr($name, 0, 110) . '.' . $extension, 'library_item_id' => $takeId,
                'kind' => match (true) { $take instanceof ImageEntity => 'image', $take instanceof VideoEntity => 'video', default => 'audio' },
                'url' => (string) $file->getUrl()->value, 'size_bytes' => (int) $file->getSize()->value,
            ] + ($file instanceof \File\Domain\Entities\ImageFileEntity ? ['width' => $file->getWidth()->value, 'height' => $file->getHeight()->value] : []), $mission['id']);
            if ($artifact['status'] === 'done') { return $artifact; }
            $artifact['payload'] += MissionArtifacts::provenance($this->store, $mission, $artifact, $artifact['payload']['path']);
            $artifact['status'] = 'done';
            return $this->store->save($artifact);
        });
    }

    /**
     * Le montage se fait dans le bac à sable de l'Agent Claude, où ffmpeg est installé :
     * ses prises y arrivent en fichiers (lecture seule, /mnt/session/uploads), et le film
     * qu'il écrit dans /mnt/session/outputs revient comme livrable (MissionArtifacts).
     * Le bac à sable n'atteint pas notre stockage : on lui envoie les fichiers.
     */
    private function mount(array $mission, array $arguments): array
    {
        $session = $this->sandbox($mission);
        $files = [];
        // Un fichier déjà monté se remonte en erreur 400 (23/09) : l'Agent qui réessaie ne monte que le reste.
        $mounted = [];
        // Par chemin : Anthropic monte une copie du fichier, sous un autre file_id (vu en réel le 23/09).
        foreach ($this->claude->pages('/sessions/' . $session . '/resources') as $resource) { $mounted[$resource['mount_path'] ?? ''] = true; }
        [$workspace, $user] = $this->access->identities($mission);
        foreach (array_slice(array_values(array_unique(array_map('strval', (array) ($arguments['take_ids'] ?? [])))), 0, 20) as $takeId) {
            // Ses prises, ou un clip, une voix, une musique que la personne lui a confiés.
            [$take, $file] = $this->usable($mission, $workspace, $user, $takeId);
            $bytes = $this->files->getFileContents($file);
            $mime = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes));
            $extension = strtolower((string) $file->getExtension());
            // A client's brand kit (t13): its fonts are mounted too, for supers and the end card.
            $kind = match (true) {
                in_array(explode('/', $mime)[0], ['image', 'video', 'audio'], true) => explode('/', $mime)[0],
                str_starts_with($mime, 'font/') || in_array($extension, self::FONT_EXTENSIONS, true) => 'font',
                default => throw new MissionException('media_mount_unsupported', 422, "« $takeId » n'est ni une image, ni une vidéo, ni un son, ni une police ($mime)."),
            };
            $name = $kind . '-' . substr((string) $take->getId(), -8) . '.' . ($extension ?: match ($kind) { 'video' => 'mp4', 'image' => 'png', 'font' => 'ttf', default => 'mp3' });
            if (!isset($mounted['/mnt/session/uploads/' . $name])) {
                $fileId = $this->claudeFiles->upload($mission, $name, $bytes);
                $this->claude->request('POST', '/sessions/' . $session . '/resources', ['type' => 'file', 'file_id' => $fileId, 'mount_path' => '/' . $name]);
            }
            $files[] = ['take_id' => $takeId, 'kind' => $kind, 'path' => '/mnt/session/uploads/' . $name];
        }
        if ($files === []) { throw new MissionException('media_mount_empty', 422, 'take_ids doit désigner au moins une prise terminée de ce travail ou un fichier confié par la personne.'); }

        return ['output' => json_encode(['files' => $files,
            'note' => 'Fichiers en lecture seule, pour un travail dans le terminal. Tu as déjà vu chaque prise sur sa planche contact : ne les rouvre pas pour les regarder, '
                // Recette 26/09 : 700 crédits de réflexion à recadrer et relire une affiche au pixel près.
                // t08 (29/09) : planches et vignettes écrites dans outputs partaient chez la personne comme livrables.
                . 'et n’ouvre jamais une image en pleine taille (chaque lecture d’image coûte cher). Tes fichiers de travail (planches, vignettes, essais) vont dans /tmp. '
                . 'Seul un fichier à reprendre en génération (dernière image d’un plan, masque…) va dans /mnt/session/outputs/, puis keep_output. '
                . 'Un film se monte avec render_timeline, pas ici.'],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
    }

    /** La session Claude du travail : le bac à sable où l'Agent monte ses fichiers. */
    private function sandbox(array $mission): string
    {
        if (\AgentWork\Domain\Provider::mission($mission) !== \AgentWork\Domain\Provider::ANTHROPIC || !$this->claudeFiles || !$this->claude
            || empty($mission['payload']['session_id'])) {
            throw new MissionException('media_mount_unavailable', 422, 'Le montage se fait dans le bac à sable d’un Agent Claude ; ce moteur n’en a pas.');
        }

        return \AgentWork\Infrastructure\Anthropic\ManagedAgentsClient::id($mission['payload']['session_id']);
    }

    /**
     * Garde un fichier écrit dans /mnt/session/outputs (dernière image d'un plan pour enchaîner
     * le suivant, masque, piste mixée…) comme prise de ce travail : les générations, le montage
     * et le dépôt le reprennent. Anthropic publie une sortie avec un décalage : pas encore là,
     * le veilleur la reprend et l'Agent reçoit son take_id dans un prochain message.
     */
    private function keep(array $mission, array $arguments): array
    {
        $this->sandbox($mission);
        $name = trim((string) preg_replace('#^/?mnt/session/outputs/#', '', trim((string) ($arguments['path'] ?? ''))), '/');
        if ($name === '' || str_contains($name, '..')) { throw new MissionException('media_keep_path', 422, 'path doit désigner un fichier de /mnt/session/outputs/.'); }
        $take = $this->kept($mission, $name);

        return ['output' => json_encode($take === null
            ? ['take_id' => 'output:' . $name, 'kind' => 'output', 'path' => $name, 'status' => 'queued',
                'note' => 'Le bac à sable n’a pas encore publié ce fichier : son take_id arrivera dans un prochain message. Termine ton tour s’il n’y a rien d’autre à lancer.']
            : ['take_id' => (string) $take->getId(), 'kind' => MissionArtifacts::kind($take), 'status' => 'ready',
                'note' => 'Utilisable dans images, frames, media, mount_takes et deposit_deliverable. Il n’est plus livré tel quel à la fin.'],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
    }

    /** La prise tirée d'une sortie du bac à sable, ou null tant qu'Anthropic ne l'a pas publiée. */
    private function kept(array $mission, string $name): ?AbstractLibraryItemEntity
    {
        $session = $this->sandbox($mission);
        foreach ($this->claude->pages('/files', ['scope_id' => $session]) as $file) {
            if (($file['downloadable'] ?? false) !== true || basename((string) ($file['filename'] ?? '')) !== basename($name)) { continue; }
            $key = $mission['id'] . ':' . \AgentWork\Infrastructure\Anthropic\ManagedAgentsClient::id($file['id']);
            // Gardé deux fois, un fichier reste une seule prise.
            $known = $this->store->byKey('kept_output', $mission['workspace_id'], $key);
            if ($known) { return $this->em->find(AbstractLibraryItemEntity::class, $known['payload']['take_id']); }
            $stream = $this->claude->download('GET', '/files/' . \AgentWork\Infrastructure\Anthropic\ManagedAgentsClient::id($file['id']) . '/content');
            try { $bytes = (string) stream_get_contents($stream); } finally { fclose($stream); }
            $take = $this->artifacts?->take($mission, basename($name), $bytes);
            if ($take === null) { throw new MissionException('media_keep_unsupported', 422, "« $name » n'est ni une image, ni une vidéo, ni un son."); }
            // Le livrable de fin de travail le saute (MissionArtifacts::capture).
            $this->store->create('kept_output', $mission['workspace_id'], $mission['owner_id'], $key, ['take_id' => (string) $take->getId(), 'path' => $name], $mission['id'], 'done');
            return $take;
        }

        return null;
    }

    /**
     * « Dans N montages » (t27): each creation an edit uses points to its latest version, so its menu leads
     * back to it. The ten latest edits at most; a creation dropped from an edit keeps the link until then.
     */
    private function markUsed(array $mission, string $name, string $versionId, array $timeline): void
    {
        $ids = array_unique(array_filter(array_map(fn ($row) => (string) ($row['take'] ?? ''), [...($timeline['clips'] ?? []), ...($timeline['audio'] ?? [])])));
        foreach ($ids as $id) {
            try { $item = $this->em->find(AbstractLibraryItemEntity::class, $id); } catch (\Throwable) { $item = null; }
            if (!$item instanceof AbstractLibraryItemEntity || (string) $item->getWorkspace()->getId() !== $mission['workspace_id']) { continue; }
            $used = (array) ($item->getMeta('montages') ?? []);
            $key = $mission['id'] . ':' . $name;
            unset($used[$key]);
            $used[$key] = ['mission_id' => $mission['id'], 'timeline_id' => $versionId, 'name' => $name];
            $item->addMeta('montages', array_slice($used, -10, null, true));
        }
        $this->em->flush();
    }

    /** Une prise terminée de ce travail : image, vidéo, voix ou musique (un identifiant d'envoi de musique vaut sa piste). */
    private function take(array $mission, string $takeId): AbstractLibraryItemEntity
    {
        try {
            $job = $this->store->get($takeId, $mission['workspace_id']);
            if ($job['kind'] === 'media_job' && isset($job['payload']['library_item_id'])) { $takeId = (string) $job['payload']['library_item_id']; }
        } catch (MissionException) { /* un identifiant de Bibliothèque */ }
        try { $take = $this->em->find(AbstractLibraryItemEntity::class, $takeId); } catch (\Throwable) { $take = null; }
        if (!($take instanceof ImageEntity || $take instanceof VideoEntity || $take instanceof SpeechEntity || $take instanceof CompositionEntity)
            || $take->getOutputFile() === null || !self::madeHere($take, $mission)) {
            throw new MissionException('deliverable_take_unavailable', 422, 'take_id doit désigner une image, une vidéo, une voix ou une musique terminée de ce travail.');
        }

        return $take;
    }

    /**
     * Ce que l'Agent a créé pour ce travail, dans l'ordre : images, plans, voix, musiques,
     * y compris ce qui est encore en cours. La personne voit tout ce qui a servi au film
     * final, pas seulement le film (recette 26/09).
     *
     * @return list<array{id:string,type:string,status:string,title:string,url?:string,kind?:string,library_item_id?:string}>
     */
    public function creations(array $mission): array
    {
        $types = ['generate_image' => 'image', 'generate_video' => 'video', 'generate_voice' => 'voice', 'generate_music' => 'music', 'keep_output' => 'file'];
        $result = [];
        foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            $type = $types[$operation['payload']['name'] ?? ''] ?? null;
            if ($type === null || !in_array($operation['status'], ['done', 'approved', 'executing'], true)) { continue; }
            $output = json_decode((string) ($operation['payload']['result']['output'] ?? ''), true);
            $take = $operation['payload']['take'] ?? (is_array($output) ? $output : null);
            // Autorisée ou en cours d'envoi, elle est déjà en route : le fil la montre aussitôt, orbe compris,
            // au lieu de « attend votre autorisation » pendant les minutes du lancement (recette 27/09).
            if ($operation['status'] !== 'done') { $take = ['take_id' => 'pending:' . $operation['id'], 'status' => 'queued']; }
            if (!is_array($take) || empty($take['take_id'])) { continue; }
            $arguments = $operation['payload']['arguments'] ?? [];
            // Son heure de lancement : le chat la place dans le fil juste après l'étape qui l'a demandée (27/09).
            $row = ['id' => $operation['id'], 'type' => $type, 'created_at' => (int) $operation['created_at'],
                'status' => match ($take['status'] ?? '') { 'ready' => 'ready', 'failed' => 'failed', default => 'pending' },
                'title' => mb_substr(trim((string) ($arguments['title'] ?? $arguments['prompt'] ?? $arguments['text'] ?? basename((string) ($arguments['path'] ?? '')))), 0, 160)];
            if ($row['status'] === 'ready') {
                try { $item = $this->take($mission, (string) $take['take_id']); } catch (MissionException) { continue; }
                $row += ['kind' => MissionArtifacts::kind($item), 'url' => (string) $item->getOutputFile()->getUrl()->value, 'library_item_id' => (string) $item->getId()];
            }
            $result[] = $row;
        }
        // Each edit (t16), at its latest version, whoever rendered it, with what the person needs to retouch it.
        $latest = [];
        foreach ($this->store->all('timeline', $mission['workspace_id'], $mission['id']) as $timeline) {
            $name = (string) ($timeline['payload']['name'] ?? '');
            if (($latest[$name]['payload']['revision'] ?? 0) < ($timeline['payload']['revision'] ?? 0)) { $latest[$name] = $timeline; }
        }
        foreach ($latest as $name => $timeline) {
            try { $item = $this->take($mission, (string) $timeline['payload']['take_id']); } catch (MissionException) { continue; }
            $result[] = ['id' => $timeline['id'], 'type' => 'montage', 'created_at' => (int) $timeline['created_at'], 'status' => 'ready',
                'title' => $name . ' · version ' . $timeline['payload']['revision'], 'kind' => 'video', 'url' => (string) $item->getOutputFile()->getUrl()->value,
                'library_item_id' => (string) $item->getId(), 'timeline_id' => $timeline['id'],
                'edit_url' => '/app/missions/' . $mission['id'] . '/timelines/' . $timeline['id']];
        }
        // Dans l'ordre où l'Agent les a lancées (identifiants ordonnés dans le temps).
        usort($result, fn ($a, $b) => strcmp($a['id'], $b['id']));

        return $result;
    }

    /** Le nom commercial d'un modèle (« Kling O1 Standard »), jamais son identifiant chez le fournisseur. */
    public function modelName(string $key): ?string
    {
        foreach ($this->registry['directory'] as $service) {
            foreach ($service['models'] ?? [] as $model) {
                if (($model['key'] ?? '') === $key) { return $model['name'] ?? null; }
            }
        }

        return null;
    }

    /** Une prise de ce travail n'est pas encore revenue de fal. */
    public function waiting(array $mission): bool
    {
        foreach ($this->takes($mission) as $unused) { return true; }
        return false;
    }

    /** @return iterable<array{0:array,1:array}> Les prises lancées par ce travail et pas encore revenues. */
    private function takes(array $mission): iterable
    {
        foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            if ($operation['status'] !== 'done' || isset($operation['payload']['take'])) { continue; }
            $take = json_decode((string) ($operation['payload']['result']['output'] ?? ''), true);
            if (is_array($take) && isset($take['take_id'], $take['kind']) && ($take['status'] ?? '') === 'queued') { yield [$operation, $take]; }
        }
    }

    private static function pending(AbstractLibraryItemEntity $item): bool
    {
        return in_array($item->getState(), [State::DRAFT, State::QUEUED, State::PROCESSING], true);
    }

    /**
     * Le coût réel remplace l'estimation, dans la facture du travail comme dans
     * l'engagé de son plafond. Une prise échouée ne coûte rien.
     */
    private function settle(array $mission, array $operation, array $take, ?AbstractLibraryItemEntity $item, ?string $error = null): array
    {
        $ready = $item !== null && $item->getState()->isSuccess();
        // Une musique prend l'identifiant de sa piste une fois rangée : c'est lui qu'on dépose.
        if ($item !== null) { $take['take_id'] = (string) $item->getId(); }
        $real = $ready ? round((float) ($item->getCost()->value ?? 0), 6) : 0.0;
        $estimate = (float) ($operation['payload']['result']['credits'] ?? 0);
        $result = ['take_id' => $take['take_id'], 'kind' => $take['kind'], 'status' => $ready ? 'ready' : 'failed', 'credits' => round($real, 2)]
            + ($ready ? [] : ['error' => (string) ($error ?? $item?->getMeta('failure_reason') ?? $item?->getMeta('provider_error_type') ?? 'La génération a échoué chez le fournisseur.')]);

        $this->store->transaction(function () use ($mission, $operation, $result, $real, $estimate) {
            $operation = $this->store->get($operation['id']);
            if (isset($operation['payload']['take'])) { return; }
            $operation['payload']['result']['credits'] = $real;
            $operation['payload']['take'] = $result;
            $this->store->save($operation);
            $fresh = $this->store->get($mission['id']);
            $fresh['payload']['tool_committed_credits'] = max(0.0, (float) ($fresh['payload']['tool_committed_credits'] ?? 0) + $real - $estimate);
            $this->store->save($fresh);
        });

        return $result;
    }

    /** @return array{output:string,credits:float} */
    public function execute(array $mission, string $handler, array $arguments, string $operationId = ''): array
    {
        [$workspace, $user] = $this->access->identities($mission);
        if ($handler === self::MODELS) {
            $kind = in_array($arguments['kind'] ?? '', ['image', 'music', 'voice', 'style', 'cinema', 'preset'], true) ? $arguments['kind'] : 'video';
            $list = match ($kind) {
                'voice' => $this->voiceList($workspace, $user, (string) ($arguments['language'] ?? '')),
                'preset' => ['presets' => [...array_map(fn ($p) => self::describePreset($p, 'image'), $this->presets($workspace, $user, Type::IMAGE_GENERATION)),
                    ...array_map(fn ($p) => self::describePreset($p, 'video'), $this->presets($workspace, $user, Type::VIDEO_GENERATION))],
                    'note' => 'Passe preset (son titre ou son id) à generate_image ou generate_video, avec les images qu’il demande. Ouvert, son invite (adds) précède la tienne et tu choisis le modèle ; verrouillé, il impose son modèle, ses réglages et son invite, à laquelle la tienne s’ajoute si extra_prompt.'],
                'style' => ['styles' => array_map(fn ($style) => ['style' => '#' . $style->getTitle()->value,
                    'description' => $style->getDescription()->value, 'adds' => $style->getTemplate()->value], $this->styles($workspace, $user))],
                'cinema' => ['cinema' => array_map(fn ($group) => ['key' => $group['key'], 'label' => $group['label'],
                    'options' => array_map(fn ($o) => ['value' => $o['value'], 'label' => $o['label'], 'adds' => $o['prompt']], $group['options'])], StudioPrompt::groups()),
                    'note' => 'Passe tes choix dans cinema, ex. {"camera":"dolly","focal":"35","light":"golden"} : ils s’ajoutent à l’invite comme dans le Studio.'],
                // Recette 26/09 : 440 crédits pour 30 s de musique sur un spot de 20 s, puis plus rien
                // pour le plan vidéo. Le coût suit la durée et le budget se répartit avant de lancer.
                default => ['models' => $this->models($workspace, $kind === 'music' ? 'composition' : $kind),
                    // Recette 27/09 : prenant les options pour les seules valeurs permises, il demandait encore 30 s pour 20 s.
                    'note' => ($kind === 'music' ? 'Le coût suit la durée : cale-la sur celle du film, jamais plus. Une durée accepte toute valeur entre min et max, '
                        . 'les options ne sont que des repères : pour un film de 20 s, music_length_ms vaut 20000 (ou duration 20). ' : '')
                        . 'params : un réglage par ligne, clé=valeurs permises (a…b = chaque entier de a à b) ou clé (type min–max). '
                        . ($kind === 'video' ? 'images : dans l’ordre, la 1re est l’image de début, la 2e celle de fin, sauf en mode reference (images de référence, @Image1…). ' : '')
                        . 'Avant de lancer, fais le compte avec base_credits : réserve d’abord ce qu’exige la demande (plans vidéo, montage), '
                        . 'puis le reste ; si le budget ne suffit pas, simplifie plutôt que de l’épuiser avant la fin. ' . self::budgetLine($this->budget($mission), $mission)],
            };
            return ['output' => json_encode($list, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
        }

        return match ($handler) {
            self::MOUNT => $this->mount($mission, $arguments),
            self::KEEP => $this->keep($mission, $arguments),
            self::REVIEW => $this->review($mission, $arguments),
            self::RENDER => $this->render($mission, $arguments, $operationId),
            self::READ_TIMELINE => $this->readTimeline($mission, $arguments),
            self::WORK => $this->readWork($mission),
            self::CARD => $this->renderCard($mission, $arguments),
            self::TIER => $this->chooseTier($mission, $arguments),
            self::ESTIMATE => $this->estimateProduction($mission, $arguments),
            self::VOICE => $this->speak($mission, $arguments),
            self::MUSIC => $this->compose($mission, $arguments, $operationId),
            default => $this->generate($mission, $handler, $arguments),
        };
    }

    /** Ce que la génération demandée coûtera, pour la réserver dans le plafond. */
    public function estimate(array $mission, string $handler, array $arguments): float
    {
        if (in_array($handler, [self::MODELS, self::MOUNT, self::KEEP, self::RENDER, self::READ_TIMELINE, self::WORK, self::CARD, self::TIER, self::ESTIMATE], true)) { return 0.0; }
        if ($handler === self::REVIEW) { return self::REVIEW_ESTIMATE; }
        [$workspace, $user] = $this->access->identities($mission);
        if ($handler === self::VOICE) {
            $voice = $this->voice($workspace, $user, (string) ($arguments['voice_id'] ?? ''));
            return $voice ? (float) $this->calculator->calculate(mb_strlen((string) ($arguments['text'] ?? '')), $voice->getModel())->value : 0.0;
        }
        if ($handler === self::MUSIC) {
            $card = $this->card($workspace, 'composition', (string) ($arguments['model'] ?? ''));
            return $card ? (float) $this->calculator->calculate($this->music->units(new Model($card['key']), $this->params($arguments)), $card['key'])->value : 0.0;
        }
        // Le modèle et les réglages qui partiront vraiment : préréglage et choix du Studio compris.
        $kind = $handler === self::IMAGE ? 'image' : 'video';
        try { [$card, $preset, $arguments] = $this->target($mission, $workspace, $user, $kind, $arguments); }
        catch (MissionException) { return 0.0; }
        // Un lipsync ou des bruitages se paient selon la vidéo fournie : on la mesure.
        try { $seconds = self::inputSeconds($this->inputs($mission, $workspace, $user, $card, $kind, $arguments)[1]); }
        catch (MissionException) { $seconds = null; }

        return (float) $this->calculator->estimate($card['key'], params: self::presetParams($preset, $this->params($arguments)) + self::secondsParam($seconds))->value;
    }

    /** @param array<string,list<array{file:UploadedFile}>> $media La plus longue vidéo des entrées nommées, en secondes. */
    private static function inputSeconds(array $media): ?float
    {
        return \Ai\Infrastructure\Services\MediaDuration::ofInputs(array_combine(array_map(fn ($key) => 'media_' . $key, array_keys($media)), array_map(fn ($inputs) => array_column($inputs, 'file'), $media)));
    }

    private static function secondsParam(?float $seconds): array
    {
        return $seconds === null ? [] : ['input_seconds' => $seconds];
    }

    /**
     * A take as the edit editor draws it (t24): length, a strip of small frames, a waveform for a
     * sound. Computed once from the file and kept in $cacheDir: a take never changes. Free.
     *
     * @return array{id: string, kind: string, duration: ?float, frames: int, strip: ?string, peaks: ?list<float>}
     */
    public function takePreview(array $mission, string $takeId, string $cacheDir): array
    {
        [$workspace, $user] = $this->access->identities($mission);
        [$item, $file, $id] = $this->usable($mission, $workspace, $user, $takeId);
        $kind = self::editKind($item, $file) ?? throw new MissionException('media_input_unavailable', 422, 'Ce fichier ne sert pas dans un montage.');
        // A typeface has nothing to draw here: the editor loads it from the file.
        if ($kind === 'font') { return ['id' => $id, 'kind' => 'font', 'duration' => null, 'frames' => 0, 'strip' => null, 'peaks' => null]; }
        $cache = rtrim($cacheDir, '/\\') . DIRECTORY_SEPARATOR . 'take-previews' . DIRECTORY_SEPARATOR . preg_replace('/[^A-Za-z0-9-]/', '', $id) . '.json';
        if (is_file($cache) && ($known = json_decode((string) file_get_contents($cache), true)) !== null) { return $known; }
        if (!$this->preparation?->available()) { throw new MissionException('media_preview_unavailable', 503, 'Les aperçus de prises ne sont pas disponibles sur ce serveur.'); }
        // Read through the disk copy: the editor opens every take, so the first render finds them all here.
        $local = $this->local($file);
        $made = $this->preparation->takePreview((string) file_get_contents($local['path']), $local['extension'], $kind);
        $answer = ['id' => $id, 'kind' => $kind, 'duration' => $made['duration'], 'frames' => $made['frames'],
            'strip' => $made['strip'] !== null ? 'data:image/jpeg;base64,' . base64_encode($made['strip']) : null, 'peaks' => $made['peaks']];
        if ($made['strip'] !== null || $made['peaks'] !== null || $kind === 'image') {
            @mkdir(dirname($cache), 0775, true);
            @file_put_contents($cache, json_encode($answer, JSON_THROW_ON_ERROR));
        }
        return $answer;
    }

    /**
     * What a take is in an edit (t24): a film, a picture, a sound or a typeface; null for what an edit
     * cannot use (a PDF, an SVG that ffmpeg does not draw). A file the person gave is read by its name.
     */
    public static function editKind(AbstractLibraryItemEntity $item, \File\Domain\Entities\AbstractFileEntity $file): ?string
    {
        if ($item instanceof VideoEntity) { return 'video'; }
        if ($item instanceof ImageEntity) { return 'image'; }
        if (!$item instanceof \Ai\Domain\Entities\DocumentEntity) { return 'audio'; }
        return match (true) {
            in_array($file->getExtension(), self::FONT_EXTENSIONS, true) => 'font',
            in_array($file->getExtension(), ['png', 'jpg', 'jpeg', 'webp', 'gif'], true) => 'image',
            default => null,
        };
    }

    /** What a file the person gave this work is in an edit, while they may still read it (t24); null otherwise. */
    public function sourceKind(array $mission, string $id): ?string
    {
        [$workspace, $user] = $this->access->identities($mission);
        try { [$item, $file] = $this->usable($mission, $workspace, $user, $id); } catch (MissionException) { return null; }
        return self::editKind($item, $file);
    }

    /**
     * A picture or a typeface the person gave the work, served to the editor by the app itself (t24): kept
     * in private storage, a brand's font or logo has no public address.
     *
     * @return array{bytes: string, type: string}
     */
    public function takeFile(array $mission, string $takeId): array
    {
        [$workspace, $user] = $this->access->identities($mission);
        [$item, $file] = $this->usable($mission, $workspace, $user, $takeId);
        $kind = self::editKind($item, $file);
        if ($kind !== 'font' && $kind !== 'image') { throw new MissionException('media_input_unavailable', 404); }
        $bytes = (string) file_get_contents($this->local($file)['path']);
        return ['bytes' => $bytes, 'type' => $kind === 'font'
            ? 'font/' . (in_array($file->getExtension(), ['otf', 'woff', 'woff2'], true) ? $file->getExtension() : 'ttf')
            : (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes)];
    }

    /**
     * A new take made from the edit editor (t24) with the Studio's engine: the same command, model
     * card, style and Cinéma as the Studio, the work's own images as first frames. Without $launch it
     * only says what it would cost; launched, the workspace pays, as for « Make this shot again »,
     * and the take belongs to the work, so the edit can use it at once.
     *
     * @param array{kind?: string, model?: string, prompt?: string, params?: array, style?: string, cinema?: array, negative_prompt?: string, frames?: list<string>, images?: list<string>, replaces?: string} $brief
     * @return array{estimate: float, model: string, take_id?: string, kind: string}
     */
    public function generation(array $mission, array $brief, bool $launch): array
    {
        if (($brief['kind'] ?? '') === 'music') { return $this->music($mission, $brief, $launch); }
        $kind = ($brief['kind'] ?? 'video') === 'image' ? 'image' : 'video';
        $ids = fn (mixed $list) => array_values(array_slice(array_filter(array_map('strval', is_array($list) ? $list : []), fn ($id) => preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $id)), 0, 8));
        $arguments = ['model' => (string) ($brief['model'] ?? ''), 'prompt' => mb_substr(trim((string) ($brief['prompt'] ?? '')), 0, 4000),
            'params' => array_diff_key(is_array($brief['params'] ?? null) ? $brief['params'] : [], array_flip(self::RESERVED_PARAMS)),
            'style' => mb_substr((string) ($brief['style'] ?? ''), 0, 120), 'cinema' => is_array($brief['cinema'] ?? null) ? $brief['cinema'] : [],
            'negative_prompt' => mb_substr(trim((string) ($brief['negative_prompt'] ?? '')), 0, 2000),
            ($kind === 'video' ? 'frames' : 'images') => $ids($brief[$kind === 'video' ? 'frames' : 'images'] ?? []),
            'title' => mb_substr(trim((string) ($brief['prompt'] ?? '')) ?: ($kind === 'video' ? 'Nouveau plan' : 'Nouvelle image'), 0, 100),
            'brief_override' => self::PERSON_CHOICE];
        $this->studio($mission, $kind);
        if ($arguments['model'] === '') { throw new MissionException('media_model_required', 422, 'Choisissez un modèle.'); }
        $mission = $this->adopt($mission, $arguments[$kind === 'video' ? 'frames' : 'images']);
        $handler = $kind === 'image' ? self::IMAGE : self::VIDEO;
        $estimate = $this->personEstimate($mission, $handler, $kind, $arguments);
        $answer = ['estimate' => round($estimate, 2), 'model' => $this->modelName($arguments['model']) ?? $arguments['model'], 'kind' => $kind];
        if (!$launch) { return $answer; }
        $output = json_decode($this->generate($mission, $handler, $arguments, true)['output'], true);
        // Listed with the shots made again, so the editor shows it while it renders.
        $this->store->create('regeneration', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':' . $output['take_id'],
            ['take_id' => $output['take_id'], 'replaces' => isset($brief['replaces']) ? (string) $brief['replaces'] : null, 'kind' => $kind], $mission['id'], 'done');
        return $answer + ['take_id' => $output['take_id']];
    }

    /**
     * A file the person brings to the edit (t24): a sound -- a voice recorded in the browser, a music, a
     * video's sound -- kept as an MP3 take, a typeface kept privately, or a picture (a logo). It belongs to
     * the work like its other takes, and the editor lists it.
     *
     * @return array{0: AbstractLibraryItemEntity, 1: string} the take and what it is in the edit
     */
    public function import(array $mission, \Psr\Http\Message\UploadedFileInterface $upload, string $kind, bool $voice = false): array
    {
        if (!$this->artifacts) { throw new MissionException('timeline_import_unavailable', 503, 'L’import n’est pas disponible sur ce serveur.'); }
        if ($upload->getError() !== UPLOAD_ERR_OK || ($upload->getSize() ?? 0) < 1 || $upload->getSize() > 100 * 1024 * 1024) {
            throw new MissionException('timeline_import_invalid', 422, 'Ce fichier est vide ou trop lourd (100 Mo au plus).');
        }
        $name = mb_substr(basename(str_replace('\\', '/', (string) $upload->getClientFilename())) ?: 'import', 0, 120);
        $stream = $upload->getStream();
        $stream->rewind();
        $bytes = $stream->getContents();
        $kind = in_array($kind, ['font', 'image'], true) ? $kind : 'audio';
        $take = match ($kind) {
            'font' => $this->artifacts->font($mission, $name, $bytes),
            // A picture the server can draw: SVG and anything else are refused by take() itself.
            'image' => str_starts_with((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes), 'image/') ? $this->artifacts->take($mission, $name, $bytes) : null,
            default => ($sound = $this->preparation?->toMp3($bytes, strtolower(pathinfo($name, PATHINFO_EXTENSION)) ?: 'bin')) !== null
                ? $this->artifacts->take($mission, (pathinfo($name, PATHINFO_FILENAME) ?: 'son') . '.mp3', $sound) : null,
        };
        if ($take === null) {
            throw new MissionException('timeline_import_invalid', 422, $kind === 'image' ? 'Cette image ne peut pas servir dans un montage (PNG, JPEG, WebP ou GIF).' : 'Aucun son n’a pu être lu dans ce fichier.');
        }
        // A voice recorded at the microphone stays a voice: heard over the music, written into subtitles.
        $this->store->create('timeline_import', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':' . $take->getId(),
            ['take_id' => (string) $take->getId(), 'kind' => $kind, 'voice' => $kind === 'audio' && $voice], $mission['id'], 'done');
        return [$take, $kind];
    }

    /**
     * Pictures the person picked from their library in the Studio's box (t24): given to the work as sources,
     * when they may read them, so the generation can use them like the work's own takes. Others are left to
     * the inputs' own check, which says which one cannot be used.
     */
    private function adopt(array $mission, array $ids): array
    {
        [$workspace, $user] = $this->access->identities($mission);
        foreach ($ids as $id) {
            try { $this->usable($mission, $workspace, $user, $id); continue; } catch (MissionException) {}
            $source = ['type' => 'library_item', 'id' => $id];
            try { $this->access->sources([$source], $workspace, $user); } catch (MissionException) { continue; }
            $mission = $this->store->transaction(function () use ($mission, $source) {
                $fresh = $this->store->get($mission['id']);
                $fresh['payload']['sources'] = [...($fresh['payload']['sources'] ?? []), $source];
                return $this->store->save($fresh);
            });
        }
        return $mission;
    }

    /** What the Music studio sends along with a prompt (CompositionsApi's own list). */
    private const MUSIC_PARAMS = ['tags', 'instrumental', 'duration', 'music_length_ms', 'style', 'negative_prompt', 'seed', 'output_format',
        'force_instrumental', 'respect_sections_durations', 'duration_seconds', 'prompt_influence', 'loop'];

    /**
     * A music made from the edit editor (t24) with the Music studio's engine: the same command, model and
     * settings as the Studio, priced first, then paid by the workspace and kept as a take of the work. Like
     * the Studio, the request waits for the track (a minute or so).
     *
     * @return array{estimate: float, model: string, kind: string, take_id?: string}
     */
    private function music(array $mission, array $brief, bool $launch): array
    {
        [$workspace, $user] = $this->access->identities($mission);
        $this->studio($mission, 'composition');
        $card = $this->card($workspace, 'composition', (string) ($brief['model'] ?? ''));
        if ($card === null) { throw new MissionException('media_model_not_available', 422, 'Ce modèle n’est pas disponible dans votre espace : choisissez-en un autre.'); }
        $prompt = mb_substr(trim((string) ($brief['prompt'] ?? '')), 0, 4000);
        if ($prompt === '') { throw new MissionException('media_prompt_required', 422, 'Décrivez la musique voulue.'); }
        $params = ['prompt' => $prompt] + array_intersect_key(is_array($brief['params'] ?? null) ? $brief['params'] : [], array_flip(self::MUSIC_PARAMS));
        $answer = ['estimate' => round((float) $this->calculator->calculate($this->music->units(new Model($card['key']), $params), $card['key'])->value, 2),
            'model' => $this->modelName($card['key']) ?? $card['key'], 'kind' => 'music'];
        if (!$launch) { return $answer; }
        @set_time_limit(420);
        $command = new \Ai\Application\Commands\GenerateCompositionCommand($workspace, $user, $card['key']);
        foreach ($params as $key => $value) { $command->param($key, $value); }
        try { $made = $this->dispatcher->dispatch($command); }
        catch (\Ai\Domain\Exceptions\InsufficientCreditsException) { throw new MissionException('insufficient_credits', 402, 'Votre espace n’a pas assez de crédits pour cette musique.'); }
        catch (\Ai\Domain\Exceptions\ModelNotAccessibleException) { throw new MissionException('media_model_not_available', 422, 'Ce modèle n’est pas disponible dans votre espace : choisissez-en un autre.'); }
        catch (ApiException $error) { throw new MissionException('media_generation_failed', 422, 'La musique n’a pas pu être faite : ' . mb_substr($error->getMessage(), 0, 200)); }
        $ids = [];
        foreach (is_iterable($made) ? $made : [$made] as $track) {
            if (!$track instanceof AbstractLibraryItemEntity) { continue; }
            // A take of the work, listed in the editor like the shots made there.
            $track->addMeta('agent_mission_id', $mission['id']);
            $ids[] = (string) $track->getId();
        }
        $this->em->flush();
        foreach ($ids as $id) {
            $this->store->create('regeneration', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':' . $id, ['take_id' => $id, 'replaces' => null, 'kind' => 'music'], $mission['id'], 'done');
        }
        if ($ids === []) { throw new MissionException('media_generation_failed', 422, 'La musique n’a pas pu être faite.'); }
        return $answer + ['take_id' => $ids[0]];
    }

    /**
     * A shot of an edit made again (t16 lot 3, 29/09): same model and same first frames as
     * the take, with the prompt the person corrected and the length the edit needs. Without
     * $launch it only says what it would cost; launched, the workspace pays, as in the Studio,
     * and the new take belongs to the work, so the edit can use it.
     *
     * @return array{estimate: float, prompt: string, duration: ?string, model: string, take_id?: string}
     */
    public function regeneration(array $mission, string $takeId, ?string $prompt, ?float $seconds, bool $launch, bool $detour = false): array
    {
        [$workspace, $user] = $this->access->identities($mission);
        $this->studio($mission, 'video');
        [$item] = $this->usable($mission, $workspace, $user, $takeId);
        if ($detour) { return $this->detour($mission, $item, $takeId, $launch); }
        if (!$item instanceof VideoEntity || $item->getMeta('agent_output') !== null) {
            throw new MissionException('media_regeneration_video_only', 422, 'Seul un plan vidéo généré se régénère ici.');
        }
        $asked = json_decode((string) json_encode($item->getRequestParams()), true) ?: [];
        $model = (string) $item->getModel()->value;
        $prompt = trim((string) ($prompt ?? '')) ?: (string) ($asked['prompt'] ?? '');
        $params = array_diff_key($asked, array_flip([...self::RESERVED_PARAMS, 'negative_prompt']));
        // The shortest length the model offers that covers what the edit needs.
        $card = $this->card($workspace, 'video', $model);
        if ($card === null) { throw new MissionException('media_model_not_available', 422, function_exists('__') ? __('This shot’s model is no longer available: make it again from the Video Studio.') : 'media_model_not_available'); }
        if ($seconds !== null) {
            foreach ($card['config']['params'] ?? [] as $param) {
                if (($param['key'] ?? '') !== 'duration') { continue; }
                $options = array_map(fn ($option) => (string) ($option['value'] ?? $option), $param['options'] ?? []);
                $fits = array_filter($options, fn ($value) => (float) $value >= $seconds - 0.05);
                usort($fits, fn ($a, $b) => (float) $a <=> (float) $b);
                $params['duration'] = $fits[0] ?? ($options !== [] ? max($options) : (string) ceil($seconds));
            }
        }
        $arguments = ['model' => $model, 'prompt' => $prompt, 'frames' => array_values((array) ($asked['frame_library_item_ids'] ?? [])),
            'params' => $params, 'title' => mb_substr('Nouvelle prise · ' . ($item->getTitle()?->value ?? 'plan'), 0, 100),
            // The take's own model, even when the work began with another in the Studio (t24).
            'brief_override' => self::PERSON_CHOICE];
        if (($asked['negative_prompt'] ?? '') !== '') { $arguments['negative_prompt'] = (string) $asked['negative_prompt']; }
        $estimate = $this->personEstimate($mission, self::VIDEO, 'video', $arguments);
        $answer = ['estimate' => round($estimate, 2), 'prompt' => $prompt, 'duration' => isset($params['duration']) ? (string) $params['duration'] : null,
            'model' => $this->modelName($model) ?? $model];
        if (!$launch) { return $answer; }
        $output = json_decode($this->generate($mission, self::VIDEO, $arguments, true)['output'], true);
        $this->store->create('regeneration', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':' . $output['take_id'],
            ['take_id' => $output['take_id'], 'replaces' => $takeId], $mission['id'], 'done');
        return $answer + ['take_id' => $output['take_id']];
    }

    /**
     * A version of the edit delivered in 4K (t18): its film enlarged once, at the end, never shot by shot, so
     * the longest side reaches 3840 px. Proteus (Topaz's precision model) rather than a generative one, which
     * would redraw the titles and the logo. Priced first, paid by the workspace like a shot made again.
     */
    public function upscaleFilm(array $mission, array $version, bool $launch): array
    {
        $this->studio($mission, 'video');
        // A montage not rendered yet (t27) has no film to bring to 4K.
        if (empty($version['payload']['take_id'])) { throw new MissionException('timeline_not_rendered', 422, __('Render this version first, then deliver it in 4K.')); }
        $done = $this->store->byKey('film_upscale', $mission['workspace_id'], $version['id']);
        // A 4K that failed can be asked again (t24): the menu offered it, the estimate never came.
        if ($done !== null && ($this->upscaleState($mission, $version)['status'] ?? null) !== 'failed') { return ['take_id' => $done['payload']['take_id'], 'size' => $done['payload']['size']]; }
        ['width' => $width, 'height' => $height] = ($version['payload']['timeline']['format'] ?? []) + ['width' => 1920, 'height' => 1080];
        $factor = round(max(1.0, min(4.0, 3840 / max(1, $width, $height))), 2);
        // Even sizes, as a video needs them (a square film gave 3845 × 3845).
        $size = [(int) round($width * $factor / 2) * 2, (int) round($height * $factor / 2) * 2];
        $arguments = ['model' => self::UPSCALER, 'prompt' => 'upscale', 'media' => ['video' => [(string) $version['payload']['take_id']]],
            'params' => ['topaz_model' => 'Proteus', 'upscale_factor' => $factor, 'H264_output' => true],
            'title' => mb_substr('4K · ' . $version['payload']['name'] . ' · version ' . $version['payload']['revision'], 0, 100), 'brief_override' => self::PERSON_CHOICE];
        $answer = ['size' => $size, 'model' => $this->modelName(self::UPSCALER) ?? self::UPSCALER];
        try { $answer['estimate'] = round($this->personEstimate($mission, self::VIDEO, 'video', $arguments), 2); }
        // Asked only for its price, a 4K that cannot be made says why in the modal instead of failing it.
        catch (MissionException $error) { if ($launch) { throw $error; } return $answer + ['estimate' => null, 'error' => $error->detail]; }
        if (!$launch) { return $answer; }
        $output = json_decode($this->generate($mission, self::VIDEO, $arguments, true)['output'], true);
        $record = ['timeline_id' => $version['id'], 'take_id' => $output['take_id'], 'size' => $size];
        if ($done !== null) { $this->store->save(['payload' => $record] + $done); }
        else { $this->store->create('film_upscale', $mission['workspace_id'], $mission['owner_id'], $version['id'], $record, $mission['id'], 'done'); }
        return $answer + ['take_id' => $output['take_id']];
    }

    /** The reason a generation asked by the person in the editor (not the Agent) sets the work's Studio brief aside. */
    private const PERSON_CHOICE = 'Demandé par la personne dans l’éditeur de montage.';

    /**
     * What a generation the person asks for will cost, or why it cannot be made (t24). estimate()
     * answers 0 when the model or an input is refused, which the editor showed as « ≈ 0 credits »
     * with the launch button on; here the refusal is said, in the person's words.
     */
    private function personEstimate(array $mission, string $handler, string $kind, array $arguments): float
    {
        [$workspace, $user] = $this->access->identities($mission);
        try {
            [$card, , $resolved] = $this->target($mission, $workspace, $user, $kind, $arguments);
            $this->inputs($mission, $workspace, $user, $card, $kind, $resolved);
        } catch (MissionException $error) {
            throw new MissionException($error->reason, $error->httpStatus, match ($error->reason) {
                'media_model_not_available' => 'Ce modèle n’est pas disponible dans votre espace : choisissez-en un autre.',
                'media_input_unavailable' => 'Une image ou une prise choisie n’est plus disponible dans ce travail.',
                default => $error->detail ?: $error->reason,
            });
        }
        return $this->estimate($mission, $handler, $arguments);
    }

    /** A take the editor waits for, brought up to date with its provider when it still runs (t24). */
    public function refreshTake(AbstractLibraryItemEntity $item): AbstractLibraryItemEntity
    {
        return self::pending($item) ? $this->fal->sync($item) : $item;
    }

    /** Where the 4K film of a version stands: none, in progress, ready with its address, or failed. */
    public function upscaleState(array $mission, array $version): ?array
    {
        $done = $this->store->byKey('film_upscale', $mission['workspace_id'], $version['id']);
        if ($done === null) { return null; }
        $item = $this->em->find(AbstractLibraryItemEntity::class, $done['payload']['take_id']);
        if ($item instanceof AbstractLibraryItemEntity && self::pending($item)) { $item = $this->fal->sync($item); }
        $file = $item && method_exists($item, 'getOutputFile') ? $item->getOutputFile() : null;
        return ['take_id' => $done['payload']['take_id'], 'size' => $done['payload']['size'],
            'status' => !$item || $item->getState() === \Ai\Domain\ValueObjects\State::FAILED ? 'failed' : ($item->getState()->isSuccess() && $file ? 'ready' : 'pending'),
            'url' => $item && $item->getState()->isSuccess() && $file ? $file->getUrl()->value : null];
    }

    /**
     * A shot detoured by AI (t16): the subject kept on plain green, same length and timing, so the edit's
     * chroma key puts it on any background. Priced and paid like a shot made again.
     */
    private function detour(array $mission, AbstractLibraryItemEntity $item, string $takeId, bool $launch): array
    {
        if (!$item instanceof VideoEntity) { throw new MissionException('media_detour_video_only', 422, 'Seul un plan vidéo se détoure.'); }
        $arguments = ['model' => self::MATTING, 'media' => ['video' => [$takeId]], 'params' => [],
            'title' => mb_substr('Détouré · ' . ($item->getTitle()?->value ?? 'plan'), 0, 100), 'brief_override' => self::PERSON_CHOICE];
        $answer = ['estimate' => round($this->personEstimate($mission, self::VIDEO, 'video', $arguments), 2), 'prompt' => '', 'duration' => null,
            'model' => $this->modelName(self::MATTING) ?? self::MATTING, 'detour' => true];
        if (!$launch) { return $answer; }
        $output = json_decode($this->generate($mission, self::VIDEO, $arguments, true)['output'], true);
        $this->store->create('regeneration', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':' . $output['take_id'],
            ['take_id' => $output['take_id'], 'replaces' => $takeId, 'detour' => true], $mission['id'], 'done');
        return $answer + ['take_id' => $output['take_id']];
    }

    /**
     * A quick look at the edit being retouched (t16): 640 px, fast encoding, nothing saved and
     * no version made. Free, like a render.
     */
    public function preview(array $mission, mixed $input): string
    {
        if (!$this->renderer?->available() || !$this->preparation) { throw new MissionException('media_render_unavailable', 503, 'Le rendu n’est pas disponible sur ce serveur.'); }
        try { $timeline = \Ai\Application\Editing\Timeline::normalize($input); }
        catch (\InvalidArgumentException $error) { throw new MissionException('media_timeline_invalid', 422, $error->getMessage()); }
        $dir = $this->removal()->temporaryDirectory() . DIRECTORY_SEPARATOR . 'timeline-preview-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        try {
            try { return $this->renderer->render($timeline, $this->timelineMedia($mission, $timeline, $dir), $dir, 90, true)['bytes']; }
            catch (\RuntimeException $error) { throw new MissionException('media_render_failed', 422, 'L’aperçu a échoué : ' . mb_substr($error->getMessage(), 0, 300)); }
        } finally {
            $this->removal()->removeDirectory($dir, FileRemovalPurpose::TEMPORARY);
        }
    }

    /**
     * Subtitles from what is said in an edit (t16 lot 3, t24): the voice tracks -- voice-overs, and any
     * sound the person marked as a voice -- and the shots whose own sound is heard (someone speaking in
     * the scene). Each is transcribed with its words' times (Scribe v2 once enabled, else whisper-1; paid by the workspace), its words
     * placed where it plays in the film, then cut into phrases or single words. Music is left out.
     *
     * @return array{cues: list<array{text: string, start: float, end: float}>, credits: float}
     */
    public function subtitles(array $mission, mixed $input, string $mode): array
    {
        if (!$this->transcriber) { throw new MissionException('subtitles_unavailable', 503, 'La transcription n’est pas disponible sur ce serveur.'); }
        $this->studio($mission, 'transcription');
        try { $timeline = \Ai\Application\Editing\Timeline::normalize($input); }
        catch (\InvalidArgumentException $error) { throw new MissionException('media_timeline_invalid', 422, $error->getMessage()); }
        [$workspace, $user] = $this->access->identities($mission);
        $words = [];
        $credits = 0.0;
        $spoken = 0;
        // What a file says, word by word, from its start; $reference spells it when the text is known.
        $hear = function (string $bytes, string $name, string $prompt, string $reference) use ($workspace, $user, &$credits): array {
            $stream = new Stream('php://temp', 'w+b');
            $stream->write($bytes);
            $stream->rewind();
            $stored = $this->transcriber->transcribe(new UploadedFile($stream, strlen($bytes), UPLOAD_ERR_OK, $name, (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes)),
                $workspace, $this->transcriber->modelFor(\Ai\Application\Services\AudioTranscriptionService::WORD_MODELS), 'subtitles', 'transcriptions', \Ramsey\Uuid\Uuid::uuid7()->toString(), $user, ['words' => true, 'prompt' => mb_substr($prompt, 0, 600)]);
            try {
                $credits += (float) $stored->cost->value;
                return \Ai\Application\Editing\Subtitles::align(array_map(fn ($w) => ['text' => $w['word'], 'start' => $w['start'], 'end' => $w['end']], $stored->transcription->words),
                    $reference ?: $stored->transcription->text);
            } finally { $stored->discard(); }
        };
        foreach ($timeline['audio'] as $track) {
            [$item, $file] = $this->usable($mission, $workspace, $user, $track['take']);
            if (($track['role'] ?? ($item instanceof SpeechEntity ? 'voice' : 'music')) !== 'voice') { continue; }
            $spoken++;
            $local = $this->local($file);
            // A voice-over was made from a known text: it spells what the model hears (the brand's name first).
            $text = $item instanceof SpeechEntity ? (string) $item->getContent()->value : '';
            foreach ($hear((string) file_get_contents($local['path']), 'voice.' . $local['extension'], $text, \Ai\Infrastructure\Services\ElevenLabs\SpeechService::withoutTags($text)) as $word) {
                if ($word['start'] < $track['in'] || ($track['out'] !== null && $word['start'] >= $track['out'])) { continue; }
                $end = $track['out'] !== null ? min($word['end'], $track['out']) : $word['end'];
                $words[] = ['text' => $word['text'], 'start' => $track['start'] + $word['start'] - $track['in'], 'end' => $track['start'] + $end - $track['in']];
            }
        }
        // The shots heard in the film (t24), placed like their picture: the renderer's cuts and joins.
        if ($this->preparation && array_filter($timeline['clips'], fn ($clip) => $clip['volume'] > 0 && $clip['speed_end'] === null) !== []) {
            $spans = $durations = $locals = [];
            foreach ($timeline['clips'] as $i => $clip) {
                [$item, $file] = $this->usable($mission, $workspace, $user, $clip['take']);
                $locals[$i] = [$item, $this->local($file)];
                $end = $clip['out'] ?? $locals[$i][1]['duration'];
                if ($end !== null && $locals[$i][1]['duration'] !== null) { $end = min($end, $locals[$i][1]['duration']); }
                $spans[$i] = max(0.04, (float) ($end ?? $clip['in'] + 0.04) - $clip['in']);
                $durations[$i] = \Ai\Application\Editing\Timeline::clipLength($clip, $spans[$i]);
            }
            $joins = \Ai\Application\Editing\Timeline::joins($timeline['clips'], $durations);
            $at = 0.0;
            foreach ($timeline['clips'] as $i => $clip) {
                $start = $at - $joins[$i];
                $at = $start + $durations[$i];
                [$item, $local] = $locals[$i];
                if ($clip['volume'] <= 0 || $clip['speed_end'] !== null || $local['kind'] !== 'video') { continue; }
                // The part of the take the shot uses, sound only; nothing when the take is silent.
                $sound = $this->preparation->clip((string) file_get_contents($local['path']), $local['extension'], $clip['in'], $spans[$i]);
                if ($sound === null) { continue; }
                $spoken++;
                $asked = $item instanceof VideoEntity ? (json_decode((string) json_encode($item->getRequestParams()), true) ?: []) : [];
                foreach ($hear($sound, 'shot.webm', (string) ($asked['prompt'] ?? ''), '') as $word) {
                    if ($word['start'] >= $spans[$i]) { continue; }
                    $words[] = ['text' => $word['text'], 'start' => $start + $word['start'] / $clip['speed'], 'end' => $start + min($word['end'], $spans[$i]) / $clip['speed']];
                }
            }
        }
        if ($spoken === 0) { throw new MissionException('subtitles_no_voice', 422, 'Rien n’est dit dans ce montage : ajoutez une voix off, ou faites entendre le son d’un plan où l’on parle.'); }
        usort($words, fn ($a, $b) => $a['start'] <=> $b['start']);

        return ['cues' => \Ai\Application\Editing\Subtitles::cues($words, in_array($mode, \Ai\Application\Editing\Subtitles::MODES, true) ? $mode : 'lines'), 'credits' => round($credits, 2)];
    }

    private function generate(array $mission, string $handler, array $arguments, bool $personPays = false): array
    {
        [$workspace, $user] = $this->access->identities($mission);
        $kind = $handler === self::IMAGE ? 'image' : 'video';
        [$card, $preset, $arguments] = $this->target($mission, $workspace, $user, $kind, $arguments);
        $prompt = trim((string) ($arguments['prompt'] ?? ''));
        $prompted = ($card['config']['prompt'] ?? true) !== false;
        if ($prompt === '' && $prompted && $preset === null) { throw new MissionException('media_prompt_required', 422, 'Décris ce qu’il faut générer dans prompt.'); }
        [$images, $media] = $this->inputs($mission, $workspace, $user, $card, $kind, $arguments);

        $params = self::presetParams($preset, $this->params($arguments));
        $estimate = (float) $this->calculator->estimate($card['key'], params: $params + self::secondsParam(self::inputSeconds($media)))->value;
        $cmd = $kind === 'video' ? new GenerateVideoCommand($workspace, $user, $card['key']) : new GenerateImageCommand($workspace, $user, $card['key']);
        foreach ($params as $key => $value) { $cmd->param($key, $value); }
        // g02: faces the Agent generated itself are characters, not real people; a file the person
        // gave may show a real one, whose consent only the Studio collects.
        $cmd->syntheticFaces = array_filter([...$images, ...array_merge([], ...array_values($media))], fn ($input) => !$input['own']) === [];
        // Un préréglage ouvert préremplit l'invite dans le Studio : la sienne précède celle de l'Agent.
        $base = $preset && !$preset->isLocked() ? trim($preset->getTemplate()->value . "\n\n" . $prompt) : $prompt;
        // Style puis Cinéma, ajoutés à l'invite comme le fait le Studio dans le navigateur.
        $style = $this->style($workspace, $user, (string) ($arguments['style'] ?? ''));
        $cinema = is_array($arguments['cinema'] ?? null) ? $arguments['cinema'] : [];
        if ($prompted && $base !== '') { $cmd->param('prompt', StudioPrompt::cinematic(StudioPrompt::styled($base, $style?->getTemplate()->value), $cinema) ?? $base); }
        $negative = trim((string) ($arguments['negative_prompt'] ?? ''));
        if ($negative !== '' && ($card['config']['negative_prompt'] ?? false)) { $cmd->param('negative_prompt', $negative); }
        // Un titre donné évite d'en faire écrire un par un modèle, à chaque prise.
        $cmd->title(mb_substr(trim((string) ($arguments['title'] ?? '')) ?: ($prompt ?: ($preset?->getTitle()->value ?? $card['name'] ?? $card['key'])), 0, 100));
        // Comme le Studio : images d'entrée dans l'ordre (frame ou image), entrées nommées en media_<clé>.
        foreach ($images as $input) { $kind === 'video' ? $cmd->frame($input['file']) : $cmd->image($input['file']); }
        $library = array_values(array_filter(array_map(fn ($input) => $input['library'], $images)));
        if ($kind === 'video' && $library !== []) { $cmd->param('frame_library_item_ids', $library); }
        foreach ($media as $key => $inputs) { $cmd->param('media_' . $key, array_column($inputs, 'file')); }
        if ($preset) {
            // Le chemin du Studio (VideoApi, ImagesApi) : verrouillé, le serveur compose invite, modèle et réglages.
            try { ['model' => $model, 'params' => $cmd->params, 'recorded' => $cmd->recordedParams] = (new PresetRequestComposer())->compose($preset, $cmd->params, $card['key']); }
            catch (InputRequirementException $e) { throw new MissionException('media_preset_inputs', 422, 'Ce préréglage : ' . $e->describe()); }
            $cmd->preset = $preset;
            $cmd->model = new Model($model);
        }

        /** @var AbstractLibraryItemEntity $take */
        // The Agent's takes are paid from the work's budget; a shot the person asks again, by the workspace.
        $take = $personPays ? $this->dispatcher->dispatch($cmd) : $this->billing->paidElsewhere(fn () => $this->dispatcher->dispatch($cmd));
        $take->addMeta('agent_mission_id', $mission['id']);
        if (!$personPays) { $take->addMeta('paid_by_mission', $mission['id']); }
        if ($style) { $take->addMeta('studio_style', '#' . $style->getTitle()->value); }
        if ($cinema !== []) { $take->addMeta('studio_cinema', $cinema); }
        if (trim((string) ($arguments['brief_override'] ?? '')) !== '') { $take->addMeta('studio_brief_override', mb_substr(trim((string) $arguments['brief_override']), 0, 300)); }
        // Rien n'a été réservé sur l'espace : rien à y libérer, ni au retour ni au nettoyage.
        if (!$personPays) { $take->addMeta('reserved_credit', 0); }
        $this->em->flush();

        return ['output' => json_encode([
            'take_id' => (string) $take->getId(), 'kind' => $kind, 'model' => $card['key'], 'status' => 'queued',
            'estimated_credits' => round($estimate, 2), 'budget' => $this->budget($mission),
            'note' => 'Génération lancée : son résultat arrivera dans un prochain message. Lance les autres prises dont tu as besoin, puis termine ton tour.',
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => $estimate];
    }

    /** Une voix off : la synthèse est rapide et synchrone, la prise est prête aussitôt. */
    private function speak(array $mission, array $arguments): array
    {
        [$workspace, $user] = $this->access->identities($mission);
        $voice = $this->voice($workspace, $user, (string) ($arguments['voice_id'] ?? ''));
        if ($voice === null) {
            throw new MissionException('media_voice_not_available', 422, 'Cette voix n’est pas disponible : choisis-en une dans la liste (list_media_models, kind voice).');
        }
        $text = trim((string) ($arguments['text'] ?? ''));
        if ($text === '') { throw new MissionException('media_text_required', 422, 'Donne dans text le texte à dire.'); }

        $cmd = new GenerateSpeechCommand($workspace, $user, $voice);
        // A performed read (t17): only ElevenLabs voices play [emotion] tags (Eleven v3); elsewhere the tags are taken out.
        $acting = ($arguments['acting'] ?? false) === true && $voice->getProvider()->value === 'elevenlabs';
        if ($acting) { $cmd->param('acting', true); }
        else { $text = \Ai\Infrastructure\Services\ElevenLabs\SpeechService::withoutTags($text); }
        $cmd->param('prompt', $text);
        $cmd->title(mb_substr(trim((string) ($arguments['title'] ?? '')) ?: $text, 0, 100));
        /** @var SpeechEntity $take */
        $take = $this->billing->paidElsewhere(fn () => $this->dispatcher->dispatch($cmd));
        $this->claim($take, $mission);
        $cost = round((float) ($take->getCost()->value ?? 0), 6);

        return ['output' => json_encode(['take_id' => (string) $take->getId(), 'kind' => 'audio', 'status' => 'ready', 'credits' => round($cost, 2),
            'budget' => $this->budget($mission, $cost)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => $cost];
    }

    /**
     * Une musique : fal la compose en une à plusieurs minutes. L'envoi rend la main,
     * le veilleur la relève (media_job) et la range dans la Bibliothèque.
     */
    private function compose(array $mission, array $arguments, string $operationId): array
    {
        [$workspace] = $this->access->identities($mission);
        $card = $this->card($workspace, 'composition', (string) ($arguments['model'] ?? ''));
        if ($card === null) {
            throw new MissionException('media_model_not_available', 422, 'Ce modèle n’est pas disponible : choisis-en un dans la liste (list_media_models, kind music).');
        }
        $prompt = trim((string) ($arguments['prompt'] ?? ''));
        if ($prompt === '') { throw new MissionException('media_prompt_required', 422, 'Décris la musique voulue dans prompt.'); }
        $params = ['prompt' => $prompt] + $this->params($arguments);
        // A music written to the locked cut (t17): its sections at the edit's times, in the model's own plan.
        if (isset($arguments['sections'])) {
            if (!in_array('composition_plan', array_column($card['config']['json_params'] ?? [], 'key'), true)) {
                throw new MissionException('media_music_sections_unsupported', 422, 'Ce modèle ne prend pas de sections : choisis ElevenLabs Musique dans la liste.');
            }
            try { $plan = self::compositionPlan((string) $card['key'], $prompt, $arguments['sections']); }
            catch (\InvalidArgumentException $error) { throw new MissionException('media_music_sections_invalid', 422, $error->getMessage()); }
            unset($params['prompt'], $params['music_length_ms'], $params['instrumental'], $params['duration']);
            $params['composition_plan'] = $plan;
            if (!str_contains((string) $card['key'], '/v2')) { $params['respect_sections_durations'] = true; }
        }
        $estimate = (float) $this->calculator->calculate($this->music->units(new Model($card['key']), $params), $card['key'])->value;

        $queued = $this->music->submit(new Model($card['key']), $params);
        $job = $this->store->create('media_job', $mission['workspace_id'], $mission['owner_id'], 'music:' . ($operationId ?: bin2hex(random_bytes(8))),
            ['model' => $card['key'], 'params' => $params, 'queued' => $queued], $mission['id'], 'pending');

        return ['output' => json_encode([
            'take_id' => $job['id'], 'kind' => 'audio', 'model' => $card['key'], 'status' => 'queued', 'estimated_credits' => round($estimate, 2),
            'budget' => $this->budget($mission),
            'note' => 'Musique lancée : son résultat arrivera dans un prochain message, avec l’identifiant de la piste.',
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => $estimate];
    }

    /**
     * Sections given as {name, seconds, styles, avoid, lyrics}, in the plan ElevenLabs expects: sections for its first
     * music model, chunks for v2 and later. The general prompt is the style of the whole piece. No lyrics: instrumental.
     */
    public static function compositionPlan(string $model, string $prompt, mixed $sections): array
    {
        if (!is_array($sections) || !array_is_list($sections) || $sections === [] || count($sections) > 30) { throw new \InvalidArgumentException('sections : une liste de 1 à 30 sections.'); }
        $list = fn (mixed $v) => array_values(array_filter(array_map(fn ($s) => mb_substr(trim((string) $s), 0, 120), is_array($v) ? $v : (is_string($v) && trim($v) !== '' ? [$v] : [])), fn ($s) => $s !== ''));
        $total = 0; $out = [];
        foreach ($sections as $n => $section) {
            if (!is_array($section)) { throw new \InvalidArgumentException("sections[$n] : un objet."); }
            $ms = (int) round(1000 * (float) ($section['seconds'] ?? 0));
            if ($ms < 3000 || $ms > 120000) { throw new \InvalidArgumentException("sections[$n].seconds : de 3 à 120 secondes."); }
            $total += $ms;
            $name = mb_substr(trim((string) ($section['name'] ?? 'Section ' . ($n + 1))), 0, 100) ?: 'Section ' . ($n + 1);
            $lines = array_slice(array_values(array_filter(array_map(fn ($l) => mb_substr(trim($l), 0, 200), preg_split('/\R/u', (string) ($section['lyrics'] ?? ''))), fn ($l) => $l !== '')), 0, 30);
            $out[] = ['name' => $name, 'ms' => $ms, 'styles' => $list($section['styles'] ?? []), 'avoid' => $list($section['avoid'] ?? []), 'lines' => $lines];
        }
        if ($total > 600000) { throw new \InvalidArgumentException('sections : 10 minutes au plus en tout.'); }
        $style = mb_substr($prompt, 0, 300);
        if (str_contains($model, '/v2')) {
            return ['chunks' => array_map(fn ($s) => ['text' => '[' . $s['name'] . ']' . ($s['lines'] ? "\n" . implode("\n", $s['lines']) : ''), 'duration_ms' => $s['ms'],
                'positive_styles' => [$style, ...$s['styles']], 'negative_styles' => $s['avoid']], $out)];
        }
        return ['positive_global_styles' => [$style], 'negative_global_styles' => [],
            'sections' => array_map(fn ($s) => ['section_name' => $s['name'], 'positive_local_styles' => $s['styles'], 'negative_local_styles' => $s['avoid'],
                'duration_ms' => $s['ms'], 'lines' => $s['lines']], $out)];
    }

    /**
     * Relève une musique en cours : la piste rangée, un message d'échec, ou null
     * tant que fal compose. Une coupure réseau n'est pas un échec : on réessaie.
     */
    private function collectMusic(array $mission, string $jobId): AbstractLibraryItemEntity|string|null
    {
        $job = $this->store->get($jobId, $mission['workspace_id']);
        if (isset($job['payload']['library_item_id'])) {
            return $this->em->find(AbstractLibraryItemEntity::class, $job['payload']['library_item_id']);
        }
        $model = new Model((string) $job['payload']['model']);
        try { $response = $this->music->collect($model, $job['payload']['params'], $job['payload']['queued']); }
        catch (ApiException | \DomainException $error) { return mb_substr($error->getMessage(), 0, 300); }
        catch (\Throwable) { return null; }
        if ($response === null) { return null; }

        [$workspace, $user] = $this->access->identities($mission);
        $track = $this->billing->paidElsewhere(fn () => $this->compositions->store($workspace, $user, $model, $job['payload']['params'], $response));
        $this->claim($track, $mission);
        $job['payload']['library_item_id'] = (string) $track->getId();
        $job['status'] = 'done';
        $this->store->save($job);

        return $track;
    }

    /** Une prise de ce travail : payée par lui, jamais par l'espace. */
    private function claim(AbstractLibraryItemEntity $take, array $mission): void
    {
        $take->addMeta('agent_mission_id', $mission['id']);
        $take->addMeta('paid_by_mission', $mission['id']);
        $take->addMeta('reserved_credit', 0);
        $this->em->flush();
    }

    /** @return list<array<string,mixed>> Les voix actives que cette personne peut employer. */
    /**
     * Les voix pour l'Agent (recette 26/09). Une langue mal écrite (« français ») ne vide plus
     * la liste : il reçoit toutes les voix. Et sans aucune voix au forfait de l'espace, il le
     * disait en jargon (« sur cet environnement ») : il le dit simplement et propose une autre voie.
     */
    private function voiceList(WorkspaceEntity $workspace, \User\Domain\Entities\UserEntity $user, string $language): array
    {
        $voices = $this->voices($workspace, $user, $language);
        if ($voices !== []) { return ['voices' => $voices]; }
        if ($language !== '' && ($voices = $this->voices($workspace, $user)) !== []) {
            return ['voices' => $voices, 'note' => 'Aucune voix pour « ' . $language . ' » : voici toutes les voix ; leurs langues sont indiquées (code court, ex. fr).'];
        }
        return ['voices' => [], 'note' => 'Aucune voix n’est comprise dans le forfait de cet espace. Dis-le simplement à la personne, en une phrase, '
            . 'sans parler d’environnement ni de modèle, puis propose une autre voie : texte à l’écran, sous-titres ou version musicale, ou une voix qu’elle te confie.'];
    }

    private function voices(WorkspaceEntity $workspace, \User\Domain\Entities\UserEntity $user, string $language = ''): array
    {
        $cmd = new ListVoicesCommand();
        $cmd->status = \Voice\Domain\ValueObjects\Status::ACTIVE;
        $cmd->user = $user;
        $cmd->workspace = $workspace;
        if ($language !== '') { $cmd->setLanguageCode($language); }
        $cmd->setLimit(40);
        $voices = [];
        foreach ($this->dispatcher->dispatch($cmd) as $voice) {
            if (!$voice instanceof VoiceEntity || !$workspace->isModelGranted($voice->getModel())) { continue; }
            $voices[] = array_filter([
                'voice_id' => (string) $voice->getId(), 'name' => $voice->getName()->value,
                'gender' => $voice->getGender()?->value, 'accent' => $voice->getAccent()?->value,
                'languages' => array_values(array_map(fn ($l) => (string) ($l->value ?? $l), $voice->getSupportedLanguages())),
                'acting' => $voice->getProvider()->value === 'elevenlabs' ? true : null,
                'base_credits_per_100_chars' => round((float) $this->calculator->calculate(100, $voice->getModel())->value, 2),
            ], fn ($value) => $value !== null && $value !== []);
        }

        return $voices;
    }

    private function voice(WorkspaceEntity $workspace, \User\Domain\Entities\UserEntity $user, string $id): ?VoiceEntity
    {
        if ($id === '') { return null; }
        foreach ($this->voices($workspace, $user) as $voice) {
            if ($voice['voice_id'] === $id) { return $this->em->find(VoiceEntity::class, $id); }
        }

        return null;
    }

    /** @return list<array<string,mixed>> Les modèles fal de ce type, actifs et permis par le forfait. */
    private function models(WorkspaceEntity $workspace, string $kind): array
    {
        // t08 (02/10): the catalogue stays in the Agent's context and is read again at every one of its
        // requests (22 000 tokens × 47 on the 29/09 spot). Each setting is one short line, the same notes
        // are said once by the caller, a description is one sentence: nothing a choice needs is left out.
        $models = [];
        foreach ($this->cards($workspace, $kind) as $card) {
            $params = [];
            foreach ($card['config']['params'] ?? [] as $param) {
                if (in_array($param['key'] ?? '', self::RESERVED_PARAMS, true)) { continue; }
                $params[] = self::paramLine($param);
            }
            $product = $card['config']['product'] ?? [];
            foreach ($card['config']['json_params'] ?? [] as $param) {
                if (isset($param['key'])) { $params[] = $param['key'] . ' (' . ($param['type'] ?? 'json') . (isset($param['label']) ? ', ' . $param['label'] : '') . ')'; }
            }
            $slots = $card['config'][$kind === 'video' ? 'frames' : 'images'] ?? null;
            $required = $product['required_inputs'] ?? null;
            $models[] = array_filter([
                'model' => $card['key'], 'name' => $card['name'] ?? $card['key'], 'description' => self::sentence($card['description'] ?? null),
                // What the bench found it good and less good at (t19): changes with each model, never in a skill.
                'use_for' => trim((string) ($card['use_for'] ?? '')) ?: null,
                'workflows' => $product['workflows'] ?? null, 'required_inputs' => $required === ['prompt'] ? null : $required,
                'prompt' => ($card['config']['prompt'] ?? true) === false ? false : null,
                'negative_prompt' => ($card['config']['negative_prompt'] ?? false) ? true : null,
                // Ce que la liste d'images (images ou frames) accepte : combien, et dans quel rôle.
                'images' => $slots === null ? null : array_filter([
                    'max' => $slots['limit'] ?? 1, 'required' => ($slots['required'] ?? false) ? true : null,
                    'mode' => $slots['mode'] ?? null, 'labels' => $slots['labels'] ?? null, 'reference_tag' => $slots['reference_tag'] ?? null,
                ], fn ($v) => $v !== null),
                // « mask (image, requis) — Masque » : the key to fill in media, what it takes, how many.
                'media' => array_map(fn ($m) => $m['key'] . ' (' . implode('|', array_unique(array_map(fn ($mime) => explode('/', $mime)[0], $m['mime'] ?? ['image/png'])))
                    . (($m['required'] ?? false) ? ', requis' : '') . (($m['limit'] ?? 1) > 1 ? ', ' . $m['limit'] . ' max' : '') . ')'
                    . (isset($m['label']) ? ' — ' . $m['label'] : ''), $card['config']['media_inputs'] ?? []),
                'params' => $params,
                'base_credits' => round((float) $this->calculator->estimate($card['key'])->value, 2),
            ], fn ($value) => $value !== null && $value !== []);
        }

        return $models;
    }

    /**
     * One setting in a line: « duration=auto|4…15 (défaut 5) », « seed (integer 0–2147483647) ». A run of
     * consecutive whole numbers is written as its ends.
     */
    public static function paramLine(array $param): string
    {
        $default = isset($param['default']) && !is_array($param['default']) ? ' (défaut ' . var_export($param['default'], true) . ')' : '';
        $default = str_replace("'", '', $default);
        if (isset($param['options'])) {
            $values = array_map(fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : (string) $v, array_column($param['options'], 'value'));
            $out = []; $run = [];
            $flush = function () use (&$out, &$run) { $out[] = count($run) >= 4 ? $run[0] . '…' . end($run) : implode('|', $run); $run = []; };
            foreach ($values as $value) {
                if (preg_match('/^-?\d+$/', $value) && $run !== [] && (int) $value === (int) end($run) + 1) { $run[] = $value; continue; }
                if ($run !== []) { $flush(); }
                $run = [$value];
            }
            if ($run !== []) { $flush(); }
            return $param['key'] . '=' . implode('|', $out) . $default;
        }
        $range = isset($param['min']) || isset($param['max']) ? ' ' . ($param['min'] ?? '') . '–' . ($param['max'] ?? '') : '';
        return $param['key'] . ' (' . ($param['type'] ?? 'text') . $range . ')' . $default;
    }

    /** A model's description cut to its first sentence, at most 160 characters. */
    private static function sentence(?string $text): ?string
    {
        $text = trim((string) $text);
        if ($text === '') { return null; }
        $first = preg_split('/(?<=[.!?])\s/u', $text, 2)[0];
        return mb_strlen($first) > 160 ? rtrim(mb_substr($first, 0, 159)) . '…' : $first;
    }

    /** @return iterable<array<string,mixed>> */
    private function cards(WorkspaceEntity $workspace, string $kind): iterable
    {
        // A Studio the platform or the plan closes offers no model, to the Agent or to the person (t24).
        if ($this->features && !$this->features->allows($workspace, $kind)) { return; }
        foreach ($this->registry['directory'] as $service) {
            if (($service['key'] ?? '') !== 'falai') { continue; }
            foreach ($service['models'] ?? [] as $model) {
                if (($model['type'] ?? '') !== $kind || !($model['enabled'] ?? false) || !$workspace->isModelGranted(new Model($model['key']))) { continue; }
                // Unpriced, it would refuse to generate (ModelGate, g01): never offered.
                if (!$this->calculator->isPriced($model['key'])) { continue; }
                // Seulement ce que l'Agent sait nourrir : un texte et les entrées du Studio (images,
                // vidéo, son, masque…). Une entrée inconnue échouerait chez fal (22/09).
                if (array_diff($model['config']['product']['required_inputs'] ?? [], self::FEEDABLE) !== []) { continue; }
                yield $model;
            }
        }
    }

    /** Refused, with its reason, when the work's workspace has not this Studio (t24): the platform or the plan closes it. */
    public function studio(array $mission, string $kind): void
    {
        $this->features?->assert($this->access->billingWorkspace($mission), $kind);
    }

    /** @return array<string,bool> The Studios open to the work's workspace, by kind of take. */
    public function studios(array $mission): array
    {
        $workspace = $this->access->billingWorkspace($mission);
        return array_map(fn ($kind) => !$this->features || $this->features->allows($workspace, $kind), array_combine(array_keys(StudioFeatures::STUDIO), array_keys(StudioFeatures::STUDIO)));
    }

    private function card(WorkspaceEntity $workspace, string $kind, string $key): ?array
    {
        foreach ($this->cards($workspace, $kind) as $card) {
            if ($card['key'] === $key) { return $card; }
        }

        return null;
    }

    /** @return array<string,mixed> Les réglages du modèle, sans ce qui passe par d'autres voies. */
    private function params(array $arguments): array
    {
        $params = is_array($arguments['params'] ?? null) ? $arguments['params'] : [];

        // The derived `source_*` keys (object key, URL, file type) are written by the server from a
        // checked id; named by the Agent, they would read any stored file (R-A1).
        return SourceParamPolicy::withoutServerOnly(array_diff_key($params, array_flip(self::RESERVED_PARAMS)));
    }

    /**
     * Les styles du Studio que cet espace peut employer : ceux d'Avatawork, les siens
     * et ceux partagés dans l'équipe (même règle que GET /styles).
     *
     * @return list<\Preset\Domain\Entities\PresetEntity>
     */
    private function styles(WorkspaceEntity $workspace, UserEntity $user): array
    {
        if ($this->stylePlans && !$this->stylePlans->isEnabled($workspace)) { return []; }

        return $this->presets($workspace, $user, Type::STYLE);
    }

    /**
     * Les préréglages d'un type : ceux d'Avatawork, les siens et ceux partagés dans l'équipe,
     * que le forfait permet (PresetAccessControl::grants, la règle du Studio).
     *
     * @return list<PresetEntity>
     */
    private function presets(WorkspaceEntity $workspace, UserEntity $user, Type $type): array
    {
        $presets = [];
        foreach ([[Scope::SYSTEM, false], [null, false], [null, true]] as [$scope, $shared]) {
            $cmd = new ListPresetsCommand();
            $cmd->type = $type;
            $cmd->status = Status::ACTIVE;
            $cmd->setLimit(\Shared\Domain\ValueObjects\MaxResults::MAX);
            if ($scope) { $cmd->setScope($scope); } else { $cmd->workspace = $workspace; $cmd->user = $user; $cmd->sharedWithWorkspace = $shared; }
            foreach ($this->dispatcher->dispatch($cmd) as $preset) {
                if ($type === Type::STYLE || PresetAccessControl::grants($preset, $workspace)) { $presets[(string) $preset->getId()] = $preset; }
            }
        }

        return array_values($presets);
    }

    /** Un préréglage image ou vidéo du Studio, par son titre ou son identifiant. */
    private function preset(WorkspaceEntity $workspace, UserEntity $user, string $kind, string $name): ?PresetEntity
    {
        $name = mb_strtolower(trim($name));
        if ($name === '') { return null; }
        foreach ($this->presets($workspace, $user, $kind === 'video' ? Type::VIDEO_GENERATION : Type::IMAGE_GENERATION) as $preset) {
            if ((string) $preset->getId() === $name || mb_strtolower($preset->getTitle()->value) === $name) { return $preset; }
        }
        throw new MissionException('media_preset_unavailable', 422, 'Ce préréglage n’existe pas ici : choisis-en un dans list_media_models (kind preset).');
    }

    private static function describePreset(PresetEntity $preset, string $for): array
    {
        $inputs = $preset->getSettings()->getInputs();
        $locked = $preset->isLocked();

        return array_filter([
            'preset' => $preset->getTitle()->value, 'id' => (string) $preset->getId(), 'for' => $for,
            'description' => $preset->getDescription()->value, 'locked' => $locked ?: null,
            'model' => $preset->getModel()->value ?: null,
            'images' => $inputs->min > 0 || $inputs->max !== null ? array_filter(['min' => $inputs->min ?: null, 'max' => $inputs->max], fn ($v) => $v !== null) : null,
            // Verrouillé, son invite reste sur le serveur, comme dans le Studio.
            'adds' => $locked ? null : ($preset->getTemplate()->value ?: null),
            'extra_prompt' => $locked ? $preset->getSettings()->allowsExtraPrompt() : null,
        ], fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /** Verrouillé, un préréglage impose ses réglages ; ouvert, il les propose sous ceux de l'Agent. */
    private static function presetParams(?PresetEntity $preset, array $params): array
    {
        if ($preset === null) { return $params; }

        return $preset->isLocked() ? array_merge($params, $preset->getSettings()->getParams()) : $params + $preset->getSettings()->getParams();
    }

    /**
     * Le modèle d'une génération : celui d'un préréglage verrouillé, sinon celui demandé, sinon
     * celui que la personne a choisi dans le Studio du chat (brief), sinon celui du préréglage.
     *
     * @return array{0: array<string,mixed>, 1: ?PresetEntity, 2: array<string,mixed>}
     */
    private function target(array $mission, WorkspaceEntity $workspace, UserEntity $user, string $kind, array $arguments): array
    {
        $preset = $this->preset($workspace, $user, $kind, (string) ($arguments['preset'] ?? ''));
        $arguments = $this->briefed($mission, $kind, $arguments, $preset !== null);
        $model = $preset?->isLocked()
            ? (string) $preset->getModel()->value
            : (trim((string) ($arguments['model'] ?? '')) ?: (string) ($preset?->getModel()->value ?? ''));
        $card = $this->card($workspace, $kind, $model);
        if ($card === null) {
            throw new MissionException('media_model_not_available', 422, $preset?->isLocked()
                ? 'Le modèle de ce préréglage n’est pas disponible ici.'
                : 'Ce modèle n’est pas disponible : choisis-en un dans la liste des modèles permis (list_media_models).');
        }

        return [$card, $preset, $arguments];
    }

    /**
     * Les réglages du Studio choisis par la personne dans le chat s'imposent à l'Agent :
     * modèle, réglages, style, Cinéma, prompt négatif. Il ne s'en écarte qu'en disant
     * pourquoi (brief_override), ou en prenant un préréglage, qui porte ses propres choix.
     */
    private function briefed(array $mission, string $kind, array $arguments, bool $preset): array
    {
        $brief = StudioBrief::fromArray($mission['payload']['studio_brief'] ?? null);
        if ($brief === null || $brief->kind !== $kind || $preset || trim((string) ($arguments['brief_override'] ?? '')) !== '') { return $arguments; }
        $model = trim((string) ($arguments['model'] ?? ''));
        if ($model !== '' && $model !== $brief->model) {
            throw new MissionException('media_brief_model', 422, "La personne a choisi « {$brief->model} » dans le Studio : garde ce modèle, ou dis pourquoi tu t'en écartes dans brief_override.");
        }
        $arguments['model'] = $brief->model;
        $arguments['params'] = array_merge(is_array($arguments['params'] ?? null) ? $arguments['params'] : [], $brief->params);
        if ($brief->style !== '') { $arguments['style'] = $brief->style; }
        if ($brief->cinema !== []) { $arguments['cinema'] = $brief->cinema; }
        if ($brief->negativePrompt !== '') { $arguments['negative_prompt'] = $brief->negativePrompt; }

        return $arguments;
    }

    /** Un style désigné par son nom (#wax ou wax) ou son identifiant. */
    private function style(WorkspaceEntity $workspace, \User\Domain\Entities\UserEntity $user, string $name): ?\Preset\Domain\Entities\PresetEntity
    {
        $name = mb_strtolower(ltrim(trim($name), '#'));
        if ($name === '') { return null; }
        foreach ($this->styles($workspace, $user) as $style) {
            if ((string) $style->getId() === $name || mb_strtolower(ltrim($style->getTitle()->value, '#')) === $name) { return $style; }
        }
        throw new MissionException('media_style_unavailable', 422, 'Ce style n’existe pas ici : choisis-en un dans list_media_models (kind style).');
    }

    /**
     * Les entrées d'une génération, contrôlées contre le modèle comme dans le Studio :
     * images (frames en vidéo, dans l'ordre ; images en image) et entrées nommées (media).
     *
     * @return array{0: list<array{file:UploadedFile,library:?string}>, 1: array<string,list<array{file:UploadedFile,library:?string}>>}
     */
    private function inputs(array $mission, WorkspaceEntity $workspace, \User\Domain\Entities\UserEntity $user, array $card, string $kind, array $arguments): array
    {
        $ids = fn ($value) => array_values(array_filter(array_map(fn ($id) => trim((string) $id), is_array($value) ? $value : [$value]), fn ($id) => $id !== ''));
        $images = $ids($arguments[$kind === 'video' ? 'frames' : 'images'] ?? []);
        // Ancien nom de la première image d'une vidéo.
        if ($kind === 'video' && trim((string) ($arguments['start_image_id'] ?? '')) !== '') { array_unshift($images, trim((string) $arguments['start_image_id'])); }
        $slots = $card['config'][$kind === 'video' ? 'frames' : 'images'] ?? null;
        $field = $kind === 'video' ? 'frames' : 'images';
        if ($images !== [] && $slots === null) {
            // A reference model takes its images under a named input: say which, rather than
            // sending the Agent to another model (28/09, Kling O1 reference-to-video).
            $named = array_values(array_filter($card['config']['media_inputs'] ?? [],
                fn ($input) => array_filter($input['mime'] ?? ['image/png'], fn ($mime) => str_starts_with((string) $mime, 'image/')) !== []));
            throw new MissionException('media_input_not_accepted', 422, $named !== []
                ? "Ce modèle ne prend pas ses images dans $field mais dans media : " . implode(', ', array_map(
                    fn ($input) => 'media.' . $input['key'] . ' (' . (int) ($input['limit'] ?? 1) . ' au plus)', $named)) . '. Relance avec media au lieu de frames.'
                : "Ce modèle ne prend pas d'image en entrée ($field) : choisis-en un qui en accepte (list_media_models).");
        }
        if (count($images) > (int) ($slots['limit'] ?? 1)) { throw new MissionException('media_input_too_many', 422, "Ce modèle accepte au plus " . (int) ($slots['limit'] ?? 1) . " image(s) dans $field."); }
        $resolved = array_map(fn ($id) => $this->input($mission, $workspace, $user, $id, $slots['mime'] ?? ['image/png', 'image/jpeg', 'image/webp']), $images);

        $declared = array_column($card['config']['media_inputs'] ?? [], null, 'key');
        $media = [];
        foreach (is_array($arguments['media'] ?? null) ? $arguments['media'] : [] as $key => $value) {
            if (!isset($declared[$key])) { throw new MissionException('media_input_not_accepted', 422, "Ce modèle n'a pas d'entrée « $key » : " . (implode(', ', array_keys($declared)) ?: 'aucune entrée nommée') . '.'); }
            $list = $ids($value);
            if (count($list) > (int) ($declared[$key]['limit'] ?? 1)) { throw new MissionException('media_input_too_many', 422, "L'entrée « $key » accepte au plus " . (int) ($declared[$key]['limit'] ?? 1) . ' fichier(s).'); }
            $media[$key] = array_map(fn ($id) => $this->input($mission, $workspace, $user, $id, $declared[$key]['mime'] ?? ['image/png', 'image/jpeg', 'image/webp']), $list);
        }

        // Ce que le modèle exige, dit avant d'envoyer plutôt qu'appris d'un échec chez fal.
        $missing = [];
        foreach ($card['config']['product']['required_inputs'] ?? [] as $required) {
            if ($required === 'prompt') { continue; }
            if (in_array($required, self::IMAGE_SLOTS, true) ? $resolved === [] && !isset($media[$required]) : !isset($media[$required])) { $missing[] = $required; }
        }
        if (($slots['required'] ?? false) && $resolved === []) { $missing[] = $field; }
        if ($missing !== []) { throw new MissionException('media_input_required', 422, 'Ce modèle exige : ' . implode(', ', array_unique($missing)) . " (images dans $field, fichiers nommés dans media)."); }

        return [$resolved, $media];
    }

    /**
     * Ce que ce travail peut employer : une prise terminée qu'il a produite, ou un élément que la
     * personne lui a confié (ses sources, droit de lecture revérifié à chaque usage).
     *
     * @return array{0: AbstractLibraryItemEntity, 1: \File\Domain\Entities\AbstractFileEntity, 2: string}
     */
    private function usable(array $mission, WorkspaceEntity $workspace, \User\Domain\Entities\UserEntity $user, string $id): array
    {
        try {
            $job = $this->store->get($id, $mission['workspace_id']);
            if ($job['kind'] === 'media_job' && isset($job['payload']['library_item_id'])) { $id = (string) $job['payload']['library_item_id']; }
        } catch (MissionException) { /* un identifiant de Bibliothèque */ }
        $unavailable = new MissionException('media_input_unavailable', 422, "« $id » n'est ni une prise terminée de ce travail, ni un fichier que la personne t'a confié.");
        try { $item = $this->em->find(AbstractLibraryItemEntity::class, $id); } catch (\Throwable) { $item = null; }
        if (!$item instanceof AbstractLibraryItemEntity || !$item->getWorkspace()->getId()->equals($workspace->getId())) { throw $unavailable; }
        $own = self::madeHere($item, $mission);
        if (!$own) {
            $source = null;
            foreach ($mission['payload']['sources'] ?? [] as $candidate) {
                if (($candidate['type'] ?? '') === 'library_item' && (string) ($candidate['id'] ?? '') === $id) { $source = $candidate; break; }
            }
            // Le droit de lecture se revérifie : un partage retiré depuis le lancement ne passe plus.
            if ($source === null) { throw $unavailable; }
            $this->access->sources([$source], $workspace, $user);
        }
        $file = method_exists($item, 'getOutputFile') ? $item->getOutputFile() : null;
        $file ??= iterator_to_array($item->getFiles(), false)[0] ?? null;
        if ($file === null) { throw $unavailable; }

        return [$item, $file, $id, $own];
    }

    /**
     * Un fichier que ce travail peut remettre au modèle : une prise qu'il a produite, ou un
     * élément que la personne lui a confié (ses sources, revérifiées à chaque usage).
     *
     * @param list<string> $accept Les types MIME que l'entrée accepte (config du modèle).
     * @return array{file:UploadedFile,library:?string}
     */
    private function input(array $mission, WorkspaceEntity $workspace, \User\Domain\Entities\UserEntity $user, string $id, array $accept): array
    {
        [$item, $file, $id, $own] = $this->usable($mission, $workspace, $user, $id);

        // Le type se lit dans les octets, comme VideoApi::providerFrame : l'extension
        // enregistrée peut mentir, et le fournisseur refuse alors le fichier (22/09).
        $contents = $this->files->getFileContents($file);
        $mime = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents));
        $family = fn (string $type) => explode('/', $type)[0];
        if (!in_array($mime, $accept, true) && !in_array($family($mime), array_map($family, $accept), true)) {
            throw new MissionException('media_input_wrong_type', 422, "« $id » est un fichier $mime ; cette entrée attend : " . implode(', ', $accept) . '.');
        }
        $extension = match ($mime) { 'image/gif' => 'gif', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
            'video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov', 'audio/mpeg' => 'mp3', 'audio/wav', 'audio/x-wav' => 'wav',
            'audio/ogg' => 'ogg', 'audio/aac' => 'aac', 'audio/mp4', 'audio/x-m4a' => 'm4a', default => 'bin' };
        $stream = new Stream('php://temp', 'w+b');
        $stream->write($contents);
        $stream->rewind();

        return ['file' => new UploadedFile($stream, strlen($contents), UPLOAD_ERR_OK, 'input-' . substr($id, -8) . '.' . $extension, $mime),
            'library' => $item instanceof ImageEntity ? $id : null, 'own' => $own];
    }
}
