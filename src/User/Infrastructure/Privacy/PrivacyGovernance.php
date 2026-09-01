<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use User\Application\Privacy\PrivacyGovernanceDecision;

final class PrivacyGovernance
{
    public function __construct(
        private EntityManagerInterface $em,
        private ?bool $enabledOverride = null,
        private ?string $policyVersionOverride = null,
        private ?string $externalAttestationOverride = null,
        private ?string $externalAttestationFileOverride = null,
    ) {
    }

    public function decision(string $subjectDigest): PrivacyGovernanceDecision
    {
        $policyVersion = $this->policyVersion();
        $configured = $this->executionEnabled()
            && $policyVersion !== null
            && $this->externalAttestationIsValid();

        if (!$this->tablesReady()) {
            return new PrivacyGovernanceDecision(false, false, $policyVersion);
        }

        $hold = (bool) $this->em->getConnection()->fetchOne(
            'SELECT 1 FROM privacy_legal_hold'
            . ' WHERE subject_digest = ? AND is_active = 1'
            . ' AND (expires_at IS NULL OR expires_at > ?) LIMIT 1',
            [$subjectDigest, (new DateTimeImmutable())->format('Y-m-d H:i:s')]
        );

        return new PrivacyGovernanceDecision(
            $configured && !$hold,
            $hold,
            $policyVersion
        );
    }

    public function executionIsConfigured(): bool
    {
        return $this->tablesReady()
            && $this->executionEnabled()
            && $this->policyVersion() !== null
            && $this->externalAttestationIsValid();
    }

    private function tablesReady(): bool
    {
        return $this->em->getConnection()->createSchemaManager()->tablesExist([
            'privacy_erasure_request',
            'privacy_erasure_outbox',
            'privacy_erasure_asset',
            'privacy_legal_hold',
        ]);
    }

    private function executionEnabled(): bool
    {
        if ($this->enabledOverride !== null) {
            return $this->enabledOverride;
        }

        return filter_var(
            $this->environment('PRIVACY_ERASURE_ENABLED', 'false'),
            FILTER_VALIDATE_BOOL
        );
    }

    private function policyVersion(): ?string
    {
        $value = $this->policyVersionOverride
            ?? $this->environment('PRIVACY_RETENTION_POLICY_VERSION', '');
        $value = trim($value);

        return preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $value) === 1
            ? $value
            : null;
    }

    private function externalAttestationIsValid(): bool
    {
        $expected = $this->externalAttestationOverride
            ?? $this->environment(
                'PRIVACY_EXTERNAL_ERASURE_ATTESTATION_SHA256',
                ''
            );
        $expected = strtolower(trim($expected));
        if (preg_match('/\A[0-9a-f]{64}\z/', $expected) !== 1) {
            return false;
        }

        $path = $this->externalAttestationFileOverride
            ?? $this->environment(
                'PRIVACY_EXTERNAL_ERASURE_ATTESTATION_FILE',
                ''
            );
        $path = trim($path);
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            return false;
        }

        $actual = hash_file('sha256', $path);
        return is_string($actual) && hash_equals($expected, $actual);
    }

    private function environment(string $name, string $default): string
    {
        if (function_exists('env')) {
            return (string) env($name, $default);
        }

        $value = getenv($name);
        return $value === false ? $default : (string) $value;
    }
}
