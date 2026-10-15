<?php
declare(strict_types=1);
namespace AgentWork\Application;
use Doctrine\ORM\EntityManagerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
final class MissionSourceCatalogue
{
    public function __construct(private EntityManagerInterface $em, private MissionAccess $access, private ?\AgentWork\Infrastructure\Persistence\MissionStore $store = null) {}
    public function list(WorkspaceEntity $workspace, UserEntity $user, string $type, int $offset): array
    {
        $class = match ($type) {
            'work_folder' => \WorkFolder\Domain\Entities\WorkFolderEntity::class,
            'assistant' => \Assistant\Domain\Entities\AssistantEntity::class,
            'preset' => \Preset\Domain\Entities\PresetEntity::class,
            'sharepoint_binding' => \Microsoft\Domain\Entities\SharePointBindingEntity::class,
            'data_unit' => \Dataset\Domain\Entities\FileUnitEntity::class,
            default => \Ai\Domain\Entities\AbstractLibraryItemEntity::class,
        };
        if (!in_array($type, ['work_folder', 'assistant', 'preset', 'sharepoint_binding', 'data_unit'], true)) { $type = 'library_item'; }
        $rows = $this->em->getRepository($class)->findBy(['workspace' => $workspace], ['id.value' => 'DESC'], 50, max(0, $offset));
        $result = [];
        $delegations = $type === 'sharepoint_binding' && $this->store ? iterator_to_array($this->store->all('microsoft_delegation', (string) $workspace->getId()), false) : [];
        foreach ($rows as $entity) {
            $source = ['type' => $type, 'id' => (string) $entity->getId()];
            $choices = [$source];
            foreach ($delegations as $grant) {
                if ($grant['status'] === 'active' && ($grant['payload']['binding_id'] ?? '') === $source['id']) {
                    $choices[] = $source + ['delegation_id' => $grant['id']];
                }
            }
            $title = method_exists($entity, 'getTitle') ? $entity->getTitle() : (method_exists($entity, 'getName') ? $entity->getName() : null);
            if ($type === 'sharepoint_binding') { $title = $entity->getDisplayPath(); }
            if (is_object($title)) { $title = $title->value ?? null; }
            foreach ($choices as $choice) {
                try { $this->access->sources([$choice], $workspace, $user); } catch (\Throwable) { continue; }
                $label = $title ?: __('Untitled document');
                $result[] = $choice + ['label' => isset($choice['delegation_id']) ? __(':title · delegated account', [':title' => $label]) : $label];
            }
        }
        return ['data' => $result, 'next_offset' => count($rows) === 50 ? $offset + 50 : null];
    }
}
