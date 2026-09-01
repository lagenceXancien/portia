<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Application;
use Exception;
use JsonSerializable;
use Presentation\Resources\DateTimeResource;
use Symfony\Component\Intl\Currencies;
use Workspace\Domain\Entities\WorkspaceEntity;

class WorkspaceResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private WorkspaceEntity $ws,
        private array $extend = []
    ) {
    }

    public function jsonSerialize(): array
    {
        $ws = $this->ws;

        $data = [
            'id' => $ws->getId(),
            'name' => $ws->getName(),
            'created_at' => new DateTimeResource($ws->getCreatedAt()),
            'updated_at' => new DateTimeResource($ws->getUpdatedAt()),
        ];

        if (in_array('private', $this->extend, true)) {
            $mode = (string) Application::make(
                'option.billing.usage_mode',
                'unpaced'
            );
            $hours = (int) Application::make(
                'option.billing.session_hours',
                6
            );
            $sub = $ws->getSubscription();

            $data += [
                'address' => $ws->getAddress(),
                'is_eligible_for_trial' => $ws->isEligibleForTrial(),
                'is_eligible_for_free_plan' => $ws->isEligibleForFreePlan(),
                'credit_count' => $ws->getCreditCount(),
                'total_credit_count' => $ws->getTotalCreditCount(),
                'subscription' => $sub
                    ? new SubscriptionResource($sub)
                    : null,
                'usage_session' => $this->getUsageSession($mode, $hours),
                'byok' => [
                    'openai' => [
                        'configured' => $ws->getOpenaiApiKey()->isConfigured(),
                    ],
                    'anthropic' => [
                        'configured' => $ws->getAnthropicApiKey()->isConfigured(),
                    ],
                ],
            ];

            if ($mode === 'session') {
                $rate = (int) Application::make(
                    'option.billing.credits_per_currency',
                    1
                );
                $rate = max(1, $rate);
                $currencyCode = (string) Application::make(
                    'option.billing.currency',
                    'USD'
                );
                $fractionDigits = Currencies::getFractionDigits($currencyCode);
                $data['credit_balance'] = (
                    $ws->getCreditCount()->value / $rate
                ) * (10 ** $fractionDigits);
            }
        }

        if (in_array('invitations', $this->extend, true)) {
            $data['invitations'] = $this->getInvitations();
        }

        if (in_array('user', $this->extend, true)) {
            $data['owner'] = new UserResource($ws->getOwner());
            $data['users'] = $this->getUsers();
        }

        return $data;
    }

    /**
     * @return array<UserResource>
     * @throws Exception
     */
    private function getUsers(): array
    {
        $users = [];

        foreach ($this->ws->getUsers() as $wu) {
            $user = new UserResource($wu);
            $users[] = $user;
        }

        return $users;
    }

    private function getInvitations(): array
    {
        $invitations = [];

        foreach ($this->ws->getInvitations() as $wi) {
            $invitation = new WorkspaceInvitationResource($wi);
            $invitations[] = $invitation;
        }

        return $invitations;
    }

    private function getUsageSession(string $mode, int $hours): ?array
    {
        if ($mode !== 'session') {
            return null;
        }

        $cap = null;
        $percentage = 0;
        $used = $this->ws->getUsageSessionCredits()->value;

        $sub = $this->ws->getSubscription();
        if ($sub) {
            $plan = $sub->getPlan();
            $monthlyCredits = $plan->getCreditCount()->value;

            if ($monthlyCredits !== null) {
                $cap = (int) floor((float) $monthlyCredits * $hours / (24 * 30));
                $cap = max(1, $cap);
            }
        }

        if ($cap !== null && $used !== null) {
            $percentage = min(100, ($used / $cap) * 100);
        }

        return [
            'resets_at' => new DateTimeResource($this->ws->getUsageSessionResetsAt()),
            'used_percent' => number_format($percentage, 2),
        ];
    }
}
