<?php

declare(strict_types=1);

namespace Microsoft\Application\Commands;

use Microsoft\Application\CommandHandlers\CompleteEnterpriseOnboardingCommandHandler;
use Microsoft\Application\Onboarding\MicrosoftAdminConsentEvidence;
use Microsoft\Application\Security\MicrosoftOidcClaims;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Handler(CompleteEnterpriseOnboardingCommandHandler::class)]
final readonly class CompleteEnterpriseOnboardingCommand
{
    public Id $draftId;

    public function __construct(
        public WorkspaceEntity $workspace,
        public UserEntity $operator,
        string|Id $draftId,
        public MicrosoftAdminConsentEvidence $consent,
        public MicrosoftOidcClaims $freshClaims,
    ) {
        $this->draftId = is_string($draftId) ? new Id($draftId) : $draftId;
    }
}
