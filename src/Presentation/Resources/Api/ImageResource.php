<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\ImageEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Presentation\Security\AccessSerializationContext;

class ImageResource implements JsonSerializable
{
    use Traits\TwigResource;
    use Traits\SerializesResourceAccess;
    use Traits\SerializesFavorite;

    public function __construct(private ImageEntity $image)
    {
    }

    /** @SuppressWarnings(PHPMD.StaticAccess) a JSON resource has no constructor injection */
    #[Override]
    public function jsonSerialize(): array
    {
        $i = $this->image;
        $preset = new GenerationPresetResource($i);
        $hidden = $preset->isRecipeHidden();
        $viewer = AccessSerializationContext::viewer();
        $outputs = $i->getOutputFiles();
        $routable = MediaDownloadName::routable($i, $viewer);
        // Only a batch has ranks: image 2 of 4 ends in _2, a single image has none.
        $names = [];
        foreach ($outputs as $index => $file) {
            $names[$index] = MediaDownloadName::of($i, $file, MediaDownloadName::rank($i, $file), $viewer);
        }

        return [
            'object' => 'image',
            'id' => $i->getId(),
            'model' => $hidden ? null : $i->getModel(),
            'visibility' => $i->getVisibility(),
            'is_temporary' => $i->isTemporary(),
            'expires_at' => new DateTimeResource($i->getExpiresAt()),
            'is_community' => $i->isSharedToCommunity(),
            'is_favorite' => $this->isFavoriteForViewer($i),
            'title' => $i->getTitle(),
            'cost' => $i->getCost(),
            'created_at' => new DateTimeResource($i->getCreatedAt()),
            'updated_at' => new DateTimeResource($i->getUpdatedAt()),
            'state' => $i->getState(),
            'progress' => $i->getProgress(),
            'params' => new GenerationParamsResource(
                $i->getRequestParams(),
                $preset->withheldKeys()
            ),
            'preset' => $preset,
            'input_files' => new InputFilesResource($i),
            'output_file' => $i->getOutputFile()
                ? new ImageFileResource(
                    $i->getOutputFile(),
                    null,
                    $names[0] ?? null,
                    $routable ? MediaDownloadName::url($i, $i->getOutputFile()) : null,
                )
                : null,
            'output_files' => array_map(
                static fn ($file, int $index) => new ImageFileResource(
                    $file,
                    null,
                    $names[$index],
                    $routable ? MediaDownloadName::url($i, $file) : null,
                ),
                $outputs,
                array_keys($outputs),
            ),
            'download_name' => $names[0] ?? null,
            'user' => new UserResource($i->getUser()),
            'meta' => LibraryItemMetaResourceFilter::publicMeta($i->getMeta()),
            ...$this->resourceAccessEnvelope($i),
        ];
    }
}
