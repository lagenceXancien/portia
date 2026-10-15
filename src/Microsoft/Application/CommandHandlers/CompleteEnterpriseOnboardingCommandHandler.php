<?php

declare(strict_types=1);

namespace Microsoft\Application\CommandHandlers;

use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Microsoft\Application\Commands\CompleteEnterpriseOnboardingCommand;
use Microsoft\Application\Onboarding\OnboardingPolicy;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Repositories\EnterpriseOnboardingRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Easy\Container\Attributes\Inject;
use Microsoft\Application\Security\MicrosoftApplicationRegistrationPolicy;

final readonly class CompleteEnterpriseOnboardingCommandHandler
{
    public function __construct(
        private EnterpriseOnboardingRepositoryInterface $drafts,
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private OnboardingPolicy $policy,
        private EntityManagerInterface $em,
        private ?SecurityAuditTrail $audit = null,
        private ?MicrosoftApplicationRegistrationPolicy $registrationPolicy = null,
        #[Inject('option.microsoft.graph.is_enabled')]
        private bool $graphEnabled = false,
        #[Inject('option.microsoft.sso.client_id')]
        private ?string $ssoClientId = null,
        #[Inject('option.microsoft.graph.delegated.client_id')]
        private ?string $delegatedClientId = null,
        #[Inject('option.microsoft.graph.service.client_id')]
        private ?string $serviceClientId = null,
    ) {
    }

    public function handle(
        CompleteEnterpriseOnboardingCommand $command,
    ): MicrosoftTenantConnectionEntity {
        $this->policy->assertOperator($command->workspace, $command->operator);
        $draft = $this->drafts->findForWorkspaceAndId(
            $command->workspace->getId(),
            $command->draftId,
        );
        if ($draft === null) {
            throw new DomainException('Enterprise onboarding was not found.');
        }
        $this->policy->assertCompletion(
            $draft,
            $command->consent,
            $command->freshClaims,
        );

        $connection = $this->em->wrapInTransaction(function () use (
            $draft,
            $command,
        ): MicrosoftTenantConnectionEntity {
            $draft->recordConsent($command->consent->tenantId);
            $draft->verify(
                $command->freshClaims->tenantId,
                $command->freshClaims->objectId,
            );
            $connection = $this->connections->findForWorkspaceAndTenant(
                $command->workspace->getId(),
                $draft->getExpectedTenantId(),
            );
            if ($connection === null) {
                $connection = new MicrosoftTenantConnectionEntity(
                    $command->workspace,
                    $draft->getExpectedTenantId(),
                );
                $this->connections->add($connection);
            }
            $connection->activate();
            if ($this->graphEnabled) {
                $ids = ($this->registrationPolicy ?? new MicrosoftApplicationRegistrationPolicy())->validate(
                    $this->ssoClientId ?? '',
                    $this->delegatedClientId ?? '',
                    $this->serviceClientId ?? '',
                );
                $connection->configureGraphApplications(
                    $ids['sso'],
                    $ids['delegated'],
                    $ids['service'],
                );
            }
            $draft->activate();

            return $connection;
        });

        $this->audit?->recordBestEffort(
            'microsoft.onboarding_activated',
            'success',
            'user',
            (string) $command->operator->getId(),
            'microsoft_connection',
            (string) $connection->getId(),
            (string) $command->workspace->getId(),
            ['channel' => $draft->getChannel()->value],
        );

        return $connection;
    }
}
