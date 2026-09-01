<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

use RuntimeException;
use User\Application\Privacy\PrivacyErasureStep;

final class PrivacyErasureExecutor
{
    public function __construct(
        private PrivacyErasureStore $store,
        private PrivacyErasureAssetStore $assets,
        private PrivacyGovernance $governance,
        private PrivacySubscriptionCanceller $subscriptions,
        private PrivacyStorageEraser $storage,
        private PrivacyDatabaseEraser $database,
    ) {
    }

    public function execute(
        string $requestId,
        PrivacyErasureStep $step
    ): void {
        $userId = $step === PrivacyErasureStep::FINALIZE
            ? null
            : $this->store->userId($requestId);

        match ($step) {
            PrivacyErasureStep::GOVERNANCE =>
                $this->assertGovernance($requestId),
            PrivacyErasureStep::CANCEL_SUBSCRIPTIONS =>
                $this->cancelSubscriptions($requestId, (string) $userId),
            PrivacyErasureStep::DELETE_EMBEDDINGS =>
                $this->storage->deleteEmbeddings($requestId),
            PrivacyErasureStep::DELETE_FILES =>
                $this->storage->deleteFiles($requestId),
            PrivacyErasureStep::DELETE_PRIVATE_DATA =>
                $this->deletePrivateData($requestId, (string) $userId),
            PrivacyErasureStep::ANONYMIZE_SHARED_AND_SUBJECT =>
                $this->anonymize($requestId, (string) $userId),
            PrivacyErasureStep::FINALIZE => $this->store->finalize($requestId),
        };
    }

    private function assertGovernance(string $requestId): void
    {
        $decision = $this->governance->decision(
            $this->store->subjectDigest($requestId)
        );
        if (!$decision->allowed) {
            throw new RuntimeException('Privacy governance blocks erasure.');
        }
    }

    private function cancelSubscriptions(
        string $requestId,
        string $userId
    ): void {
        $count = $this->subscriptions->cancelForUserId($userId);
        if ($count > 0) {
            $this->assets->incrementCounters(
                $requestId,
                ['subscriptions_cancelled' => $count]
            );
        }
    }

    private function deletePrivateData(
        string $requestId,
        string $userId
    ): void {
        $this->assets->incrementCounters(
            $requestId,
            $this->database->deletePrivateData($requestId, $userId)
        );
    }

    private function anonymize(
        string $requestId,
        string $userId
    ): void {
        $this->assets->incrementCounters(
            $requestId,
            $this->database->anonymizeSubject($requestId, $userId)
        );
    }
}
