<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use AgentWork\Infrastructure\Persistence\MissionStore;
use Presentation\Security\CanonicalPublicUrl;
use Presentation\Services\OperationalAlerts;
use Presentation\Validation\ValidationException;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Shared\Infrastructure\Notifications\Notifications;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/**
 * Proactive workspace credit monitoring with anti-spam hysteresis and auto-resolution (PR E).
 *
 * State transitions:
 * - `ok` -> `low` (balance > 0 && balance <= threshold): 1 preventive bell + 1 e-mail to workspace owner.
 * - `low` / `ok` -> `exhausted` (balance <= 0 or reactive InsufficientCreditsException):
 *     1 urgent bell + 1 e-mail + deduplicated `credits_low` task in `Mes tâches` (`Top up credits` -> `/app/billing/packs`).
 * - `exhausted` -> `low` (balance > 0 but still inside threshold + 5% hysteresis margin): resolves `Mes tâches` blocker.
 * - `low` / `exhausted` -> `ok` (balance >= threshold + 5% margin, or unlimited): re-arms threshold & resolves any open alert.
 */
final class WorkspaceCreditMonitor
{
    public const CONFIG_KIND = 'workspace_credit_alert_config';
    public const SWEEP_KIND = 'workspace_credit_sweep';
    public const DEFAULT_PERCENT_THRESHOLD = 20;
    public const DEFAULT_FIXED_THRESHOLD = 200;
    private const HYSTERESIS_PERCENT_MARGIN = 5;
    private const SWEEP_INTERVAL_SECONDS = 900; // 15 minutes
    private const GLOBAL_SCOPE = 'billing-global';

    public function __construct(
        private MissionStore $store,
        private OperationalAlerts $alerts,
        private ?WorkspaceRepositoryInterface $workspaces = null,
        private ?Notifications $notifications = null,
        private ?EmailService $email = null,
        private ?CanonicalPublicUrl $urls = null,
        private ?LocaleTranslator $locales = null,
    ) {
    }

    /**
     * Reads current credit-alert settings and state for `/app/billing`.
     *
     * @return array{
     *     enabled: bool,
     *     threshold_mode: string,
     *     threshold_value: int,
     *     has_plan_quota: bool,
     *     plan_quota: ?float,
     *     state: string,
     *     balance: ?float
     * }
     */
    public function getConfig(WorkspaceEntity $workspace): array
    {
        $wsId = (string) $workspace->getId();
        $planQuota = $this->planQuota($workspace);
        $hasQuota = $planQuota !== null && $planQuota > 0;
        $record = $this->store->byKey(self::CONFIG_KIND, $wsId, self::configKey($wsId));
        $p = is_array($record['payload'] ?? null) ? $record['payload'] : [];

        $mode = (string) ($p['threshold_mode'] ?? ($hasQuota ? 'percent' : 'fixed'));
        if ($mode === 'percent' && !$hasQuota) {
            $mode = 'fixed';
        }
        if (!in_array($mode, ['percent', 'fixed'], true)) {
            $mode = $hasQuota ? 'percent' : 'fixed';
        }

        $defaultValue = $mode === 'percent' ? self::DEFAULT_PERCENT_THRESHOLD : self::DEFAULT_FIXED_THRESHOLD;
        $value = isset($p['threshold_value']) ? (int) $p['threshold_value'] : $defaultValue;
        if ($value < 1) {
            $value = $defaultValue;
        }

        $rawBalance = $workspace->getTotalCreditCount()->value;

        return [
            'enabled' => ($p['enabled'] ?? true) !== false,
            'threshold_mode' => $mode,
            'threshold_value' => $value,
            'has_plan_quota' => $hasQuota,
            'plan_quota' => $planQuota,
            'state' => (string) ($p['state'] ?? 'ok'),
            'balance' => $rawBalance === null ? null : (float) $rawBalance,
        ];
    }

