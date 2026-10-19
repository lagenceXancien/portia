<?php

declare(strict_types=1);

namespace Microsoft\Application\CommandHandlers;

use DateTimeImmutable;
use DomainException;
use Microsoft\Application\Commands\StartEnterpriseOnboardingCommand;
use Microsoft\Application\Onboarding\OnboardingPolicy;
use Microsoft\Domain\Entities\EnterpriseOnboardingDraftEntity;
use Microsoft\Domain\Repositories\EnterpriseOnboardingRepositoryInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;

final readonly class StartEnterpriseOnboardingCommandHandler
{
    public function __construct(
        private EnterpriseOnboardingRepositoryInterface $drafts,
        private OnboardingPolicy $policy,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function handle(
        StartEnterpriseOnboardingCommand $command,
    ): EnterpriseOnboardingDraftEntity {
        $this->policy->assertOperator($command->workspace, $command->operator);
        $existing = $this->drafts->findForWorkspaceAndTenant(
            $command->workspace->getId(),
            $command->tenantId,
        );
        if ($existing !== null) {
            $existing->expire(new DateTimeImmutable());
            if (in_array($existing->getState()->value, ['expired', 'cancelled'], true)) {
                $existing->retry(new DateTimeImmutable('+24 hours'));
            }

            // Browser retries resume a controlled onboarding instead of producing a 500.
            return $existing;
        }

        $draft = new EnterpriseOnboardingDraftEntity(
            $command->workspace,
            $command->operator,
            $command->tenantId,
            $command->channel,
            new DateTimeImmutable('+24 hours'),
        );
        $draft->invite();
        $this->drafts->add($draft);
        $this->audit?->recordBestEffort(
            'microsoft.onboarding_started',
            'success',
            'user',
            (string) $command->operator->getId(),
            'microsoft_onboarding',
            (string) $draft->getId(),
            (string) $command->workspace->getId(),
            ['channel' => $command->channel->value],
        );

        return $draft;
    }
}
