<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Shared\Infrastructure\Email\EmailService;
final class MissionNotifications
{
    public function __construct(private MissionStore $store, private RuntimeProfile $profile, private MissionAccess $access, private EmailService $email, private \Presentation\Security\CanonicalPublicUrl $urls,
        private ?\Shared\Infrastructure\Notifications\Notifications $bell = null, private ?\Shared\Infrastructure\I18n\LocaleTranslator $locales = null) {}
    public function dispatch(): void
    {
        foreach ($this->profile->get('workspace_ids', []) as $ws) {
            foreach ($this->store->all('mission', $ws) as $mission) {
                foreach (MissionNotificationRequests::current($mission, $this->store->all('operation', $ws, $mission['id'])) as $key => $request) {
                    $this->store->create('notification', $ws, $mission['owner_id'], $key, $request, $mission['id']);
                }
            }
        }
        foreach ($this->store->due('notification') as $job) {
            $lease = $this->store->claim($job['id'], 120); if (!$lease) { continue; }
            try {
                $mission = $this->store->get($job['parent_id']);
                $current = MissionNotificationRequests::current($mission, $this->store->all('operation', $mission['workspace_id'], $mission['id']));
                if (!isset($current[$job['payload']['request_key'] ?? ''])) { $job['status'] = 'cancelled'; $this->store->save($job); continue; }
                [$workspace, $user] = $this->access->identities($mission);
                $this->access->assert($mission, $workspace, $user);
                // The mail and the bell name the Agent and open where it waits: its conversation (17/11).
                $agent = trim((string) ($mission['payload']['configuration']['agent_label'] ?? '')) ?: 'Agent';
                $conversation = $mission['payload']['conversation_id'] ?? null;
                $path = is_string($conversation) && $conversation !== '' ? '/app/chat/' . $conversation : '/app/missions?mission_id=' . rawurlencode($mission['id']);
                // « À vous » (22/11): a question, an approval or a budget rings the bell once, at once. So does the
                // end of a long work, for whoever left its conversation meanwhile (25/12).
                $status = (string) $job['payload']['status'];
                $waits = str_starts_with($status, 'waiting_');
                if (($job['payload']['bell'] ?? $waits) && empty($job['payload']['rung']) && $this->bell !== null) {
                    $line = match ($status) {
                        'waiting_approval' => fn (): string => __(':agent needs your approval', [':agent' => $agent]),
                        'waiting_budget' => fn (): string => __(':agent has reached its budget', [':agent' => $agent]),
                        'succeeded' => fn (): string => __(':agent has finished', [':agent' => $agent]),
                        'failed' => fn (): string => __(':agent could not finish', [':agent' => $agent]),
                        default => fn (): string => __(':agent asks you a question', [':agent' => $agent]),
                    };
                    $this->bell->notify(
                        (string) $user->getId(),
                        $mission['workspace_id'],
                        'agent',
                        $this->locales?->within($user->getLanguage()->value, $line) ?? $line(),
                        $path,
                        $waits ? null : mb_substr((string) ($mission['payload']['prompt'] ?? ''), 0, 140),
                    );
                    $job['payload']['rung'] = true;
                    $job = $this->store->save($job);
                }
                if (array_key_exists('mail_after', $job['payload']) && $job['payload']['mail_after'] === null) {
                    $job['status'] = 'done';
                    $this->store->save($job);
                    continue;
                }
                // Its e-mail waits: still waiting after 30 minutes, the owner is not in Portia to see it.
                $mailAt = (int) $job['created_at'] + (int) ($job['payload']['mail_after'] ?? 0);
                if ($mailAt > time()) {
                    $job['next_at'] = $mailAt;
                    $this->store->save($job);
                    continue;
                }
                $job['status'] = 'sending';
                $job['payload']['message_id'] = 'mission-' . $job['id'] . '@avatawork.local';
                $job['payload']['send_started_at'] = time();
                $job = $this->store->save($job);
                $this->email->sendTemplateOrFail($user->requireContactEmail()->value, '@emails/mission-notification.twig',
                    ['locale' => $user->getLanguage()->value, 'agent' => $agent, 'needs_action' => str_starts_with($job['payload']['status'], 'waiting_'), 'mission_url' => $this->urls->forPath($path)], messageId: 'mission-' . $job['id'] . '@avatawork.local');
                $job['status'] = 'done'; $this->store->save($job);
            } catch (\Throwable $error) {
                $job = $this->store->get($job['id']); $job['payload']['attempts'] = ($job['payload']['attempts'] ?? 0) + 1;
                if ($error instanceof \AgentWork\Domain\MissionException && in_array($error->httpStatus, [401, 403, 404], true)) {
                    $job['status'] = 'cancelled'; $this->store->save($job); continue;
                }
                // The transport may have accepted the message before its response
                // was lost. Do not send it again until an operator reconciles it.
                $job['status'] = 'reconciliation';
                $job['payload']['error'] = 'notification_delivery_unknown';
                $job['payload']['last_error_class'] = $error::class;
                $this->store->save($job);
            } finally { $this->store->release($job['id'], $lease); }
        }
    }
}
