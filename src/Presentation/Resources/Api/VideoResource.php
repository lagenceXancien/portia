<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\VideoEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Presentation\Security\AccessSerializationContext;

class VideoResource implements JsonSerializable
{
    use Traits\TwigResource;
    use Traits\SerializesResourceAccess;
    use Traits\SerializesFavorite;

    public function __construct(private VideoEntity $video)
    {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $v = $this->video;
        $preset = new GenerationPresetResource($v);
        $hidden = $preset->isRecipeHidden();
        $output = $v->getOutputFile();
        $viewer = AccessSerializationContext::viewer();
        // No rank: the position of a video in its batch is not recorded.
        $name = $output
            ? MediaDownloadName::of($v, $output, null, $viewer)
            : null;

        return [
            'object' => 'video',
            'id' => $v->getId(),
            'model' => $hidden ? null : $v->getModel(),
            'visibility' => $v->getVisibility(),
            'is_temporary' => $v->isTemporary(),
            'expires_at' => new DateTimeResource($v->getExpiresAt()),
            'is_community' => $v->isSharedToCommunity(),
            'is_favorite' => $this->isFavoriteForViewer($v),
            'title' => $v->getTitle(),
            'cost' => $v->getCost(),
            'created_at' => new DateTimeResource($v->getCreatedAt()),
            'updated_at' => new DateTimeResource($v->getUpdatedAt()),
            'state' => $v->getState(),
            'progress' => $v->getProgress(),
            'params' => new GenerationParamsResource(
                $v->getRequestParams(),
                $preset->withheldKeys()
            ),
            'preset' => $preset,
            'input_files' => new InputFilesResource($v),
            'output_file' => $output
                ? new FileResource(
                    $output,
                    null,
                    $name,
                    MediaDownloadName::routable($v, $viewer) ? MediaDownloadName::url($v, $output) : null,
                )
                : null,
            'download_name' => $name,
            'cover_image' => $v->getCoverImage() ? new ImageFileResource($v->getCoverImage()) : null,
            'user' => new UserResource($v->getUser()),
            'meta' => LibraryItemMetaResourceFilter::publicMeta($v->getMeta()),
            ...$this->resourceAccessEnvelope($v),
        ];
    }
}
