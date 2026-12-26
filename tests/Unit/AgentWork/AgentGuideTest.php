<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\{AgentGuide, MissionContext, MissionTools};
use AgentWork\Domain\{AuthorizationMode, Provider};
use PHPUnit\Framework\TestCase;

/** What every Agent is told once: the same from one message to the next, and only what it can use. */
final class AgentGuideTest extends TestCase
{
    public function testItDoesNotChangeFromOneMessageToTheNext(): void
    {
        $told = [];
        foreach ([AuthorizationMode::PLAN, AuthorizationMode::MANUAL, AuthorizationMode::BYPASS] as $mode) {
            foreach (['chat', 'automation'] as $trigger) {
                $told[] = $this->told(['authorization_mode' => $mode, 'created_by_trigger' => $trigger]);
            }
        }
        self::assertCount(1, array_unique($told), 'or the conversation would lose its session, and read all of it again');
        self::assertStringEndsWith("\nTiens la caisse.", $told[0], 'its own job comes last');
        self::assertFalse(MissionContext::watched(['payload' => ['created_by_trigger' => 'automation']]));
        self::assertTrue(MissionContext::watched(['payload' => ['created_by_trigger' => 'chat']]));
    }

    public function testItSpeaksOnlyOfWhatTheAgentHas(): void
    {
        self::assertStringContainsString('# Portia', $this->told());
        self::assertStringNotContainsString('# Portia', $this->told(actions: []));
        self::assertStringContainsString('# Ton terminal', $this->told());
        $readsOnly = $this->told(tools: [['type' => 'agent_toolset_20260401', 'default_config' => ['enabled' => false]]]);
        self::assertStringNotContainsString('# Ton terminal', $readsOnly);
        self::assertStringContainsString('/mnt/session/uploads/', $readsOnly);
        self::assertStringNotContainsString('/mnt/session/', $this->told(provider: Provider::OPENAI));
    }

    public function testEveryToolItNamesExists(): void
    {
        preg_match_all('/\b[a-z]+(?:_[a-z]+)+\b/', $this->told() . AuthorizationMode::PLAN_INSTRUCTIONS, $named);
        self::assertSame([], array_values(array_diff($named[0], [
            MissionTools::DELIVERABLE, MissionTools::REPORT_FAILURE, MissionTools::ELICITATION, 'web_fetch',
        ])));
    }

    private function told(
        array $payload = [],
        array $actions = [MissionTools::FIND],
        array $tools = [['type' => 'agent_toolset_20260401', 'default_config' => ['enabled' => true]]],
        string $provider = Provider::ANTHROPIC,
    ): string {
        $profile = ['provider' => $provider, 'native_tools' => $tools];

        return AgentGuide::for(['payload' => $payload + ['configuration' => ['profile' => $profile]]], 'Tiens la caisse.', $actions);
    }
}
