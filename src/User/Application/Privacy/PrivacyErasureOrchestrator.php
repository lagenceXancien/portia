<?php

declare(strict_types=1);

namespace User\Application\Privacy;

use Shared\Infrastructure\Audit\SecurityAuditTrail;
use InvalidArgumentException;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\Privacy\PrivacyErasureExecutor;
use User\Infrastructure\Privacy\PrivacyErasureStore;
use User\Infrastructure\Privacy\PrivacyGovernance;
use User\Infrastructure\Privacy\PrivacyInventoryService;
use User\Infrastructure\Privacy\PrivacySubjectHasher;

final class PrivacyErasureOrchestrator implements
    PrivacyErasureOrchestratorInterface
{
    public function __construct(
        private PrivacyInventoryService $inventory,
        private PrivacySubjectHasher $hasher,
        private PrivacyGovernance $governance,
        private PrivacyErasureStore $store,
        private PrivacyErasureExecutor $executor,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function preview(UserEntity $user): PrivacyErasurePreview
    {
        return $this->inventory->preview($user);
    }

    public function request(
        UserEntity $user,
        ?UserEntity $actor = null,
        string $actorType = 'user',
    ): PrivacyErasureReceipt {
        $this->assertRequestActor($actor, $actorType);
        $digest = $this->hasher->forUser($user);
        $existing = $this->store->receiptByDigest($digest);
        if ($existing !== null) {
            $this->recordRequest(
                $user,
                $actor,
                $actorType,
                $existing,
                null,
            );
            return $existing;
        }

        $preview = $this->inventory->preview($user);
        $assets = $this->inventory->assets($user);
        $decision = $this->governance->decision($digest);

        $receipt = $this->store->createOrLoad(
            $user,
            $digest,
            $preview,
            $assets,
            $decision
        );
        $this->recordRequest(
            $user,
            $actor,
            $actorType,
            $receipt,
            $decision->policyVersion,
        );

        return $receipt;
    }

    public function status(UserEntity $user): ?PrivacyErasureReceipt
    {
        return $this->store->receiptByDigest(
            $this->hasher->forUser($user)
        );
    }

    public function process(string $requestId): PrivacyErasureReceipt
    {
        if (!$this->flushPendingStepAudits($requestId)) {
            return $this->store->receiptById($requestId);
        }

        $receipt = $this->store->receiptById($requestId);
        if ($receipt->status === PrivacyErasureStatus::COMPLETED) {
            return $receipt;
        }

        $decision = $this->governance->decision(
            $this->store->subjectDigest($requestId)
        );
        if (!$this->store->steps()->applyGovernance($requestId, $decision)) {
            $blockedStatus = $decision->legalHold
                ? PrivacyErasureStatus::HELD
                : PrivacyErasureStatus::BLOCKED;
            if ($receipt->status !== $blockedStatus) {
                $this->audit?->record(
                    $decision->legalHold
                        ? 'privacy.legal_hold'
                        : 'privacy.erasure',
                    $decision->legalHold ? 'blocked' : 'governance_blocked',
                    'system',
                    null,
                    'privacy_erasure',
                    $requestId,
                    metadata: ['policy_version' => $decision->policyVersion],
                );
            }
            return $this->store->receiptById($requestId);
        }

        $step = $this->store->steps()->claimNextStep($requestId);
        if ($step === null) {
            return $this->store->receiptById($requestId);
        }

        try {
            $this->executor->execute($requestId, $step);
        } catch (Throwable $error) {
            $failureCode = $this->errorCode($error);
            $this->store->steps()->failStep(
                $requestId,
                $step,
                $failureCode
            );
            $this->recordStepFailure($requestId, $step, $failureCode);

            return $this->store->receiptById($requestId);
        }

        // Completion is durable before audit delivery. The outbox keeps an
        // audit_pending marker so a ledger outage can never replay the
        // destructive operation.
        $this->store->steps()->completeStep($requestId, $step);
        $this->flushPendingStepAudits($requestId);

        return $this->store->receiptById($requestId);
    }

    /** @return list<PrivacyErasureReceipt> */
    public function processPending(int $limit = 10): array
    {
        $receipts = [];
        foreach ($this->store->steps()->runnableRequestIds($limit) as $requestId) {
            $receipts[] = $this->process($requestId);
        }
        return $receipts;
    }

    private function errorCode(Throwable $error): string
    {
        $class = $error::class;
        $separator = strrpos($class, '\\');
        $short = $separator === false
            ? $class
            : substr($class, $separator + 1);

        return substr(
            (string) preg_replace(
                '/[^a-z0-9_]/',
                '_',
                'step_' . strtolower($short)
            ),
            0,
            64
        );
    }

    private function flushPendingStepAudits(string $requestId): bool
    {
        while (
            ($step = $this->store->steps()->pendingStepAudit($requestId)) !== null
        ) {
            if ($this->audit !== null) {
                try {
                    $this->audit->record(
                        'privacy.erasure',
                        $step === PrivacyErasureStep::FINALIZE
                            ? 'completed'
                            : 'step_completed',
                        'system',
                        null,
                        'privacy_erasure',
                        $requestId,
                        metadata: ['step_code' => $step->value],
                    );
                } catch (Throwable) {
                    return false;
                }
            }

            $this->store->steps()->acknowledgeStepAudit($requestId, $step);
        }

        return true;
    }

    private function recordStepFailure(
        string $requestId,
        PrivacyErasureStep $step,
        string $failureCode,
    ): void {
        try {
            $this->audit?->record(
                'privacy.erasure',
                'step_failed',
                'system',
                null,
                'privacy_erasure',
                $requestId,
                metadata: [
                    'failure_code' => $failureCode,
                    'step_code' => $step->value,
                ],
            );
        } catch (Throwable) {
            // The execution failure remains durable in the erasure outbox.
        }
    }

    private function recordRequest(
        UserEntity $subject,
        ?UserEntity $actor,
        string $actorType,
        PrivacyErasureReceipt $receipt,
        ?string $policyVersion,
    ): void {
        $this->audit?->record(
            $receipt->status === PrivacyErasureStatus::HELD
                ? 'privacy.legal_hold'
                : 'privacy.erasure',
            $receipt->status->value,
            $actorType,
            match ($actorType) {
                'user' => (string) $subject->getId()->getValue(),
                'admin' => (string) $actor?->getId()->getValue(),
                default => null,
            },
            'account',
            (string) $subject->getId()->getValue(),
            metadata: [
                'policy_version' => $policyVersion,
                'status_code' => $receipt->status->value,
            ],
        );
    }

    private function assertRequestActor(
        ?UserEntity $actor,
        string $actorType,
    ): void {
        if (
            !in_array($actorType, ['user', 'admin', 'system'], true)
            || ($actorType === 'admin' && $actor === null)
            || ($actorType !== 'admin' && $actor !== null)
        ) {
            throw new InvalidArgumentException('Invalid erasure request actor.');
        }
    }
}
