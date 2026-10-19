<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Views;

use JsonSerializable;
use Override;

/**
 * A connector interface ready to draw: its HTML, and what it may reach.
 *
 * The HTML is the server's, untrusted, and only ever put into a sandboxed
 * frame. The domain lists are the server's declaration after filtering, and
 * become the frame's Content Security Policy.
 */
final class InterfaceDocument implements JsonSerializable
{
    /**
     * @param array<string,list<string>> $csp connectDomains,
     *  resourceDomains, frameDomains and baseUriDomains.
     * @param array{clipboardWrite?:object} $permissions
     */
    public function __construct(
        public readonly string $html,
        public readonly array $csp,
        public readonly array $permissions,
        public readonly ?bool $prefersBorder,
    ) {
    }

    /** @return array<string,mixed> */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'html' => $this->html,
            'csp' => $this->csp,
            'permissions' => (object) $this->permissions,
            'prefers_border' => $this->prefersBorder,
        ];
    }
}
