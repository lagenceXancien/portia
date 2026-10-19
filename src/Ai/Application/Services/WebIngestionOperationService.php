<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Billing\Domain\Services\CreditReservationHandle;
use Billing\Domain\Services\CreditReservationService;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Durable replay storage and deterministic operation identities.
 */
final class WebIngestionOperationService
{
    public function __construct(
        private CreditReservationService $reservations,
    ) {
    }

    /**
     * @param array<string,mixed> $result
     */
    public function store(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
        array $result,
    ): void {
        $this->reservations->storeProviderResult(
            $reservation,
            $workspace,
            $result,
        );
    }

    /**
     * @return null|array<string,mixed>
     */
    public function result(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
    ): ?array {
        return $this->reservations->providerResult(
            $reservation,
            $workspace,
        );
    }

    public function status(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
    ): ?string {
        return $this->reservations->status($reservation, $workspace);
    }

    public function clear(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
    ): void {
        $this->reservations->storeProviderResult(
            $reservation,
            $workspace,
            null,
        );
    }

    /**
     * @param array<string,mixed> $payload
     */
    public function fingerprint(array $payload): string
    {
        return hash(
            'sha256',
            (string) json_encode(
                $payload,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ),
        );
    }

    public function correlationId(mixed $value): string
    {
        $value = trim(is_scalar($value) ? (string) $value : '');

        return $value === ''
            ? (string) new Id()
            : hash('sha256', $value);
    }

    public function operationCorrelation(
        mixed $base,
        string $suffix,
    ): string {
        $base = trim(is_scalar($base) ? (string) $base : '');
        if ($base === '') {
            $base = (string) new Id();
        }

        return hash('sha256', $base . ':' . $suffix);
    }
}
