<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Doctrine\DBAL\Connection;
use Presentation\Security\CanonicalPublicUrl;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Email\EmailService;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Role;

/**
 * What the admins must know before a work stops (t23, 28/09): a generation
 * provider's account running low or already empty. Fed by the providers' own
 * refusals and by the hourly balance reading; one e-mail per crossing, and a
 * bar in the app until the balance is back or an admin says it was topped up.
 * The option `provider_alerts` holds, per provider:
 * {status: ok|low|exhausted, balance, unit, threshold, read_at, since, detail}.
 */
final class ProviderAlerts
{
    public const KEY = 'provider_alerts';
    public const LABELS = ['fal' => 'fal.ai', 'openrouter' => 'OpenRouter', 'anthropic' => 'Anthropic', 'openai' => 'OpenAI', 'elevenlabs' => 'ElevenLabs', 'firecrawl' => 'Firecrawl'];
    private const SEVERITY = ['ok' => 0, 'low' => 1, 'exhausted' => 2];

    public function __construct(
        private Connection $db,
        private UserRepositoryInterface $users,
        private EmailService $email,
        private CanonicalPublicUrl $urls,
    ) {
    }

    /** The provider refused a request because the platform's account is empty. */
    public function exhausted(string $provider, string $detail = ''): void
    {
        $this->set($provider, ['status' => 'exhausted', 'detail' => mb_substr(trim($detail), 0, 300)]);
    }

    /** A balance read from the provider: under the threshold is low, zero is empty, above rearms the alert. */
    public function balance(string $provider, float $amount, string $unit, float $threshold): void
    {
        $status = $amount <= 0 ? 'exhausted' : ($amount < $threshold ? 'low' : 'ok');
        $this->set($provider, ['status' => $status, 'balance' => round($amount, 2), 'unit' => $unit, 'threshold' => $threshold, 'read_at' => time(), 'readable' => true, 'why' => '']
            + ($status === 'ok' ? ['detail' => ''] : []));
    }

    /** The balance could not be read (no key, a key without the right scope…): shown to the admin, status kept. */
    public function unreadable(string $provider, string $why): void
    {
        $this->set($provider, ['readable' => false, 'why' => mb_substr($why, 0, 200), 'read_at' => time()]);
    }

    /** An admin topped the account up (for providers whose balance cannot be read). */
    public function recharged(string $provider): void
    {
        $this->set($provider, ['status' => 'ok', 'detail' => '']);
    }

    /** The provider served a paid request again: an account its refusal called empty is back, the bar goes (13/12). */
    public function answered(string $provider): void
    {
        if (($this->all()[$provider]['status'] ?? 'ok') === 'exhausted') { $this->recharged($provider); }
    }

    /** @return array<string,array<string,mixed>> */
    public function all(): array
    {
        $value = json_decode((string) $this->db->fetchOne('SELECT `value` FROM `option` WHERE `key` = ?', [self::KEY]), true);
        return is_array($value) ? $value : [];
    }

    private function set(string $provider, array $fields): void
    {
        if (!isset(self::LABELS[$provider])) { return; }
        // ponytail: read-modify-write without a lock; two workers crossing at once may send two e-mails.
        $all = $this->all();
        $before = (string) ($all[$provider]['status'] ?? 'ok');
        $all[$provider] = $fields + ($all[$provider] ?? []) + ['status' => 'ok'];
        $after = (string) $all[$provider]['status'];
        if ($after !== $before) { $all[$provider]['since'] = time(); }
        $this->save($all);
        if ((self::SEVERITY[$after] ?? 0) > (self::SEVERITY[$before] ?? 0)) { $this->mail($provider, $all[$provider]); }
    }

    private function save(array $all): void
    {
        $json = json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $now = date('Y-m-d H:i:s');
        if ($this->db->executeStatement('UPDATE `option` SET `value` = ?, `updated_at` = ? WHERE `key` = ?', [$json, $now, self::KEY]) === 0
            && $this->db->fetchOne('SELECT 1 FROM `option` WHERE `key` = ?', [self::KEY]) === false) {
            $this->db->insert('`option`', ['id' => Uuid::uuid7()->getBytes(), '`key`' => self::KEY, 'value' => $json, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    private function mail(string $provider, array $state): void
    {
        try {
            $data = ['provider' => self::LABELS[$provider], 'exhausted' => $state['status'] === 'exhausted',
                'balance' => isset($state['balance']) ? $state['balance'] . ' ' . (($state['unit'] ?? '') !== '' ? __((string) $state['unit']) : '') : null,
                'detail' => $state['detail'] ?? '', 'url' => $this->urls->forPath('/admin/settings/provider-balances')];
            foreach ($this->users->filterByRole(Role::ADMIN) as $admin) {
                // Only the admins whose role receives the alerts (admin roles, lot 4).
                $address = $admin->canAdmin(AdminPermission::ALERTS_RECEIVE) ? $admin->getEmail()?->value : null;
                if ($address) { $this->email->sendTemplate($address, '@emails/provider-balance.twig', $data + ['locale' => $admin->getLanguage()->value]); }
            }
        } catch (\Throwable $error) {
            // Warning the admins must never break the generation that noticed the problem.
            error_log('provider alert: ' . $error->getMessage());
        }
    }
}
