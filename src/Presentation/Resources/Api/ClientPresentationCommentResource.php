<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use ClientPresentation\Domain\Entities\ClientPresentationCommentEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

class ClientPresentationCommentResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private ClientPresentationCommentEntity $comment
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $comment = $this->comment;

        return [
            'object' => 'client_presentation_comment',
            'id' => $comment->getId(),
            'block_id' => $comment->getBlockId(),
            'asset_type' => $comment->getAssetType(),
            'asset_id' => $comment->getAssetId(),
            'author_name' => $comment->getAuthorName(),
            'author_email' => $comment->getAuthorEmail(),
            'message' => $comment->getMessage(),
            'status' => $comment->getStatus(),
            'created_at' => new DateTimeResource($comment->getCreatedAt()),
            'updated_at' => new DateTimeResource($comment->getUpdatedAt()),
            'resolved_at' => $comment->getResolvedAt()
                ? new DateTimeResource($comment->getResolvedAt())
                : null,
        ];
    }
}
