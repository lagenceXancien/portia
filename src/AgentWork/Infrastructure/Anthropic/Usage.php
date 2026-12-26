<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Anthropic;

/** Session snapshots are cumulative. Never sum them or mix them with thread totals. */
final class Usage
{
    /** What a session cost since a work took it over: the works before have paid their part. */
    public static function since(?array $usage, ?array $before, array $rates): ?float
    {
        $total = self::quote($usage, $rates);
        if ($before === null || $total === null) {
            return $total;
        }
        $paid = isset($usage['list_cost']) ? self::quote($before, $rates) : null;

        return $paid === null ? null : max(0.0, $total - $paid);
    }

    public static function quote(?array $usage, array $rates): ?float
    {
        if ($usage === null) { return null; }
        if (array_key_exists('list_cost', $usage)) {
            $amount = $usage['list_cost']['amount'] ?? null;
            $conversion = $rates['credits_per_usd'] ?? null;
            if (($usage['list_cost']['currency'] ?? '') !== 'USD' || !is_string($amount) || !preg_match('/^[0-9]+$/D', $amount)
                || !is_numeric($conversion) || !is_finite((float) $conversion) || $conversion <= 0) { return null; }
            $total = (float) $amount * (float) $conversion / 100;
            return is_finite($total) ? $total : null;
        }
        $measures = [
            'input' => $usage['input_tokens'] ?? null,
            'output' => $usage['output_tokens'] ?? null,
            'cached_input' => $usage['cache_read_input_tokens'] ?? null,
            'cache_write_5m' => $usage['cache_creation']['ephemeral_5m_input_tokens'] ?? null,
            'cache_write_1h' => $usage['cache_creation']['ephemeral_1h_input_tokens'] ?? null,
            'runtime_second' => $usage['active_seconds'] ?? null,
            'web_search' => $usage['server_tool_use']['web_search_requests'] ?? null,
        ];
        $cost = 0.0;
        foreach ($measures as $key => $value) {
            $rate = $rates[$key] ?? null;
            if (!is_numeric($value) || !is_numeric($rate) || !is_finite((float) $value)
                || !is_finite((float) $rate) || $value < 0 || $rate < 0) { return null; }
            $cost += (float) $value * (float) $rate;
        }
        return is_finite($cost) ? $cost : null;
    }
}
