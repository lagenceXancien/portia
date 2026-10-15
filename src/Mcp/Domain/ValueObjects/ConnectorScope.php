<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use JsonSerializable;
use Override;

/**
 * Who a connector belongs to.
 *
 * A catalogue connector is curated -- added by the administrator or
 * registered by a plugin -- and offered to every workspace its plan allows.
 * A workspace connector is one a workspace added itself by URL. Both are the
 * same kind of row, so a custom server gets exactly the same pages,
 * permissions and sync as a curated one.
 */
enum ConnectorScope: string implements JsonSerializable
{
    case CATALOGUE = 'catalogue';
    case WORKSPACE = 'workspace';

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
