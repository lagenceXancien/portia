<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;

/** Explicit policy inheritance. Unknown durations never become an invented default. */
final class MissionRetentionRules
{
    public const CATEGORIES = ['traces', 'provider', 'accounting', 'deliverables'];
    public static function resolve(array $policy, string $workspace, ?string $offer): array
    {
        $result = ['version' => $policy['version'] ?? null, 'categories' => []];
        foreach (self::CATEGORIES as $category) {
            $base = $policy['platform'][$category] ?? [];
            $min = $base['minimum_days'] ?? 0; $max = $base['maximum_days'] ?? null;
            if (!is_int($min) || $min < 0 || ($max !== null && (!is_int($max) || $max < $min))) { throw new MissionException('retention_constraints_invalid:' . $category, 422); }
            $days = $base['days'] ?? null;
            $layers = [$base];
            if ($offer !== null) { $layers[] = $policy['offers'][$offer][$category] ?? []; }
            $override = $policy['workspaces'][$workspace][$category] ?? [];
            if ($override !== [] && ($base['workspace_override_allowed'] ?? false) !== true) { throw new MissionException('retention_workspace_override_forbidden:' . $category, 403); }
            $layers[] = $override;
            foreach ($layers as $layer) {
                if (array_key_exists('minimum_days', $layer)) {
                    if (!is_int($layer['minimum_days']) || $layer['minimum_days'] < $min) { throw new MissionException('retention_constraints_conflict:' . $category, 422); }
                    $min = $layer['minimum_days'];
                }
                if (array_key_exists('maximum_days', $layer) && $layer['maximum_days'] !== null) {
                    if (!is_int($layer['maximum_days']) || ($max !== null && $layer['maximum_days'] > $max)) { throw new MissionException('retention_constraints_conflict:' . $category, 422); }
                    $max = $layer['maximum_days'];
                }
                if ($max !== null && $max < $min) { throw new MissionException('retention_constraints_conflict:' . $category, 422); }
                if (array_key_exists('days', $layer)) { $days = $layer['days']; }
                if ($days !== null && (!is_int($days) || $days < $min || ($max !== null && $days > $max))) { throw new MissionException('retention_duration_conflict:' . $category, 422); }
            }
            $result['categories'][$category] = ['days' => $days, 'minimum_days' => $min, 'maximum_days' => $max];
        }
        return $result;
    }
    public static function requireComplete(array $resolved): void
    {
        if (!is_string($resolved['version'] ?? null) || trim($resolved['version']) === '') { throw new MissionException('retention_policy_version_required'); }
        foreach (self::CATEGORIES as $category) {
            if (!is_int($resolved['categories'][$category]['days'] ?? null)) { throw new MissionException('retention_policy_required:' . $category); }
        }
    }
    public static function assertMinimum(array $mission, string $category, int $now): void
    {
        $days = $mission['payload']['retention']['categories'][$category]['minimum_days'] ?? 0;
        $anchor = $mission['payload']['finished_at'] ?? $mission['created_at'];
        if ($now < $anchor + $days * 86400) { throw new MissionException('retention_minimum_not_reached:' . $category); }
    }
}
