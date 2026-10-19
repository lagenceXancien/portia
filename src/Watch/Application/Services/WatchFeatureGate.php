<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WatchFeatureGate
{
    private bool $enabled;

    public function __construct(
        #[Inject('option.features.tools.web_monitor.is_enabled')]
        mixed $enabled = null,
    ) {
        $this->enabled = (bool) ($enabled ?? false);
    }

    /**
     * The module needs both the platform switch and the plan entitlement.
     */
    public function assertEnabled(?WorkspaceEntity $workspace = null): void
    {
        if (!$this->isEnabledFor($workspace)) {
            throw new HttpException(
                'The Watch module is disabled.',
                StatusCode::NOT_FOUND,
                errorCode: 'watch_feature_disabled',
            );
        }
    }

    public function isEnabledFor(?WorkspaceEntity $workspace = null): bool
    {
        if (!$this->enabled) {
            return false;
        }
        if (!$workspace instanceof WorkspaceEntity) {
            return false;
        }

        return $workspace
            ->getSubscription()
            ?->getPlan()
            ?->getConfig()
            ?->watch
            ?->isEnabled ?? false;
    }
}
