<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Bindings;

use Application;

final class WatchBindings
{
    public function register(Application $app): void
    {
        $registrars = [
            new WatchExecutionRepositoryBindings(),
            new WatchContentRepositoryBindings(),
            new WatchEngagementRepositoryBindings(),
            new WatchAdmissionBindings(),
            new WatchProviderBindings(),
            new WatchIntelligenceBindings(),
            new WatchOrchestrationBindings(),
            new WatchEvidenceBindings(),
        ];
        foreach ($registrars as $registrar) {
            $registrar->register($app);
        }
    }
}
