<?php

declare(strict_types=1);

namespace Microsoft\Application\Commands;

use Microsoft\Application\CommandHandlers\StartEnterpriseOnboardingCommandHandler;
use Microsoft\Domain\ValueObjects\EnterpriseOnboardingChannel;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Handler(StartEnterpriseOnboardingCommandHandler::class)]
final readonly class StartEnterpriseOnboardingCommand
{
    public MicrosoftTenantId $tenantId;

    public function __construct(
        public WorkspaceEntity $workspace,
        public UserEntity $operator,
        string|MicrosoftTenantId $tenantId,
        public EnterpriseOnboardingChannel $channel,
    ) {
        $this->tenantId = is_string($tenantId)
            ? new MicrosoftTenantId($tenantId)
            : $tenantId;
    }
}