    /**
     * Updates credit-alert settings for a workspace and re-evaluates immediately.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function saveConfig(WorkspaceEntity $workspace, UserEntity $actor, array $input): array
    {
        $wsId = (string) $workspace->getId();
        $planQuota = $this->planQuota($workspace);
        $hasQuota = $planQuota !== null && $planQuota > 0;

        $enabled = ($input['enabled'] ?? true) !== false;
        $mode = (string) ($input['threshold_mode'] ?? ($hasQuota ? 'percent' : 'fixed'));
        if (!in_array($mode, ['percent', 'fixed'], true)) {
            throw new ValidationException(self::tr('Invalid threshold mode.'), 'threshold_mode');
        }
        if ($mode === 'percent' && !$hasQuota) {
            $mode = 'fixed';
        }

        $rawVal = $input['threshold_value'] ?? ($mode === 'percent' ? self::DEFAULT_PERCENT_THRESHOLD : self::DEFAULT_FIXED_THRESHOLD);
        if (!is_numeric($rawVal)) {
            throw new ValidationException(self::tr('Threshold must be a positive number.'), 'threshold_value');
        }
        $value = (int) round((float) $rawVal);
        if ($mode === 'percent' && ($value < 1 || $value > 95)) {
            throw new ValidationException(self::tr('Percentage threshold must be between 1 and 95.'), 'threshold_value');
        }
        if ($mode === 'fixed' && ($value < 1 || $value > 10_000_000)) {
            throw new ValidationException(self::tr('Credit threshold must be at least 1.'), 'threshold_value');
        }

        $record = $this->store->byKey(self::CONFIG_KIND, $wsId, self::configKey($wsId));
        $prevState = is_array($record['payload'] ?? null) ? (string) ($record['payload']['state'] ?? 'ok') : 'ok';
        $payload = [
            'enabled' => $enabled,
            'threshold_mode' => $mode,
            'threshold_value' => $value,
            'state' => $enabled ? $prevState : 'ok',
            'updated_at' => time(),
        ];

        $this->persistConfig($wsId, (string) $actor->getId(), $record, $payload);

        if (!$enabled) {
            $this->alerts->resolve($wsId, OperationalAlerts::CREDITS_LOW, $wsId);
        } else {
            $this->evaluateWorkspace($workspace);
        }

        return $this->getConfig($workspace);
    }

    /** Evaluates a workspace's credit balance against its configured threshold with hysteresis. */
    public function evaluateWorkspace(WorkspaceEntity $workspace): string
    {
        $wsId = (string) $workspace->getId();
        $owner = $workspace->getOwner();
        $ownerId = (string) $owner->getId();
        $cfg = $this->getConfig($workspace);
        $prevState = $cfg['state'];
        $balance = $cfg['balance'];

        // Unlimited credits or alerts disabled: always ok, resolve any open alert.
        if (!$cfg['enabled'] || $balance === null) {
            $this->alerts->resolve($wsId, OperationalAlerts::CREDITS_LOW, $wsId);
            if ($prevState !== 'ok') {
                $this->setState($wsId, $ownerId, $cfg, 'ok');
            }
            return 'ok';
        }

        [$lowThreshold, $rearmThreshold] = $this->thresholds($cfg);

        if ($balance <= 0.0) {
            $nextState = 'exhausted';
        } elseif ($balance <= $lowThreshold) {
            $nextState = 'low';
        } elseif ($balance < $rearmThreshold && in_array($prevState, ['low', 'exhausted'], true)) {
            // Inside hysteresis band: keep low (preventive already sent) so small fluctuations never spam.
            $nextState = 'low';
        } else {
            $nextState = 'ok';
        }

        if ($nextState === 'ok') {
            $this->alerts->resolve($wsId, OperationalAlerts::CREDITS_LOW, $wsId);
            if ($prevState !== 'ok') {
                $this->setState($wsId, $ownerId, $cfg, 'ok');
            }
            return 'ok';
        }

        if ($nextState === 'low') {
            // If recovering from exhausted -> low (balance > 0), clear the Mes tâches blocker immediately.
            if ($prevState === 'exhausted') {
                $this->alerts->resolve($wsId, OperationalAlerts::CREDITS_LOW, $wsId);
            }
            if ($prevState === 'ok') {
                $this->sendPreventiveLowNotice($wsId, $owner, $balance, $cfg);
            }
            if ($prevState !== 'low') {
                $this->setState($wsId, $ownerId, $cfg, 'low');
            }
            return 'low';
        }

        // nextState === 'exhausted'
        $this->raiseExhaustedAlert($wsId, $owner, '');
        if ($prevState !== 'exhausted') {
            $this->setState($wsId, $ownerId, $cfg, 'exhausted');
        }

        return 'exhausted';
    }

