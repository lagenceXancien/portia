<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Sync;

use JsonSerializable;
use Mcp\Domain\ValueObjects\AuthMode;
use Mcp\Domain\ValueObjects\OAuthClientSource;
use Override;

/**
 * What checking a server before adding it found, step by step -- shown to
 * the person adding it so a server that does not work says where it
 * stopped.
 */
final class ProbeReport implements JsonSerializable
{
    /** @var list<array{step:string,ok:bool,detail:string|null}> */
    private array $steps = [];

    public bool $found = false;

    /** The sign-in the server appears to need; null if that is unknown. */
    public ?AuthMode $auth = null;

    /** How a client ID would be obtained; null without OAuth. */
    public ?OAuthClientSource $clientSource = null;

    /** True when OAuth is needed but no client ID can be obtained automatically. */
    public bool $clientIdRequired = false;

    public ?string $serverName = null;
    public ?string $message = null;

    public function step(string $step, bool $ok, ?string $detail = null): self
    {
        $this->steps[] = ['step' => $step, 'ok' => $ok, 'detail' => $detail];
        return $this;
    }

    /** @return list<array{step:string,ok:bool,detail:string|null}> */
    public function steps(): array
    {
        return $this->steps;
    }

    /** @return array<string,mixed> */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'found' => $this->found,
            'auth' => $this->auth,
            'client_source' => $this->clientSource,
            'client_id_required' => $this->clientIdRequired,
            'server_name' => $this->serverName,
            'message' => $this->message,
            'steps' => $this->steps,
        ];
    }
}
