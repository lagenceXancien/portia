<?php

declare(strict_types=1);

namespace Access\Application\Services;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Assistant\Domain\Entities\AssistantEntity;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Preset\Domain\Entities\PresetEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use Voice\Domain\Entities\VoiceEntity;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What platform administrators opened in a workspace without their own access
 * (trou n°6, 22/10). Reads the sealed security journal: its identifiers are
 * pseudonyms, matched back here against the workspace's folders, documents and
 * administrators. Read-only.
 */
final class AdminAccessLog
{
    private const EVENT = 'access.admin_override';
    private const SCAN = 5000;
    private const FOLDER = ', w.id.value AS folder';

    /** Entity, what to select, the join to its folder, and the journal's names for that kind. */
    private const OTHER_KINDS = [
        [ClientPresentationEntity::class, 'f.id.value AS id, f.title AS name' . self::FOLDER, ' LEFT JOIN f.folder w',
            ['client_presentation']],
        [VisualStudioProjectEntity::class, 'f.id.value AS id, f.title AS name' . self::FOLDER,
            ' LEFT JOIN f.workFolder w', ['visual_studio_project']],
        [AbstractDataUnitEntity::class, 'f.id.value AS id, f.title.value AS name', '', ['data_unit', 'source']],
        [AssistantEntity::class, 'f.id.value AS id, f.name.value AS name', '', ['assistant']],
        [VoiceEntity::class, 'f.id.value AS id, f.name.value AS name', '', ['voice']],
        [PresetEntity::class, 'f.id.value AS id, f.title.value AS name', '', ['preset']],
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SecurityAuditTrail $audit,
    ) {
    }

    /**
     * @return list<array{at:string,admin:string,kind:string,item:string,folder:string,folder_id:string,action:string}>
     */
    public function entries(WorkspaceEntity $workspace, ?string $folderId = null, int $limit = 100): array
    {
        $workspaceRefs = $this->audit->pseudonyms('workspace', 'workspace', (string) $workspace->getId());
        if ($workspaceRefs === []) {
            return [];
        }
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT occurred_at, actor_ref, subject_type, subject_ref, metadata, key_version FROM security_audit_log'
            . ' WHERE event_type = ? AND workspace_ref IN (?) ORDER BY sequence_id DESC LIMIT ' . self::SCAN,
            [self::EVENT, array_values($workspaceRefs)],
            [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ArrayParameterType::STRING],
        );
        $names = $this->names($workspace);
        $entries = [];
        foreach ($rows as $row) {
            $version = (int) $row['key_version'];
            $subject = $names['subjects'][$version][$row['subject_ref']] ?? null;
            $folder = $subject['folder'] ?? '';
            if ($folderId !== null && $folder !== $folderId) {
                continue;
            }
            $entries[] = [
                'at' => (string) $row['occurred_at'],
                'admin' => $names['admins'][$version][$row['actor_ref']] ?? '',
                'kind' => (string) $row['subject_type'],
                'item' => $subject['name'] ?? '',
                'folder' => $names['folders'][$folder] ?? '',
                'folder_id' => $folder,
                'action' => (string) (json_decode((string) $row['metadata'], true)['capability'] ?? 'inspect'),
            ];
            if (count($entries) >= $limit) {
                break;
            }
        }

        return $entries;
    }

    /**
     * Every pseudonym of this workspace's folders, documents and administrators.
     *
     * @return array{
     *     subjects: array<int,array<string,array{name:string,folder:string}>>,
     *     admins: array<int,array<string,string>>,
     *     folders: array<string,string>
     * }
     */
    private function names(WorkspaceEntity $workspace): array
    {
        $folders = [];
        $subjects = [];
        foreach ($this->rows(WorkFolderEntity::class, 'f.id.value AS id, f.name AS name', '', $workspace) as $row) {
            $folders[(string) $row['id']] = (string) $row['name'];
            $this->index($subjects, 'work_folder', (string) $row['id'], (string) $row['name'], (string) $row['id']);
        }
        $items = $this->rows(
            AbstractLibraryItemEntity::class,
            'f.id.value AS id, f.title.value AS name, w.id.value AS folder',
            ' LEFT JOIN f.workFolder w',
            $workspace,
        );
        foreach ($items as $row) {
            $folder = (string) $row['folder'];
            $this->index($subjects, 'library_item', (string) $row['id'], (string) $row['name'], $folder);
        }
        // Every other kind an administrator may open, named and placed in its folder when it has one (27/10):
        // a SharePoint source or a presentation showed as a blank line, and left the folder filter.
        foreach (self::OTHER_KINDS as [$entity, $select, $join, $types]) {
            foreach ($this->rows($entity, $select, $join, $workspace) as $row) {
                $folder = (string) ($row['folder'] ?? '');
                foreach ($types as $type) {
                    $this->index($subjects, $type, (string) $row['id'], (string) $row['name'], $folder);
                }
            }
        }
        $this->indexMissions($subjects, $workspace);
        $admins = [];
        foreach ($this->entityManager->getRepository(UserEntity::class)->findBy(['role' => Role::ADMIN]) as $admin) {
            $label = trim($admin->getFirstName()->value . ' ' . $admin->getLastName()->value);
            foreach ($this->audit->pseudonyms('actor', 'user', (string) $admin->getId()) as $version => $ref) {
                $admins[$version][$ref] = $label;
            }
        }

        return ['subjects' => $subjects, 'admins' => $admins, 'folders' => $folders];
    }

    /**
     * An Agent's works live outside Doctrine: named by their title (or the start of their request),
     * placed in the first folder they worked on.
     *
     * @param array<int,array<string,array{name:string,folder:string}>> $subjects
     */
    private function indexMissions(array &$subjects, WorkspaceEntity $workspace): void
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, payload FROM agent_work_record WHERE kind = ? AND workspace_id = ?',
            ['mission', (string) $workspace->getId()],
        );
        foreach ($rows as $row) {
            $payload = json_decode((string) $row['payload'], true) ?: [];
            $request = mb_substr((string) ($payload['prompt'] ?? ''), 0, 80);
            $name = (string) ($payload['title'] ?? $payload['name'] ?? $request);
            $folder = '';
            foreach ($payload['sources'] ?? [] as $source) {
                if (($source['type'] ?? '') === 'work_folder') {
                    $folder = (string) $source['id'];
                    break;
                }
            }
            $this->index($subjects, 'agent_mission', (string) $row['id'], $name, $folder);
        }
    }

    /** @param array<int,array<string,array{name:string,folder:string}>> $subjects */
    private function index(array &$subjects, string $type, string $subjectId, string $name, string $folder): void
    {
        foreach ($this->audit->pseudonyms('subject', $type, $subjectId) as $version => $ref) {
            $subjects[$version][$ref] = ['name' => $name, 'folder' => $folder];
        }
    }

    /** @return list<array<string,mixed>> */
    private function rows(string $entity, string $select, string $join, WorkspaceEntity $workspace): array
    {
        return $this->entityManager
            ->createQuery('SELECT ' . $select . ' FROM ' . $entity . ' f' . $join . ' WHERE f.workspace = :workspace')
            // As bytes, as the repositories do: the entity itself never matched the binary id, and the
            // journal named nothing on a real database (seen on the recette, 27/10).
            ->setParameter('workspace', $workspace->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->getArrayResult();
    }
}