    /** Reactive entry point when a process, webhook, or routine hits InsufficientCreditsException. */
    public function onInsufficientCredits(WorkspaceEntity $workspace, string $contextLabel = ''): void
    {
        $wsId = (string) $workspace->getId();
        $owner = $workspace->getOwner();
        $cfg = $this->getConfig($workspace);
        if (!$cfg['enabled']) {
            return;
        }

        $this->raiseExhaustedAlert($wsId, $owner, trim($contextLabel));
        if ($cfg['state'] !== 'exhausted') {
            $this->setState($wsId, (string) $owner->getId(), $cfg, 'exhausted');
        }
    }

    /**
     * Bounded periodic sweep across workspaces (self-throttled to every 15 minutes)
     * with a persisted round-robin offset cursor so every workspace is covered beyond `$maxWorkspaces`.
     *
     * @return array{ran: bool, checked: int, low: int, exhausted: int}
     */
    public function sweepAll(int $maxWorkspaces = 200, float $timeBudgetSeconds = 30.0, bool $force = false): array
    {
        if ($this->workspaces === null) {
            return ['ran' => false, 'checked' => 0, 'low' => 0, 'exhausted' => 0];
        }

        $now = time();
        $heartbeat = $this->store->byKey(self::SWEEP_KIND, self::GLOBAL_SCOPE, 'last-sweep');
        $lastRun = (int) ($heartbeat['payload']['last_run_at'] ?? 0);
        if (!$force && ($now - $lastRun) < self::SWEEP_INTERVAL_SECONDS) {
            return ['ran' => false, 'checked' => 0, 'low' => 0, 'exhausted' => 0];
        }

        $cursorOffset = max(0, (int) ($heartbeat['payload']['cursor_offset'] ?? 0));
        $started = microtime(true);
        $index = 0;
        $checked = 0;
        $low = 0;
        $exhausted = 0;
        $hitLimit = false;

        foreach ($this->workspaces as $workspace) {
            if (!$workspace instanceof WorkspaceEntity) {
                continue;
            }
            if ($index < $cursorOffset) {
                $index++;
                continue;
            }
            if ($checked >= $maxWorkspaces || (microtime(true) - $started) >= $timeBudgetSeconds) {
                $hitLimit = true;
                break;
            }
            $index++;
            $checked++;
            try {
                $state = $this->evaluateWorkspace($workspace);
                if ($state === 'low') {
                    $low++;
                } elseif ($state === 'exhausted') {
                    $exhausted++;
                }
            } catch (Throwable) {
                // Never break the sweep on one workspace.
            }
        }

        // If we reached the end of the repository, reset cursor to 0; otherwise resume at `$index` next sweep.
        $nextOffset = $hitLimit ? $index : 0;
        $hbPayload = ['last_run_at' => $now, 'cursor_offset' => $nextOffset];
        if ($heartbeat === null) {
            $this->store->create(self::SWEEP_KIND, self::GLOBAL_SCOPE, 'system', 'last-sweep', $hbPayload, null, 'active');
        } else {
            $heartbeat['payload'] = $hbPayload;
            $this->store->save($heartbeat);
        }

        return ['ran' => true, 'checked' => $checked, 'low' => $low, 'exhausted' => $exhausted];
    }

    /** @return array{0: float, 1: float} [lowThreshold, rearmThreshold] */
    private function thresholds(array $cfg): array
    {
        if ($cfg['threshold_mode'] === 'percent' && is_float($cfg['plan_quota']) && $cfg['plan_quota'] > 0) {
            $low = $cfg['plan_quota'] * ($cfg['threshold_value'] / 100.0);
            $rearm = $cfg['plan_quota'] * (min(99, $cfg['threshold_value'] + self::HYSTERESIS_PERCENT_MARGIN) / 100.0);
            return [$low, $rearm];
        }

        $low = (float) $cfg['threshold_value'];
        $rearm = $low * 1.05;
        return [$low, $rearm];
    }

    private function planQuota(WorkspaceEntity $workspace): ?float
    {
        $sub = $workspace->getSubscription();
        if ($sub === null) {
            return null;
        }
        $val = $sub->getPlan()->getCreditCount()->value;
        return $val !== null && $val > 0 ? (float) $val : null;
    }

