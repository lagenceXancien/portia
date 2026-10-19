<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Application\MissionNotificationRequests;
use PHPUnit\Framework\TestCase;
final class NotificationRequestsTest extends TestCase
{
    public function testEachQuestionIsAnnouncedOnceAndAnsweringItStopsTheReminder(): void
    {
        $mission = ['id' => 'mission', 'status' => 'waiting_user', 'payload' => ['notify_email' => true, 'attempt_id' => 'attempt']];
        $first = ['id' => 'q1', 'status' => 'waiting_answer', 'payload' => []];
        $second = ['id' => 'q2', 'status' => 'waiting_answer', 'payload' => []];

        $both = MissionNotificationRequests::current($mission, [$first, $second]);
        self::assertCount(2, $both);

        $first['status'] = 'done';
        $remaining = MissionNotificationRequests::current($mission, [$first, $second]);
        self::assertCount(1, $remaining);
        self::assertSame([], array_diff_key($remaining, $both), 'répondre ne doit pas réannoncer l’autre question');
    }

    public function testResolvingOneApprovalDoesNotRenotifyTheOther(): void
    {
        $mission = ['id' => 'mission', 'status' => 'waiting_approval', 'payload' => ['notify_email' => true, 'attempt_id' => 'attempt']];
        $a = ['id' => 'a', 'status' => 'waiting_approval', 'payload' => ['fingerprint' => 'a-version']];
        $b = ['id' => 'b', 'status' => 'waiting_approval', 'payload' => ['fingerprint' => 'b-version']];
        $both = MissionNotificationRequests::current($mission, [$a, $b]);
        self::assertCount(2, $both);
        $a['status'] = 'approved';
        $remaining = MissionNotificationRequests::current($mission, [$a, $b]);
        self::assertCount(1, $remaining); self::assertSame([], array_diff_key($remaining, $both));
        $b['payload']['fingerprint'] = 'modified';
        self::assertCount(1, array_diff_key(MissionNotificationRequests::current($mission, [$a, $b]), $both));
        $mission['payload']['context_revoked'] = true;
        self::assertSame([], MissionNotificationRequests::current($mission, [$b]));
    }
    public function testOldActionAndOldAttemptBecomeObsolete(): void
    {
        $mission = ['id' => 'mission', 'status' => 'waiting_budget', 'payload' => ['notify_email' => true, 'credit_cap' => 20]];
        $old = MissionNotificationRequests::current($mission, []);
        $mission['payload']['credit_cap'] = 30;
        self::assertCount(1, array_diff_key(MissionNotificationRequests::current($mission, []), $old));
        $mission['status'] = 'running'; self::assertSame([], MissionNotificationRequests::current($mission, []));
        $mission['status'] = 'succeeded'; $done = MissionNotificationRequests::current($mission, []);
        $mission['payload']['attempt_id'] = 'next';
        self::assertCount(1, array_diff_key(MissionNotificationRequests::current($mission, []), $done));
    }
}
