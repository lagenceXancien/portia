<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\{AccessDecisionService, AccessResourceDescriptorFactory};
use AgentWork\Application\{ConnectionGrants, MissionAccess, MissionAdministration, MissionBillingInterface, MissionCreditCorrections, MissionFinancialReconciliation, MissionMembership, MissionNotifications, RuntimeComponents};
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Billing\Domain\Services\BillingService;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\Email\EmailService;
use Symfony\Component\HttpClient\MockHttpClient;
use Tests\Support\Fixtures;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

final class MissionNotificationsTest extends TestCase
{
    public function testARoutineWaitingForItsOwnersApprovalSendsTheEmail(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db); [$owner, $workspace] = Fixtures::userAndWorkspace();
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) { UserEntity::class => $owner, WorkspaceEntity::class => $workspace, default => null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership,
            new ConnectionGrants($store, $em, $membership));
        // A routine run: no e-mail asked for, nobody watching, a connector tool waiting for an approval.
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $owner->getId(), 'routine-run',
            ['prompt' => 'Routine', 'sources' => [], 'collaborators' => [], 'connections' => [], 'notify_email' => false, 'configuration' => ['unattended' => true],
                'context_revoked' => false, 'execution_status' => 'waiting_approval', 'attempt_id' => 'attempt'], status: 'waiting_approval');
        $store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'native:op', ['name' => 'ecrire', 'fingerprint' => 'v1'], $mission['id'], 'waiting_approval');
        $sent = [];
        $email = $this->createMock(EmailService::class);
        $email->method('sendTemplateOrFail')->willReturnCallback(function ($to, $template, $data) use (&$sent): void { $sent[] = $data; });

        (new MissionNotifications($store, new RuntimeProfile(['workspace_ids' => [$mission['workspace_id']]]), $access, $email, new CanonicalPublicUrl('example.test')))->dispatch();

        self::assertCount(1, $sent);
        self::assertTrue($sent[0]['needs_action']);
    }

    /** 22/11, « À vous »: a Chat Agent waiting for an approval rings the bell at once; its e-mail waits 30 minutes. */
    public function testAChatAgentsWaitRingsTheBellAtOnceAndMailsOnlyAfterHalfAnHour(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $db->executeStatement('CREATE TABLE notification (id BLOB, workspace_id BLOB, user_id BLOB, kind TEXT, title TEXT, body TEXT, href TEXT, created_at INTEGER, read_at INTEGER)');
        $store = new MissionStore($db); [$owner, $workspace] = Fixtures::userAndWorkspace();
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) { UserEntity::class => $owner, WorkspaceEntity::class => $workspace, default => null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership,
            new ConnectionGrants($store, $em, $membership));
        // Launched from the Chat: no e-mail asked for, someone watching, a tool waiting for an approval.
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $owner->getId(), 'chat-run',
            ['prompt' => 'Chat', 'sources' => [], 'collaborators' => [], 'connections' => [], 'notify_email' => false, 'conversation_id' => 'c-1',
                'configuration' => ['agent_label' => 'Rédacteur'], 'context_revoked' => false, 'execution_status' => 'waiting_approval', 'attempt_id' => 'a'], status: 'waiting_approval');
        $store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'native:op', ['name' => 'ecrire', 'fingerprint' => 'v1'], $mission['id'], 'waiting_approval');
        $sent = 0;
        $email = $this->createMock(EmailService::class);
        $email->method('sendTemplateOrFail')->willReturnCallback(function () use (&$sent): void { $sent++; });
        $bell = new \Shared\Infrastructure\Notifications\Notifications($db);
        $notifications = new MissionNotifications($store, new RuntimeProfile(['workspace_ids' => [$mission['workspace_id']]]), $access, $email, new CanonicalPublicUrl('example.test'), $bell);

        $notifications->dispatch();
        $notifications->dispatch();
        $lines = $bell->latest((string) $owner->getId(), $mission['workspace_id']);
        self::assertSame(['Rédacteur needs your approval'], array_column($lines, 'title'), 'the bell rings once, at once');
        self::assertSame('/app/chat/c-1', $lines[0]['href']);
        self::assertSame(0, $sent, 'no e-mail before 30 minutes');

        // Still waiting half an hour later: the owner is not in Portia, the e-mail goes.
        $db->executeStatement("UPDATE agent_work_record SET created_at = created_at - 1801, next_at = 0 WHERE kind = 'notification'");
        $notifications->dispatch();
        self::assertSame(1, $sent);
        self::assertCount(1, $bell->latest((string) $owner->getId(), $mission['workspace_id']));

        // Approved, it works on for two minutes and ends: the bell says it, no e-mail does.
        $mission = $store->get($mission['id']);
        $mission['status'] = 'succeeded';
        $mission['payload'] = ['execution_status' => 'succeeded', 'attempt_started_at' => time() - 120, 'finished_at' => time()]
            + $mission['payload'];
        $db->executeStatement("UPDATE agent_work_record SET created_at = created_at - 120 WHERE kind = 'mission'");
        $store->save($mission);
        $notifications->dispatch();
        $notifications->dispatch();
        $lines = $bell->latest((string) $owner->getId(), $mission['workspace_id']);
        self::assertSame(['Rédacteur has finished', 'Chat'], [$lines[0]['title'], $lines[0]['body']]);
        self::assertCount(2, $lines);
        self::assertSame(1, $sent);
    }

    /** 25/12: a long work that ends rings the bell of whoever launched it; a short one, or a stopped one, does not. */
    public function testTheEndOfALongWorkRingsTheBellOnce(): void
    {
        $told = static fn (string $status, int $lasted, array $more = []): array => array_values(
            \AgentWork\Application\MissionNotificationRequests::current([
                'id' => 'm', 'status' => $status, 'created_at' => time() - $lasted,
                'payload' => $more + ['created_by_trigger' => 'chat', 'finished_at' => time(), 'configuration' => []],
            ], [])
        );

        self::assertSame([true, null], [$told('succeeded', 180)[0]['bell'], $told('succeeded', 180)[0]['mail_after']]);
        self::assertTrue($told('failed', 180)[0]['bell']);
        self::assertSame([], $told('succeeded', 20), 'They are still in front of it.');
        self::assertSame([], $told('cancelled', 180), 'They stopped it themselves.');
        self::assertSame([], $told('succeeded', 7200, ['finished_at' => time() - 7000]), 'Old news.');
        self::assertSame([], $told('succeeded', 180, ['created_by_trigger' => '0193-routine']), 'A routine has its own notice.');
        // The e-mail they asked for leaves at once, beside the bell.
        self::assertSame([true, 0], [
            $told('succeeded', 180, ['notify_email' => true])[0]['bell'],
            $told('succeeded', 180, ['notify_email' => true])[0]['mail_after'],
        ]);
    }

    /** 17/11: a routine's question reaches its owner; a process step's is a task, told as tasks are. */
    public function testARoutinesQuestionIsToldToItsOwnerAndAProcessStepsIsNot(): void
    {
        $question = fn (string $trigger): array => ['id' => 'm-' . $trigger, 'status' => 'waiting_user', 'payload' => ['created_by_trigger' => $trigger,
            'notify_email' => false, 'configuration' => ['unattended' => true], 'execution_status' => 'waiting_user', 'attempt_id' => 'a']];
        $asking = [['id' => 'op-1', 'status' => 'waiting_answer', 'payload' => []]];

        self::assertCount(1, \AgentWork\Application\MissionNotificationRequests::current($question('0193-routine'), $asking));
        self::assertSame([], \AgentWork\Application\MissionNotificationRequests::current($question('process'), $asking));
    }


    public function testLostTransportResponseRequiresEvidenceBeforeOneAuthorizedRetry(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db); [$owner, $workspace] = Fixtures::userAndWorkspace();
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) { UserEntity::class => $owner, WorkspaceEntity::class => $workspace, default => null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership,
            new ConnectionGrants($store, $em, $membership));
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $owner->getId(), 'notification',
            ['prompt' => 'secret absent du courriel', 'sources' => [], 'collaborators' => [], 'connections' => [], 'notify_email' => true,
                'context_revoked' => false, 'execution_status' => 'waiting_user', 'attempt_id' => 'attempt'], status: 'waiting_user');
        $profile = new RuntimeProfile(['workspace_ids' => [$mission['workspace_id']]]);
        $calls = 0;
        $email = $this->createMock(EmailService::class);
        $email->expects(self::exactly(2))->method('sendTemplateOrFail')->willReturnCallback(function () use (&$calls): void {
            if (++$calls === 1) { throw new \RuntimeException('response lost after possible delivery'); }
        });
        $notifications = new MissionNotifications($store, $profile, $access, $email, new CanonicalPublicUrl('example.test'));
        $notifications->dispatch();
        $job = $store->list('notification', $mission['workspace_id'], $mission['id'])[0];
        self::assertSame('reconciliation', $job['status']);
        self::assertSame('notification_delivery_unknown', $job['payload']['error']);
        self::assertStringNotContainsString('secret', MissionStore::json($job));
        $notifications->dispatch(); self::assertSame(1, $calls, 'An unknown delivery is never retried automatically.');

        $owner->setAdminRole(AdminRoleEntity::superAdministrator());
        $financial = new MissionFinancialReconciliation($store, $access, $this->createMock(MissionBillingInterface::class));
        $corrections = new MissionCreditCorrections($store, $access, $em, $this->createMock(BillingService::class));
        $admin = new MissionAdministration($store, $profile, new AgentsClient(new MockHttpClient(), 'test'), $financial, $corrections, new RuntimeComponents($store));
        $admin->operate($owner, ['mission_id' => $mission['id'], 'action' => 'notification', 'notification_id' => $job['id'],
            'outcome' => 'retry', 'evidence' => 'Vérification transport : aucun message trouvé'], 'retry-once');
        $notifications->dispatch();
        self::assertSame('done', $store->get($job['id'])['status']);
        self::assertSame(2, $calls);

        // Les modèles publiables sont ceux du projet OpenAI des agents, lus
        // chez lui ; les variantes datées et les modèles non textuels sont écartés.
        $client = new AgentsClient(new MockHttpClient(new \Symfony\Component\HttpClient\Response\MockResponse(json_encode(['data' => [
            ['id' => 'gpt-6-astra'], ['id' => 'gpt-5.4-mini'], ['id' => 'gpt-5.4-mini-2026-03-17'], ['id' => 'text-embedding-3-large'], ['id' => 'o4-mini'], ['id' => 'gpt-image-2'],
        ]]), ['response_headers' => ['content-type' => 'application/json']])), 'test');
        $admin = new MissionAdministration($store, $profile, $client, $financial, $corrections, new RuntimeComponents($store));
        self::assertSame(['gpt-5.4-mini', 'gpt-6-astra', 'o4-mini'], array_column($admin->overview($owner)['model_choices'], 'id'));

        // Sans clé, la liste est vide et la raison est dite, rien n'est deviné.
        $admin = new MissionAdministration($store, $profile, new AgentsClient(new MockHttpClient(), ''), $financial, $corrections, new RuntimeComponents($store));
        $report = $admin->overview($owner);
        self::assertSame([], $report['model_choices']);
        self::assertSame('agents_api_key_missing', $report['model_choices_error']);
    }
}