    private function raiseExhaustedAlert(string $wsId, UserEntity $owner, string $contextLabel): void
    {
        $ownerId = (string) $owner->getId();
        $locale = $this->userLocale($owner);

        [$title, $summary] = $this->inLocale($locale, static function () use ($contextLabel): array {
            $t = self::tr('Workspace credits exhausted');
            $s = $contextLabel !== ''
                ? self::tr('Your workspace has no credits left to run :context. Top up credits so your Agents and processes can continue.', [':context' => $contextLabel])
                : self::tr('Your workspace has no credits left. Top up credits so your Agents and processes can continue.');
            return [$t, $s];
        });

        $this->alerts->raise(
            $wsId,
            OperationalAlerts::CREDITS_LOW,
            $wsId,
            [$ownerId],
            [
                'title' => $title,
                'summary' => $summary,
                'href' => '/app/billing/packs',
                'action_label' => 'Top up credits',
                'meta' => [
                    'state' => 'exhausted',
                    'context' => $contextLabel,
                ],
            ],
        );
    }

    /** @param array<string, mixed> $cfg */
    private function sendPreventiveLowNotice(string $wsId, UserEntity $owner, float $balance, array $cfg): void
    {
        $ownerId = (string) $owner->getId();
        $locale = $this->userLocale($owner);
        $rounded = number_format(max(0, round($balance)), 0, '.', ' ');

        [$title, $summary, $actionLabel] = $this->inLocale($locale, static function () use ($rounded, $cfg): array {
            $t = self::tr('Credits running low');
            $s = $cfg['threshold_mode'] === 'percent'
                ? self::tr('Your workspace has :count credits left (below your :threshold% alert threshold).', [
                    ':count' => $rounded,
                    ':threshold' => (string) $cfg['threshold_value'],
                ])
                : self::tr('Your workspace has :count credits left (below your :threshold credits alert threshold).', [
                    ':count' => $rounded,
                    ':threshold' => (string) $cfg['threshold_value'],
                ]);
            return [$t, $s, self::tr('Top up credits')];
        });

        $href = '/app/billing/packs';
        $this->notifications?->notify($ownerId, $wsId, OperationalAlerts::CREDITS_LOW, $title, $href, $summary);

        if ($this->email === null || $this->urls === null) {
            return;
        }
        try {
            $send = fn () => $this->email->sendTemplate($owner->requireContactEmail()->value, '@emails/operational-alert.twig', [
                'locale' => $locale,
                'line' => $title,
                'summary' => $summary,
                'action_label' => $actionLabel,
                'url' => $this->urls->forPath($href),
            ]);
            if ($this->locales !== null) {
                $this->locales->within($locale, $send);
            } else {
                $send();
            }
        } catch (Throwable) {
            // Never break cron on e-mail transport errors.
        }
    }

    /** @param array<string, mixed> $cfg */
    private function setState(string $wsId, string $ownerId, array $cfg, string $state): void
    {
        $record = $this->store->byKey(self::CONFIG_KIND, $wsId, self::configKey($wsId));
        $payload = [
            'enabled' => $cfg['enabled'],
            'threshold_mode' => $cfg['threshold_mode'],
            'threshold_value' => $cfg['threshold_value'],
            'state' => $state,
            'updated_at' => time(),
        ];
        $this->persistConfig($wsId, $ownerId, $record, $payload);
    }

    /** @param null|array<string, mixed> $record @param array<string, mixed> $payload */
    private function persistConfig(string $wsId, string $ownerId, ?array $record, array $payload): void
    {
        if ($record === null) {
            $this->store->create(self::CONFIG_KIND, $wsId, $ownerId, self::configKey($wsId), $payload, null, (string) $payload['state']);
        } else {
            $record['payload'] = $payload;
            $record['status'] = (string) $payload['state'];
            $this->store->save($record);
        }
    }

    private function userLocale(object $user): string
    {
        try {
            if (method_exists($user, 'getLanguage')) {
                $lang = $user->getLanguage();
                $val = is_object($lang) && property_exists($lang, 'value') ? (string) $lang->value : (string) $lang;
                if (trim($val) !== '') {
                    return trim($val);
                }
            }
        } catch (Throwable) {
            // Fallback to default locale.
        }

        return 'fr-FR';
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function inLocale(string $locale, callable $callback): mixed
    {
        if ($this->locales !== null && $locale !== '') {
            return $this->locales->within($locale, $callback);
        }

        return $callback();
    }

    private static function configKey(string $workspaceId): string
    {
        return 'credit-alerts:' . $workspaceId;
    }

    /** @param array<string, string> $vars */
    private static function tr(string $text, array $vars = []): string
    {
        $translated = function_exists('__') ? __($text) : $text;
        return $vars === [] ? $translated : strtr($translated, $vars);
    }
}
