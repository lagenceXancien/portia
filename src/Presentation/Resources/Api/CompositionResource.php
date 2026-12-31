<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\CompositionEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Presentation\Security\AccessSerializationContext;

class CompositionResource implements JsonSerializable
{
    use Traits\TwigResource;
    use Traits\SerializesResourceAccess;

    public function __construct(private CompositionEntity $composition) {}

    /** @SuppressWarnings(PHPMD.StaticAccess) a JSON resource has no constructor injection */
    #[Override]
    public function jsonSerialize(): array
    {
        $i = $this->composition;
        $cover = $i->getCoverImage();
        $viewer = AccessSerializationContext::viewer();

        return [
            'object' => 'composition',
            'id' => $i->getId(),
            'model' => $i->getModel(),
            'visibility' => $i->getVisibility(),
            'cost' => $i->getCost(),
            'created_at' => new DateTimeResource($i->getCreatedAt()),
            'updated_at' => new DateTimeResource($i->getUpdatedAt()),
            'params' => $i->getRequestParams(),
            'title' => $i->getTitle(),
            'lyrics' => $i->getLyrics(),
            'tags' => $i->getTags(),
            'user' => new UserResource($i->getUser()),
            'output_file' => new FileResource($i->getOutputFile()),
            // The cover downloads under the creation's name, « cover » in the
            // rank's place (#718); the sound keeps its stored file.
            'cover_image' => $cover
                ? new ImageFileResource(
                    $cover,
                    null,
                    MediaDownloadName::of($i, $cover, null, $viewer, null, true),
                    MediaDownloadName::routable($i, $viewer) ? MediaDownloadName::url($i, $cover) : null,
                )
                : null,
            // The viewer's rights, for the Library's menu (r14), as the other items carry them.
            ...$this->resourceAccessEnvelope($i),
        ];
    }
}
