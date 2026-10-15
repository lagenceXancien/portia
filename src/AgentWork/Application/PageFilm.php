<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\AuthorizationMode;
use AgentWork\Domain\MissionException;
use AgentWork\Domain\Provider;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\VideoEntity;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A page's film without an Agent (e24, Yves 01/10): its shots and pictures in the
 * page's order, its voice-over over its music, edited here by the edit's own
 * renderer — no reasoning to pay. The edit lives in a work of its own, as an
 * Agent's would, so the montage editor (t24) reopens it and every retouch
 * becomes its next version.
 */
final class PageFilm
{
    /** How long a still picture stays on screen, in seconds. */
    private const STILL = 4.0;

    public function __construct(
        private MissionStore $store,
        private MissionMedia $media,
        private EntityManagerInterface $em,
        private RuntimeProfile $profile,
    ) {
    }

    /**
     * @param list<AbstractLibraryItemEntity> $items the page's media, in its order, readable by the person
     * @return array{mission_id: string, timeline_id: string, take_id: string, duration: float}
     */
    public function mount(DocumentEntity $document, WorkspaceEntity $workspace, UserEntity $user, array $items): array
    {
        self::timeline($items);
        // Upright shots give an upright film (02/10: a phone clip sat in a wide frame between two blurs).
        $timeline = self::timeline($items, $this->media->upright(array_values(array_filter($items, fn ($item) => $item instanceof VideoEntity))) === true);
        $sources = array_map(fn (AbstractLibraryItemEntity $item): array => ['type' => 'library_item', 'id' => (string) $item->getId()], $items);
        // The page's folder, so the film is filed where the page is.
        if ($document->getWorkFolder() !== null) {
            $sources[] = ['type' => 'work_folder', 'id' => (string) $document->getWorkFolder()->getId()];
        }

        $title = trim((string) ($document->getTitle()->value ?? '')) ?: __('Untitled document');
        $mission = $this->work($workspace, $user, $sources, __('Film of the page “:title”', [':title' => $title]),
            ['document_id' => (string) $document->getId(), 'page_film' => true], 'page-film');
        $name = self::editName($title);
        try {
            $film = $this->media->renderForPerson($mission, $timeline, $name);
        } catch (MissionException $error) {
            // No film, no « succeeded » work left empty in the person's list.
            $mission = $this->store->get($mission['id'], (string) $workspace->getId());
            $mission['status'] = 'failed';
            $mission['payload']['execution_status'] = 'failed';
            $mission['payload']['error'] = $error->reason;
            $this->store->save($mission);
            throw $error;
        }

        return ['mission_id' => $mission['id'], 'timeline_id' => $film['version_id'], 'take_id' => $film['take_id'], 'duration' => $film['duration']];
    }

    /**
     * « Monter en vidéo » (t27): the creations chosen, in the order chosen, as an edit that opens in
     * the montage editor at once. Nothing is rendered yet: the person renders when the edit suits them.
     *
     * @param list<AbstractLibraryItemEntity> $items readable by the person, in the order they were chosen
     * @return array{mission_id: string, timeline_id: string}
     */
    public function draft(WorkspaceEntity $workspace, UserEntity $user, array $items, ?string $folderId = null): array
    {
        self::timeline($items);
        $timeline = self::timeline($items, $this->firstUpright($items));
        $sources = array_map(fn (AbstractLibraryItemEntity $item): array => ['type' => 'library_item', 'id' => (string) $item->getId()], $items);
        if ($folderId !== null) {
            $sources[] = ['type' => 'work_folder', 'id' => $folderId];
        }
        // A file's name without its extension (« recette.mp4 » gave « recette-mp4 »).
        $first = trim((string) preg_replace('/\.[a-z0-9]{2,4}$/i', '', (string) ($items[0]->getTitle()?->value ?? '')));
        $title = $first !== '' ? $first : __('Montage');
        $mission = $this->work($workspace, $user, $sources, __('Montage “:title”', [':title' => $title]), ['montage' => true], 'montage');
        $version = $this->media->startEdit($mission, $timeline, self::editName($title));

        return ['mission_id' => $mission['id'], 'timeline_id' => $version['id']];
    }

    /**
     * « Mes créations » in the editor (t27 lot 5): creations of the workspace join a montage made without
     * an Agent, as its sources, so the editor lists them and the render reads them (access checked again there).
     *
     * @param list<AbstractLibraryItemEntity> $items readable by the person
     */
    public function addSources(array $mission, array $items): void
    {
        if (empty($mission['payload']['montage']) && empty($mission['payload']['page_film'])) {
            throw new MissionException('mission_not_standalone', 422, __('Creations are added this way to a montage made without an Agent only.'));
        }
        $sources = $mission['payload']['sources'] ?? [];
        $known = array_column($sources, 'id');
        foreach ($items as $item) {
            if (!in_array((string) $item->getId(), $known, true)) {
                $sources[] = ['type' => 'library_item', 'id' => (string) $item->getId()];
                $known[] = (string) $item->getId();
            }
        }
        $mission['payload']['sources'] = $sources;
        $mission['payload']['configuration']['sources'] = $sources;
        $mission['payload']['fingerprint'] = MissionStore::fingerprint($sources);
        $this->store->save($mission);
    }

