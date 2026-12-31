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

    /** @SuppressWarnings(PHPMD.StaticAccess) a JSON resource has no constructor injection */
    #[Override]
    public function jsonSerialize(): array
    {
        $v = $this->video;
        $preset = new GenerationPresetResource($v);
        $hidden = $preset->isRecipeHidden();
        $output = $v->getOutputFile();
        $viewer = AccessSerializationContext::viewer();
        $routable = MediaDownloadName::routable($v, $viewer);
        // A video of a Studio batch ends in its rank, as the batch's images do (#718).
        $name = $output
            ? MediaDownloadName::of($v, $output, MediaDownloadName::rank($v, $output), $viewer)
            : null;
        $cover = $v->getCoverImage();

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
                    $routable ? MediaDownloadName::url($v, $output) : null,
                )
                : null,
            'download_name' => $name,
            // Downloaded under the creation's name too, « cover » in the rank's place.
            'cover_image' => $cover
                ? new ImageFileResource(
                    $cover,
                    null,
                    MediaDownloadName::of($v, $cover, null, $viewer, null, true),
                    $routable ? MediaDownloadName::url($v, $cover) : null,
                )
                : null,
            'user' => new UserResource($v->getUser()),
            'meta' => LibraryItemMetaResourceFilter::publicMeta($v->getMeta()),
            ...$this->resourceAccessEnvelope($v),
        ];
    }
}
