<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use JsonSerializable;
use Override;

/**
 * Whether someone checked by hand that a connector is the vendor's own and
 * works -- the tick next to its name. Set by the catalogue for the servers
 * we reviewed, and by the administrator for any other.
 */
enum Verification: int implements JsonSerializable
{
    case UNVERIFIED = 0;
    case VERIFIED = 1;

    #[Override]
    public function jsonSerialize(): int
    {
        return $this->value;
    }
}
