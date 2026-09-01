<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;

class VisualStudioSharedProjectResource implements JsonSerializable
{
    public function __construct(
        private VisualStudioProjectEntity $project
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $project = $this->project;
        $metadata = $project->getMetadata() ?? [];

        if (isset($metadata['read_only_share']) && is_array($metadata['read_only_share'])) {
            unset($metadata['read_only_share']['token']);
        }

        return [
            'object' => 'visual_studio_project_share',
            'id' => $project->getId(),
            'title' => $project->getTitle(),
            'flow' => $project->getFlow(),
            'metadata' => $metadata,
            'schema_version' => $project->getSchemaVersion(),
            'status' => $project->getStatus(),
            'created_at' => new DateTimeResource($project->getCreatedAt()),
            'updated_at' => new DateTimeResource($project->getUpdatedAt()),
            'read_only' => true,
        ];
    }
}
