<?php

declare(strict_types=1);

namespace Microsoft\Application\CommandHandlers;

use DomainException;
use Microsoft\Application\Commands\CancelEnterpriseOnboardingCommand;
use Microsoft\Application\Onboarding\OnboardingPolicy;
use Microsoft\Domain\Entities\EnterpriseOnboardingDraftEntity;
use Microsoft\Domain\Repositories\EnterpriseOnboardingRepositoryInterface;

final readonly class CancelEnterpriseOnboardingCommandHandler
{
    public function __construct(
        private EnterpriseOnboardingRepositoryInterface $drafts,
        private OnboardingPolicy $policy,
    ) {
    }

    public function handle(
        CancelEnterpriseOnboardingCommand $command,
    ): EnterpriseOnboardingDraftEntity {
        $this->policy->assertOperator($command->workspace, $command->operator);
        $draft = $this->drafts->findForWorkspaceAndId(
            $command->workspace->getId(),
            $command->draftId,
        );
        if ($draft === null) {
            throw new DomainException('Enterprise onboarding was not found.');
        }
        $draft->cancel();

        return $draft;
    }
}