    /** The first picture's shape decides the film's, as Firefly's « Automatic » (t27). */
    private function firstUpright(array $items): bool
    {
        foreach ($items as $item) {
            if ($item instanceof VideoEntity) {
                return $this->media->upright([$item]) === true;
            }
            if ($item instanceof ImageEntity) {
                $file = $item->getOutputFile();
                if (!$file instanceof \File\Domain\Entities\ImageFileEntity) {
                    return false;
                }
                return (int) $file->getHeight()->value > (int) $file->getWidth()->value;
            }
        }

        return false;
    }

    /** A work shaped like an Agent's, so lists and the editor read it; nothing runs or reserves credits. */
    private function work(WorkspaceEntity $workspace, UserEntity $user, array $sources, string $prompt, array $extra, string $kind): array
    {
        $ws = (string) $workspace->getId();
        $offer = $workspace->getSubscription()?->getPlan()->getPlan();

        return $this->store->create('mission', $ws, (string) $user->getId(), (string) $user->getId() . ':' . $kind . ':' . Uuid::uuid7()->toString(), [
            'configuration' => ['provider' => Provider::OPENAI, 'model' => $kind, 'instructions' => '', 'sources' => $sources, 'tools' => [], 'connections' => [], 'profile' => ['tools' => []]],
            'sources' => $sources, 'fingerprint' => MissionStore::fingerprint($sources), 'collaborators' => [],
            'credit_cap' => 0, 'auto_budget' => false, 'budget_slice' => 0, 'reservations' => [],
            'authorization_mode' => AuthorizationMode::DEFAULT, 'observed_credits' => 0, 'charged_credits' => 0,
            'retention' => MissionRetentionRules::resolve($this->profile->get('retention', []), $ws, $offer ? (string) $offer->getId() : null),
            'session_id' => null, 'session_creation_started' => false, 'context_revoked' => false,
            'created_by_trigger' => 'manual', 'prompt' => $prompt,
            'notify_email' => false, 'conversation_id' => null, 'preparation_id' => null,
            'finished_at' => time(), 'execution_status' => 'succeeded', 'financial_status' => 'settled',
        ] + $extra, null, 'succeeded');
    }

    /** Written as an edit's name is (a retouch renders under the same one). */
    private static function editName(string $title): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}_-]+/u', '-', mb_substr($title, 0, 60)), '-') ?: 'film';
    }

    /**
     * The edit: pictures and shots one after the other with a short dissolve, the
     * first voice-over from the start, the first music under it the whole way.
     *
     * @param list<AbstractLibraryItemEntity> $items
     * @return array<string,mixed>
     */
    public static function timeline(array $items, bool $upright = false): array
    {
        $clips = [];
        $voice = null;
        $music = null;
        foreach ($items as $item) {
            $id = (string) $item->getId();
            if ($item instanceof VideoEntity || $item instanceof ImageEntity) {
                $clips[] = ['take' => $id, 'in' => 0]
                    // A still picture moves a little, as in a slideshow that breathes.
                    + ($item instanceof ImageEntity ? ['out' => self::STILL, 'motion' => ['from' => ['zoom' => 1], 'to' => ['zoom' => 1.08]]] : [])
                    + ($clips !== [] ? ['transition' => ['type' => 'dissolve', 'duration' => 0.5]] : []);
            } elseif ($item instanceof SpeechEntity) {
                $voice ??= $id;
            } elseif ($item instanceof CompositionEntity) {
                $music ??= $id;
            }
        }
        if ($clips === []) {
            throw new MissionException('page_film_needs_pictures', 422, __('Tick at least one video or image: a film needs pictures.'));
        }

        $audio = [];
        if ($music !== null) { $audio[] = ['take' => $music, 'start' => 0, 'volume' => 0.6, 'fade_in' => 1, 'fade_out' => 2, 'role' => 'music']; }
        if ($voice !== null) { $audio[] = ['take' => $voice, 'start' => 0.5, 'volume' => 1, 'role' => 'voice']; }

        return ['format' => ['width' => $upright ? 1080 : 1920, 'height' => $upright ? 1920 : 1080, 'fps' => 25, 'fit' => 'blur'], 'clips' => $clips, 'audio' => $audio];
    }
}
