<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionDeliverableSharing;
use AgentWork\Application\MissionService;
use AgentWork\Infrastructure\Anthropic\Profile;
use PHPUnit\Framework\TestCase;

final class BudgetMissingTest extends TestCase
{
    /** What the banner says to add is enough for one turn, whatever was signed and spent (audit 22/12). */
    public function testTheMissingCreditsLetItGoOn(): void
    {
        foreach ([[2, 0], [12, 12], [250, 300]] as [$cap, $spent]) {
            $payload = ['credit_cap' => $cap, 'budget_prior_provider_credits' => $spent,
                'configuration' => ['profile' => ['credits' => ['credits_per_usd' => 600]]]];
            $payload['credit_cap'] += self::missing($payload);
            self::assertGreaterThanOrEqual(19, (int) Profile::budget(['payload' => $payload])['max_list_cost']['amount']);
        }
        self::assertNull(self::missing(['credit_cap' => 2]));
    }

    /** Read as the banner reads it: from what the work shows of itself. */
    private static function missing(array $payload): ?int
    {
        return MissionService::publicView(['id' => 'm', 'status' => 'waiting_budget', 'revision' => 1, 'created_at' => 0,
            'payload' => $payload + ['observed_credits' => 0, 'charged_credits' => null, 'collaborators' => []]])['budget_missing'];
    }

    public function testTheCapAskedForSomeCentsGivesThemBack(): void
    {
        $mission = ['payload' => ['budget_prior_provider_credits' => 40, 'tool_committed_credits' => 3,
            'session_base' => ['usage' => ['list_cost' => ['amount' => '500']]],
            'configuration' => ['profile' => ['credits' => ['credits_per_usd' => 1100]]]]];
        foreach ([501, 520, 560, 561, 9000] as $cents) {
            $mission['payload']['credit_cap'] = Profile::capFor($mission, $cents) + 0.01;
            self::assertSame($cents, Profile::ceiling($mission));
        }
        $mission['payload']['credit_cap'] = 40;
        self::assertSame(500, Profile::ceiling($mission), 'nothing more than what its conversation had spent');
    }

    public function testACardShowsTheFirstWordsOfItsOwnDocument(): void
    {
        self::assertSame('Devis Portail en acier 450 000', MissionDeliverableSharing::excerpt("# Devis\n\n| Portail **en acier** | 450 000 |\n|---|---|\n"));
    }
}
