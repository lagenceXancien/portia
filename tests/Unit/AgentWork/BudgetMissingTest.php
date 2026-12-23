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
            $payload['credit_cap'] += MissionService::missing($payload);
            self::assertGreaterThanOrEqual(19, (int) Profile::budget(['payload' => $payload])['max_list_cost']['amount']);
        }
        self::assertNull(MissionService::missing(['credit_cap' => 2]));
    }

    public function testACardShowsTheFirstWordsOfItsOwnDocument(): void
    {
        self::assertSame('Devis Portail en acier 450 000', MissionDeliverableSharing::excerpt("# Devis\n\n| Portail **en acier** | 450 000 |\n|---|---|\n"));
    }
}
