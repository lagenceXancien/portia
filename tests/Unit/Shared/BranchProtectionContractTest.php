<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;

/**
 * US-151 / US-152: the branch protection prepared for main requires every
 * job the CI really runs, and the review policy says who validates what.
 */
final class BranchProtectionContractTest extends TestCase
{
    public function testPreparedProtectionRequiresEveryJobOfTheCi(): void
    {
        preg_match_all('/^    name: (.+)$/m', $this->read('.github/workflows/ci.yml'), $jobs);
        $required = array_column($this->rule('required_status_checks')['required_status_checks'], 'context');

        sort($jobs[1]);
        sort($required);

        self::assertGreaterThanOrEqual(9, count($required));
        self::assertSame($jobs[1], $required, 'A CI job was added or renamed: update .github/rulesets/main-protection.json');
    }

    public function testPreparedProtectionMatchesTheAuditPlan(): void
    {
        $ruleset = $this->ruleset();
        $review = $this->rule('pull_request');

        self::assertSame('active', $ruleset['enforcement']);
        self::assertSame(['refs/heads/main'], $ruleset['conditions']['ref_name']['include']);
        // Nobody bypasses the rules, administrators included.
        self::assertSame([], $ruleset['bypass_actors']);
        self::assertGreaterThanOrEqual(1, $review['required_approving_review_count']);
        self::assertTrue($review['require_code_owner_review']);
        self::assertTrue($review['dismiss_stale_reviews_on_push']);
        self::assertContains('non_fast_forward', array_column($ruleset['rules'], 'type'));
        self::assertContains('deletion', array_column($ruleset['rules'], 'type'));
    }

    public function testReviewPolicySaysWhoValidatesWhat(): void
    {
        $policy = $this->read('CONTRIBUTING.md');

        foreach (['### Roles', '### Nombre d\'approbations', '### Qui approuve une exception CVE'] as $section) {
            self::assertStringContainsString($section, $policy);
        }
        foreach (['Auteur', 'Relecteur', 'Responsable de zone', 'Responsable securite', 'Manager'] as $role) {
            self::assertStringContainsString('| ' . $role . ' |', $policy);
        }
        $zones = 'infrastructure, migrations, intelligence artificielle,';
        self::assertStringContainsString($zones, $policy);
        self::assertStringContainsString("n'approuve jamais sa propre PR", $policy);
    }

    /** @return array<string, mixed> */
    private function rule(string $type): array
    {
        foreach ($this->ruleset()['rules'] as $rule) {
            if ($rule['type'] === $type) {
                return $rule['parameters'];
            }
        }

        self::fail('Rule missing from the prepared protection: ' . $type);
    }

    /** @return array<string, mixed> */
    private function ruleset(): array
    {
        return json_decode($this->read('.github/rulesets/main-protection.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function read(string $path): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $path);
        self::assertIsString($contents, $path);

        return $contents;
    }
}
