<?php

declare(strict_types=1);

namespace Mcp\Application\Commands;

use Mcp\Application\CommandHandlers\UpdateConnectorCommandHandler;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\ValueObjects\AuthMode;
use Mcp\Domain\ValueObjects\ClientId;
use Mcp\Domain\ValueObjects\ConnectorLinks;
use Mcp\Domain\ValueObjects\Description;
use Mcp\Domain\ValueObjects\HeaderSpecs;
use Mcp\Domain\ValueObjects\IconUrl;
use Mcp\Domain\ValueObjects\MaxTools;
use Mcp\Domain\ValueObjects\Name;
use Mcp\Domain\ValueObjects\OAuthScopes;
use Mcp\Domain\ValueObjects\Publisher;
use Mcp\Domain\ValueObjects\ServerUrl;
use Mcp\Domain\ValueObjects\Status;
use Mcp\Domain\ValueObjects\Tagline;
use Mcp\Domain\ValueObjects\ToolPreview;
use Mcp\Domain\ValueObjects\Verification;
use SensitiveParameter;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

/**
 * Change a connector. Every field left null stays as it is.
 */
#[Handler(UpdateConnectorCommandHandler::class)]
class UpdateConnectorCommand
{
    public Id|ConnectorEntity $connector;

    public ?Name $name = null;
    public ?ServerUrl $serverUrl = null;
    public ?AuthMode $authMode = null;
    public ?Description $description = null;
    public ?Tagline $tagline = null;

    /** Null keeps them; an empty value asks for what the server lists. */
    public ?OAuthScopes $oauthScopes = null;
    public ?Publisher $publisher = null;
    public ?ConnectorLinks $links = null;
    public ?ToolPreview $toolPreview = null;
    public ?Verification $verification = null;

    /** A connector category. */
    public ?Id $categoryId = null;
    public bool $removeCategory = false;
    public ?IconUrl $iconUrl = null;
    public ?HeaderSpecs $headerSpecs = null;
    public ?MaxTools $maxTools = null;
    public ?Status $status = null;

    /** An empty client ID switches back to automatic registration. */
    public ?ClientId $oauthClientId = null;

    /** Null keeps the stored secret; an empty string removes it. */
    public ?string $oauthClientSecret = null;

    /** @var array<string,string>|null Null keeps them; [] removes them. */
    public ?array $sharedHeaders = null;

    public function __construct(string|Id|ConnectorEntity $connector)
    {
        $this->connector = is_string($connector) ? new Id($connector) : $connector;
    }

    public function setName(string|Name $name): self
    {
        $this->name = $name instanceof Name ? $name : new Name($name);
        return $this;
    }

    public function setServerUrl(string|ServerUrl $url): self
    {
        $this->serverUrl = $url instanceof ServerUrl ? $url : new ServerUrl($url);
        return $this;
    }

    public function setAuthMode(string|AuthMode $mode): self
    {
        $this->authMode = $mode instanceof AuthMode ? $mode : AuthMode::from($mode);
        return $this;
    }

    public function setDescription(null|string|Description $description): self
    {
        $this->description = $description instanceof Description ? $description : new Description($description);
        return $this;
    }

    public function setIconUrl(null|string|IconUrl $iconUrl): self
    {
        $this->iconUrl = $iconUrl instanceof IconUrl ? $iconUrl : new IconUrl($iconUrl);
        return $this;
    }

    /**
     * @param HeaderSpecs|iterable<array{name?:mixed,required?:mixed}> $specs
     */
    public function setHeaderSpecs(HeaderSpecs|iterable $specs): self
    {
        $this->headerSpecs = $specs instanceof HeaderSpecs ? $specs : new HeaderSpecs($specs);
        return $this;
    }

    public function setMaxTools(null|int|MaxTools $maxTools): self
    {
        $this->maxTools = $maxTools instanceof MaxTools ? $maxTools : new MaxTools($maxTools);
        return $this;
    }

    public function setStatus(int|Status $status): self
    {
        $this->status = $status instanceof Status ? $status : Status::from($status);
        return $this;
    }

    public function setOAuthClient(
        null|string|ClientId $clientId,
        #[SensitiveParameter]
        ?string $secret = null,
    ): self {
        $this->oauthClientId = $clientId instanceof ClientId ? $clientId : new ClientId($clientId);
        $this->oauthClientSecret = $secret;
        return $this;
    }

    /**
     * @param array<string,string> $headers
     */
    public function setSharedHeaders(#[SensitiveParameter] array $headers): self
    {
        $this->sharedHeaders = $headers;
        return $this;
    }

    public function setOAuthScopes(null|string|OAuthScopes $scopes): self
    {
        $this->oauthScopes = $scopes instanceof OAuthScopes ? $scopes : new OAuthScopes($scopes);
        return $this;
    }

    public function setTagline(null|string|Tagline $tagline): self
    {
        $this->tagline = $tagline instanceof Tagline ? $tagline : new Tagline($tagline);
        return $this;
    }

    public function setPublisher(?string $name, ?string $url = null): self
    {
        $this->publisher = new Publisher($name, $url);
        return $this;
    }

    /**
     * @param ConnectorLinks|array<string,mixed> $links
     */
    public function setLinks(ConnectorLinks|array $links): self
    {
        $this->links = $links instanceof ConnectorLinks ? $links : new ConnectorLinks($links);
        return $this;
    }

    /**
     * @param ToolPreview|iterable<mixed> $names
     */
    public function setToolPreview(ToolPreview|iterable $names): self
    {
        $this->toolPreview = $names instanceof ToolPreview ? $names : new ToolPreview($names);
        return $this;
    }

    public function setVerification(int|Verification $verification): self
    {
        $this->verification = $verification instanceof Verification
            ? $verification : Verification::from($verification);
        return $this;
    }

    /** Null or an empty string files the connector under no category. */
    public function setCategory(null|string|Id $category): self
    {
        if ($category === null || $category === '') {
            $this->categoryId = null;
            $this->removeCategory = true;
            return $this;
        }

        $this->categoryId = $category instanceof Id ? $category : new Id($category);
        $this->removeCategory = false;
        return $this;
    }
}
