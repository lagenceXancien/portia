<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Whether a workspace may import web pages into a work folder.
 *
 * Mirrors WatchFeatureGate: the platform switch and the plan entitlement are
 * both required, and a workspace is optional so a caller without one still
 * gets the platform-level answer. The provider key is part of the question
 * here because an import with no provider configured cannot do anything.
 */
final class WebImportFeatureGate
{
    /**
     * A missing switch means the instance predates the option. Preserve the
     * historically available import whenever its provider is configured.
     */
    public function __construct(
        private WebResearchProviderInterface $provider,
        #[Inject('option.features.tools.web_import.is_enabled')]
        private ?bool $enabled = null,
    ) {
    }

    public function assertEnabled(?WorkspaceEntity $workspace = null): void
    {
        if (!$this->provider->isConfigured()) {
            throw new HttpException(
                'Web import isn’t configured on this instance.',
                StatusCode::SERVICE_UNAVAILABLE,
                errorCode: 'web_import_unavailable',
            );
        }

        if (!$this->isEnabledFor($workspace)) {
            throw new HttpException(
                'Web import is turned off.',
                StatusCode::NOT_FOUND,
                errorCode: 'web_import_feature_disabled',
            );
        }
    }

    public function isEnabledFor(?WorkspaceEntity $workspace = null): bool
    {
        // Never set apart from never saved: an operator who switched it off
        // is obeyed, an instance upgraded from before the switch existed is
        // not silently stripped of the feature.
        if ($this->enabled === false) {
            return false;
        }
        if (!$workspace instanceof WorkspaceEntity) {
            return true;
        }

        return (bool) ($workspace
            ->getSubscription()
            ?->getPlan()
            ?->getConfig()
            ?->tools['web_import'] ?? true);
    }
}
