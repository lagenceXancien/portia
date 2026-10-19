<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

class WorkFolderResource implements JsonSerializable
{
    use Traits\TwigResource;
    use Traits\SerializesResourceAccess;

    public function __construct(
        private WorkFolderEntity $folder,
        private ?array $stats = null
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $folder = $this->folder;
        $parent = $folder->getParent();
        if ($parent !== null && !$this->canSerializeResource($parent)) {
            $parent = null;
        }

        $data = [
            'object' => 'work_folder',
            'id' => $folder->getId(),
            'type' => $folder->getType()->value,
            'type_label' => $this->typeLabel($folder->getType()),
            'status' => $folder->getStatus()->value,
            'status_label' => $this->statusLabel($folder->getStatus()),
            'name' => $folder->getName(),
            'summary' => $folder->getSummary(),
            'parent' => $parent ? [
                'id' => (string) $parent->getId(),
                'type' => $parent->getType()->value,
                'name' => $parent->getName(),
            ] : null,
            'client_profile' => $folder->getType() === WorkFolderType::CLIENT ? [
                'id' => (string) $folder->getId(),
                'name' => $folder->getName(),
                'website' => $folder->getClientWebsite(),
                'industry' => $folder->getClientIndustry(),
                'summary' => $folder->getSummary(),
                'primary_need' => $folder->getClientPrimaryNeed(),
                'brand_kit' => \WorkFolder\Domain\ValueObjects\WorkFolderBrandKit::forScreen($folder->getBrandKit()),
                'monthly_budget' => $folder->getMonthlyCreditBudget(),
            ] : null,
            'href' => '/app/work-folders/' . (string) $folder->getId(),
            'created_at' => new DateTimeResource($folder->getCreatedAt()),
            'updated_at' => new DateTimeResource($folder->getUpdatedAt()),
            'workspace' => $folder->getWorkspace()->getId(),
            'owner' => $folder->getOwner()
                ? new UserResource($folder->getOwner())
                : null,
        ];

        if ($this->stats !== null) {
            $data['stats'] = [
                'children_count' => (int) ($this->stats['children_count'] ?? 0),
                'open_tasks_count' => (int) ($this->stats['open_tasks_count'] ?? 0),
                'memory_count' => (int) ($this->stats['memory_count'] ?? 0),
                'links_count' => (int) ($this->stats['links_count'] ?? 0),
                'contacts_count' => (int) ($this->stats['contacts_count'] ?? 0),
                'last_activity_at' => new DateTimeResource($this->stats['last_activity_at'] ?? null),
            ];
        }

        $data += $this->resourceAccessEnvelope($folder);

        return $data;
    }

    private function typeLabel(WorkFolderType $type): string
    {
        return match ($type) {
            WorkFolderType::CLIENT => p__('input-value', 'Client folder'),
            WorkFolderType::PROJECT => p__('input-value', 'Project folder'),
        };
    }

    private function statusLabel(WorkFolderStatus $status): string
    {
        return match ($status) {
            WorkFolderStatus::ACTIVE => p__('input-value', 'Active'),
            WorkFolderStatus::ARCHIVED => p__('input-value', 'In archive'),
        };
    }
}
