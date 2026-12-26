<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\RuntimeProfile;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\Services\CreditReservationService;
use Billing\Domain\ValueObjects\CreditCount;
use DateTimeImmutable;
use Workspace\Domain\Entities\WorkspaceEntity;

final class MissionBilling implements MissionBillingInterface
{
    public const LEDGER_MODEL = 'avatawork-agent-mission';
    public function __construct(private CreditReservationService $credits, private RuntimeProfile $profile) {}

    public function reserve(WorkspaceEntity $workspace, array $mission, string $key, float $amount): string
    {
        if (!is_finite($amount) || $amount <= 0) { throw new MissionException('positive_credit_cap_required', 422); }
        $handle = $this->credits->reserveHandle($workspace, new CreditCount($amount), new Model(self::LEDGER_MODEL),
            'agent_mission', $mission['id'] . ':' . $key, CreditReservationService::EXPIRY_RELEASE,
            new DateTimeImmutable('+' . max(3600, (int) $this->profile->get('reservation_seconds', 86400)) . ' seconds'),
            hash('sha256', $mission['id'] . ':' . $key . ':' . $amount));
        if (!$handle) { throw new MissionException('mission_reservation_required'); }
        return $handle->reservationId;
    }

    public function extend(WorkspaceEntity $workspace, array $mission, string $key, float $amount): ?array
    {
        $available = self::available($workspace);
        if ($available !== null) {
            if ($available < 0.0001) { return null; }
            $amount = min($amount, $available);
        }
        try { return ['id' => $this->reserve($workspace, $mission, $key, $amount), 'amount' => $amount]; }
        catch (InsufficientCreditsException) { return null; }
    }

    /** Ce que le solde de l'espace peut encore engager ; null quand il est illimité. */
    public static function available(WorkspaceEntity $workspace): ?float
    {
        $total = $workspace->getTotalCreditCount()->value;
        if ($total === null) { return null; }
        return max(0.0, (float) $total - (float) $workspace->getAllocatedCreditCount()->value);
    }

    /**
     * The name of a budget's next growth. It counts every reservation the work ever had: one used before a « Resume »
     * is paid already, and a work that holds a paid one is stuck.
     */
    public static function growthKey(array $mission): string
    {
        $payload = $mission['payload'];

        return 'auto:' . (count($payload['settled_reservations'] ?? []) + count($payload['reservations'] ?? []));
    }

    /**
     * Whether an automatic budget has grown as far as it may without asking: three times what this Agent's works
     * usually cost, and never under 3 $. What its paid actions cost (images, film) is not counted: each has its own
     * approval. Real trial of 25/12: one comparison emptied the whole workspace without a word.
     */
    public static function mustAsk(array $mission): bool
    {
        $payload = $mission['payload'];
        $dollar = (float) ($payload['configuration']['profile']['credits']['credits_per_usd'] ?? 0);
        $own = (float) $payload['credit_cap'] - (float) ($payload['tool_committed_credits'] ?? 0);

        return $own >= 3 * max((float) ($payload['budget_slice'] ?? 0), $dollar);
    }

    /** Le plafond suit la réservation : jamais l'un sans l'autre. */
    public static function grow(array $mission, string $reservationId, float $amount): array
    {
        foreach ($mission['payload']['reservations'] ?? [] as $entry) {
            if ($entry['id'] === $reservationId) {
                if ((float) $entry['amount'] !== $amount) { throw new MissionException('reservation_amount_mismatch'); }
                return $mission;
            }
        }
        $mission['payload']['reservations'][] = ['id' => $reservationId, 'amount' => $amount];
        $mission['payload']['credit_cap'] = (float) $mission['payload']['credit_cap'] + $amount;
        return $mission;
    }

    public function maintain(WorkspaceEntity $workspace, array $mission): void
    {
        if (($mission['payload']['charged_credits'] ?? null) !== null) { return; }
        foreach ($mission['payload']['reservations'] ?? [] as $entry) {
            if (!$this->credits->renewMission($entry['id'], $workspace, new DateTimeImmutable('+' . max(3600, (int) $this->profile->get('reservation_seconds', 86400)) . ' seconds'))) {
                throw new MissionException('reservation_requires_reconciliation');
            }
        }
    }

    /** Missing usage stays unknown. Rates are credits per token/call/sandbox, not currency. */
    public static function quote(?array $usage, array $rates, float $extras = 0): ?float
    {
        if (!isset($usage['input_tokens'], $usage['output_tokens'])) { return null; }
        foreach (['input', 'cached_input', 'output'] as $rate) {
            if (!isset($rates[$rate]) || !is_numeric($rates[$rate]) || !is_finite((float) $rates[$rate]) || $rates[$rate] < 0) { return null; }
        }
        $input = (int) $usage['input_tokens'];
        $output = (int) $usage['output_tokens'];
        $cached = (int) ($usage['input_tokens_details']['cached_tokens'] ?? 0);
        if (min($input, $output, $cached) < 0 || $cached > $input) { throw new MissionException('invalid_usage'); }
        return ($input - $cached) * $rates['input'] + $cached * $rates['cached_input'] + $output * $rates['output'] + $extras;
    }

    public function settle(WorkspaceEntity $workspace, array $mission, float $actual): float
    {
        $base = (float) ($mission['payload']['charged_base'] ?? 0);
        $remaining = max(0, min(max(0, $actual), (float) $mission['payload']['credit_cap']) - $base);
        $charged = $base; $seen = [];
        foreach ($mission['payload']['reservations'] as $entry) {
            if (isset($seen[$entry['id']])) { continue; }
            $seen[$entry['id']] = true;
            $amount = min($remaining, (float) $entry['amount']);
            $paid = $this->credits->settleMissionReservation($entry['id'], $workspace, $mission['payload']['mission_reference'] ?? $mission['id'], new CreditCount($amount), new Model(self::LEDGER_MODEL));
            $charged += $paid;
            $remaining = max(0, $remaining - $paid);
        }
        return $charged;
    }
}
