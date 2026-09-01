<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Dataset\Domain\Entities\LinkUnitEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

class LinkUnitResource implements JsonSerializable
{
    public function __construct(
        private LinkUnitEntity $unit,
        private array $extend = []
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $u = $this->unit;

        $data = [
            'object' => 'link_unit',
            'id' => $u->getId(),
            'title' => $u->getTitle(),
            'cost' => $u->getCost(),
            'created_at' => new DateTimeResource($u->getCreatedAt()),
            'updated_at' => new DateTimeResource($u->getUpdatedAt()),
            'author' => $u->getUser()
                ? new AuthorResource($u->getUser())
                : null,
            'visibility' => $u->getVisibility(),
            'url' => $u->getUrl()
        ];

        return $data;
    }
}
