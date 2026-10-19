<?php

declare(strict_types=1);

namespace Mcp\Application\Commands;

use Mcp\Application\CommandHandlers\ProbeServerCommandHandler;
use Mcp\Domain\ValueObjects\ServerUrl;
use SensitiveParameter;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

/**
 * Check a server before adding it. Stores nothing.
 */
#[Handler(ProbeServerCommandHandler::class)]
class ProbeServerCommand
{
    public ServerUrl $url;

    /** @var array<string,string> */
    public array $headers = [];

    public function __construct(string|ServerUrl $url)
    {
        $this->url = $url instanceof ServerUrl ? $url : new ServerUrl($url);
    }

    /**
     * @param array<string,string> $headers
     */
    public function setHeaders(#[SensitiveParameter] array $headers): self
    {
        $this->headers = $headers;
        return $this;
    }
}
