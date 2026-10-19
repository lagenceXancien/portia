<?php

declare(strict_types=1);

namespace Mcp\Domain\Services;

use Mcp\Domain\ValueObjects\Annotations;
use Mcp\Domain\ValueObjects\ToolGroup;

/**
 * Sorts a tool into the group it is listed under on the permissions page.
 *
 * From the server's own annotations, which are hints the server is free to
 * get wrong. Good enough to arrange a list; never a reason to trust a tool,
 * which is why every group starts at "ask".
 */
final class ToolGrouper
{
    public function group(Annotations $annotations): ToolGroup
    {
        if (!$annotations->hasBehaviourHints()) {
            return ToolGroup::OTHER;
        }

        if ($annotations->isReadOnly()) {
            return ToolGroup::READ_ONLY;
        }

        // Destructive unless the server says otherwise; an additive tool
        // that is not safe to repeat still changes things.
        return $annotations->isDestructive() || !$annotations->isIdempotent()
            ? ToolGroup::WRITE
            : ToolGroup::OTHER;
    }
}
