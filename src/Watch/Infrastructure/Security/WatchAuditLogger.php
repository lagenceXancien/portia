<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Security;

use Psr\Log\LoggerInterface;
use User\Domain\Entities\UserEntity;
use Watch\Domain\Entities\WatchEntity;

final class WatchAuditLogger
{
    private const ALLOWED_CONTEXT = [
        'run_id', 'signal_id', 'alert_id', 'outcome', 'reason_code', 'channel', 'error_code',
    ];

    public function __construct(
        private LoggerInterface $logger,
        private SensitiveValueRedactor $redactor,
    ) {
    }

    /** @param array<string,mixed> $context */
    public function record(string $event, WatchEntity $watch, ?UserEntity $actor = null, array $context = []): void
    {
        $context = array_intersect_key($context, array_flip(self::ALLOWED_CONTEXT));
        $this->logger->info('watch.audit.' . preg_replace('/[^a-z0-9_.-]/i', '_', $event), $this->redactor->redact([
            'watch_id' => (string) $watch->getId(),
            'workspace_id' => (string) $watch->getWorkspace()->getId(),
            'folder_id' => (string) $watch->getFolder()->getId(),
            'actor_id' => $actor === null ? null : (string) $actor->getId(),
            ...$context,
        ]));
    }
}
