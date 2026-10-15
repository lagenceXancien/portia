<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

use JsonSerializable;
use Override;

/**
 * How the content of an artifact should be presented in the Canvas panel.
 */
enum ArtifactFormat: string implements JsonSerializable
{
    case MARKDOWN = 'markdown';
    case CODE = 'code';
    case HTML = 'html';
    case SVG = 'svg';

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
