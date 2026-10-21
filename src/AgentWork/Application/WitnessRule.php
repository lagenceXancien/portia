<?php

declare(strict_types=1);

namespace AgentWork\Application;

/**
 * A run nobody watches (a routine, the admin's automated test) runs in
 * bypass, where both engines let « ask » connector tools through: nobody
 * chose that for this run, so a tool that waits for an approval is blocked
 * instead. Both engines get their policies through McpForAgents::forSession.
 */
final class WitnessRule
{
    /**
     * @param array<string,mixed> $mission
     * @param array<string,string> $policies tool => allow|ask|block
     * @return array<string,string>
     */
    public function apply(array $mission, array $policies): array
    {
        if (($mission['payload']['configuration']['unattended'] ?? false) !== true) {
            return $policies;
        }

        return array_map(static fn (string $policy): string => $policy === 'ask' ? 'block' : $policy, $policies);
    }
}
