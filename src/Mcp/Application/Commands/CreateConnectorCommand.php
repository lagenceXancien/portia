<?php

declare(strict_types=1);

namespace Mcp\Application\Commands;

use Mcp\Application\CommandHandlers\CreateConnectorCommandHandler;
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
use Mcp\Domain\ValueObjects\Slug;
use Mcp\Domain\ValueObjects\Status;
use Mcp\Domain\ValueObjects\Tagline;
use Mcp\Domain\ValueObjects\ToolPreview;
use Mcp\Domain\ValueObjects\Verification;
use SensitiveParameter;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Add a connector: to a workspace, when a workspace is given, or to the
 * catalogue, when a slug is.
 */
#[Handler(CreateConnectorCommandHandler::class)]
class CreateConnectorCommand
{
    public Name $name;
    public ServerUrl $serverUrl;
    public AuthMode $authMode = AuthMode::NONE;

    /** Set for a catalogue connector; a workspace connector has none. */
    public ?Slug $slug = null;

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

    /** A hand-registered OAuth client; automatic registration otherwise. */
    public ?ClientId $oauthClientId = null;
    public ?string $oauthClientSecret = null;

    /**
     * Header values sent for every user of a catalogue connector.
     *
     * @var array<string,string>|null
     */
    public ?array $sharedHeaders = null;

    public null|Id|WorkspaceEntity $workspace = null;
    public null|Id|UserEntity $user = null;

    public function __construct(string|Name $name, string|ServerUrl $serverUrl)
    {
        $this->name = $name instanceof Name ? $name : new Name($name);
        $this->serverUrl = $serverUrl instanceof ServerUrl ? $serverUrl : new ServerUrl($serverUrl);
    }

    public function setAuthMode(string|AuthMode $mode): self
    {
        $this->authMode = $mode instanceof AuthMode ? $mode : AuthMode::from($mode);
        return $this;
    }

    public function setSlug(string|Slug $slug): self
    {
        $this->slug = $slug instanceof Slug ? $slug : new Slug($slug);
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
        string|ClientId $clientId,
        #[SensitiveParameter]
        ?string $secret = null,
    ): self {
        $this->oauthClientId = $clientId instanceof ClientId ? $clientId : new ClientId($clientId);
        $this->oauthClientSecret = $secret === '' ? null : $secret;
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

    public function setWorkspace(string|Id|WorkspaceEntity $workspace): self
    {
        $this->workspace = is_string($workspace) ? new Id($workspace) : $workspace;
        return $this;
    }

    public function setUser(string|Id|UserEntity $user): self
    {
        $this->user = is_string($user) ? new Id($user) : $user;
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
