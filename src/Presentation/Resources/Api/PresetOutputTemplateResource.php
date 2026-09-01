<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Preset\Domain\Entities\PresetOutputTemplateEntity;

class PresetOutputTemplateResource implements JsonSerializable
{
    public function __construct(
        private PresetOutputTemplateEntity $template,
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $template = $this->template;
        $file = $template->getFile();

        return [
            'object' => 'preset_output_template',
            'id' => $template->getId(),
            'title' => $template->getTitle(),
            'format' => $template->getFormat(),
            'is_default' => $template->isDefault(),
            'created_at' => new DateTimeResource($template->getCreatedAt()),
            'updated_at' => new DateTimeResource($template->getUpdatedAt()),
            'file' => [
                'id' => $file->getId(),
                'name' => basename($file->getObjectKey()->value),
                'extension' => $file->getExtension(),
                'size' => $file->getSize()->value,
                'url' => $file->getUrl()->value,
            ],
        ];
    }
}
