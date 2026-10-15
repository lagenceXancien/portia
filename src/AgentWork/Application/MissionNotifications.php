<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Shared\Infrastructure\Email\EmailService;
final class MissionNotifications
{
    public function __construct(private MissionStore $store, private RuntimeProfile $profile, private MissionAccess $access, private EmailService $email, private \Presentation\Security\CanonicalPublicUrl $urls) {}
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
                if (($mission['payload']['notify_email'] ?? false) !== true) { $job['status'] = 'cancelled'; $this->store->save($job); continue; }
                $job['status'] = 'sending';
                $job['payload']['message_id'] = 'mission-' . $job['id'] . '@avatawork.local';
                $job['payload']['send_started_at'] = time();
                $job = $this->store->save($job);
                $this->email->sendTemplateOrFail($user->requireContactEmail()->value, '@emails/mission-notification.twig',
                    ['locale' => $user->getLanguage()->value, 'mission_id' => $mission['id'], 'needs_action' => str_starts_with($job['payload']['status'], 'waiting_'), 'mission_url' => $this->urls->forPath('/app/missions?mission_id=' . rawurlencode($mission['id']))], messageId: 'mission-' . $job['id'] . '@avatawork.local');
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
