<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Microsoft\Application\Governance\SharePointFolderGate;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;

/**
 * Asks SharePoint ahead of time who may open the bound folders (AX Brain
 * and SharePoint, lot 4), so that lists find the answers ready. A budget
 * of questions per cron tick, the most used folders first.
 *
 * @SuppressWarnings(PHPMD.UnusedFormalParameter) the cron hands its event to every listener
 */
final class WarmSharePointFolderAccess
{
    private const DEFAULT_BATCH = 40;

    public function __construct(
        private SharePointBindingRepositoryInterface $bindings,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private SharePointFolderGate $gate,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        try {
            $this->warm(max(1, (int) (env('SHAREPOINT_FOLDER_WARMUP_BATCH') ?: self::DEFAULT_BATCH)));
        } catch (Throwable $error) {
            $this->logger?->error('sharepoint_folder_access_warmup_failed', ['error_class' => $error::class]);
        }
    }

    public function warm(int $budget): int
    {
        $asked = 0;
        foreach ($this->bindings->listActive($budget) as $binding) {
            $connection = $binding->getSite()->getConnection();
            $workspaceId = $binding->getWorkspace()->getId();
            $identities = $this->identities->listForWorkspaceConnection($workspaceId, $connection->getId());
            foreach ($identities as $identity) {
                if ($asked >= $budget) {
                    return $asked;
                }
                $user = $identity->getUser();
                if ($user instanceof UserEntity && $identity->isActive()) {
                    $this->gate->decision($user, $binding, PHP_INT_MAX);
                    $asked++;
                }
            }
        }

        return $asked;
    }
}
