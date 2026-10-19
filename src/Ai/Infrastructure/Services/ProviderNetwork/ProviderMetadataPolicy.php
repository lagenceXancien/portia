<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\ProviderNetwork;

final class ProviderMetadataPolicy
{
    public function isReserved(string $key): bool
    {
        $key = strtolower(trim($key));
        if ($key === '') {
            return false;
        }

        foreach (['falai_', 'luma_', 'provider_', 'agent_'] as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        if (
            str_ends_with($key, '_request_id')
            || str_ends_with($key, '_generation_id')
        ) {
            return true;
        }

        return in_array($key, [
            'failure_reason',
            'gateway_request_id',
            'generation_stopped',
            'request_id',
            'reserved_credit',
        ], true);
    }
}
