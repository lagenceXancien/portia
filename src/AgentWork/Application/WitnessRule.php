<?php

declare(strict_types=1);

namespace AgentWork\Application;

/**
 * A run nobody watches (a routine, the admin's automated test) runs in
 * bypass, where both engines let « ask » connector tools through: nobody
 * chose that for this run. Such a tool becomes « confirm » instead: Claude
 * stops and asks the run's owner (the routine waits, its owner gets an
 * e-mail); OpenAI, which cannot stop to ask, does not offer it. Both engines
 * get their policies through McpForAgents::forSession.
 */
final class WitnessRule
{
    /**
     * @param array<string,mixed> $mission
     * @param array<string,string> $policies tool => allow|ask|block
     * @return array<string,string> tool => allow|ask|confirm|block
     */
    public function apply(array $mission, array $policies): array
    {
        if (!self::unattended($mission)) {
            return $policies;
        }

        return array_map(static fn (string $policy): string => $policy === 'ask' ? 'confirm' : $policy, $policies);
    }

    /** @param array<string,mixed> $mission */
    public static function unattended(array $mission): bool
    {
        return ($mission['payload']['configuration']['unattended'] ?? false) === true;
    }
}
