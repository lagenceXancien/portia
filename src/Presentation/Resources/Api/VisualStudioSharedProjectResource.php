<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Presentation\Services\StoredFileUrlRewriter;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;

class VisualStudioSharedProjectResource implements JsonSerializable
{
    public function __construct(
        private VisualStudioProjectEntity $project,
        private ?StoredFileUrlRewriter $urls = null,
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

        // A visitor has no session: the media of the shared project are
        // reachable through URLs signed for the time of the visit (US-072).
        $flow = $project->getFlow();
        if ($this->urls !== null) {
            $flow = $this->urls->sign($flow);
            $metadata = $this->urls->sign($metadata);
        }

        return [
            'object' => 'visual_studio_project_share',
            'id' => $project->getId(),
            'title' => $project->getTitle(),
            'flow' => $flow,
            'metadata' => $metadata,
            'schema_version' => $project->getSchemaVersion(),
            'status' => $project->getStatus(),
            'created_at' => new DateTimeResource($project->getCreatedAt()),
            'updated_at' => new DateTimeResource($project->getUpdatedAt()),
            'read_only' => true,
        ];
    }
}
