<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Presentation\Services\FolderTracking;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The « Tracking » tool of an Agent (trou n°10): the work's folder and every folder below it that the person who
 * signed can read. Given whenever the work has a folder; the folders it reveals join the work's sources, so a shared
 * session sees no more than its least-allowed member.
 */
final class MissionTracking
{
    public function __construct(
        private FolderTracking $tracking,
        private MissionAccess $access,
        private MissionStore $records,
    ) {
    }

    /** @return array<string,mixed> */
    public function tool(): array
    {
        return [
            'handler' => 'tracking',
            'read_only' => true,
            'preauthorized' => true,
            'credits' => 0,
            'label' => MissionTools::TRACKING_LABEL,
            'description' => 'Donne le suivi du dossier de ce travail et de tous les dossiers en dessous que la personne '
                . 'peut voir : par client ou projet, les tâches ouvertes, en retard et à rendre dans les sept jours, '
                . 'les crédits du mois face au budget ; les tâches en retard et celles de la semaine avec leur '
                . 'responsable ; la charge de chacun. Pour un point d’équipe, appelle-le avant d’écrire, et ne cite '
                . 'que ces chiffres.',
            'parameters' => [
                'type' => 'object',
                'properties' => ['reason' => ['type' => 'string', 'maxLength' => 200]],
                'additionalProperties' => false,
            ],
        ];
    }

    /** @return array{output:string,credits:float} */
    public function run(array $mission, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $source = null;
        foreach ($mission['payload']['sources'] ?? [] as $candidate) {
            if (($candidate['type'] ?? '') === 'work_folder') {
                $source = $candidate;
                break;
            }
        }
        $folder = $source === null ? null : ($this->access->sources([$source], $workspace, $user)[0] ?? null);
        if (!$folder instanceof WorkFolderEntity) {
            throw new MissionException('selected_source_required', 422);
        }
        $report = $this->tracking->build($folder, $user);

        $revealed = [
            ...array_column($report['rows'], 'id'),
            ...array_column($report['late'], 'folder_id'),
            ...array_column($report['week'], 'folder_id'),
        ];
        $fresh = $this->records->get($mission['id']);
        $sources = [];
        foreach ([...$fresh['payload']['sources'], ...array_map(self::folderSource(...), $revealed)] as $item) {
            $sources[($item['type'] ?? '') . ':' . ($item['id'] ?? '')] = $item;
        }
        $fresh['payload']['sources'] = array_values($sources);
        $this->access->audience($fresh);
        $this->records->save($fresh, 'mission.sources_expanded');

        return ['output' => json_encode($report, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
    }

    /** @return array{type:string,id:string} */
    private static function folderSource(string $folderId): array
    {
        return ['type' => 'work_folder', 'id' => $folderId];
    }
}
