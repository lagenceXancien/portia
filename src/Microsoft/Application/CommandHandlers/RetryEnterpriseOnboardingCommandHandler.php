<?php

declare(strict_types=1);

namespace Microsoft\Application\CommandHandlers;

use DateTimeImmutable;
use DomainException;
use Microsoft\Application\Commands\RetryEnterpriseOnboardingCommand;
use Microsoft\Application\Onboarding\OnboardingPolicy;
use Microsoft\Domain\Entities\EnterpriseOnboardingDraftEntity;
use Microsoft\Domain\Repositories\EnterpriseOnboardingRepositoryInterface;

final readonly class RetryEnterpriseOnboardingCommandHandler
{
    public function __construct(
        private EnterpriseOnboardingRepositoryInterface $drafts,
        private OnboardingPolicy $policy,
    ) {
    }

    public function handle(
        RetryEnterpriseOnboardingCommand $command,
    ): EnterpriseOnboardingDraftEntity {
        $this->policy->assertOperator($command->workspace, $command->operator);
        $draft = $this->drafts->findForWorkspaceAndId(
            $command->workspace->getId(),
            $command->draftId,
        );
        if ($draft === null) {
            throw new DomainException('Enterprise onboarding was not found.');
        }
        $draft->retry(new DateTimeImmutable('+24 hours'));

        return $draft;
    }
}
