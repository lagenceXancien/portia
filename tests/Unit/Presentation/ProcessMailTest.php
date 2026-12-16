<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Application\MissionGestures;
use PHPUnit\Framework\TestCase;
use Presentation\Validation\ValidationException;
use Presentation\Services\ProcessMailSender;

/** A mail an Agent step prepares, shown in the next approval, corrected and sent from it (lot 2, 15/11). */
final class ProcessMailTest extends TestCase
{
    private const PREPARED = ['to' => 'contact@exemple.ci', 'subject' => 'Votre brief', 'body' => 'Bonjour, pourriez-vous nous envoyer le brief ?'];

    public function testOnlyAnAgentWorkingInAProcessMayPrepareAMail(): void
    {
        $process = ['payload' => ['created_by_trigger' => 'process', 'configuration' => ['gestures' => MissionGestures::NAMES]]];
        $chat = ['payload' => ['created_by_trigger' => 'chat', 'configuration' => ['gestures' => MissionGestures::NAMES]]];
        $bare = ['payload' => ['created_by_trigger' => 'process', 'configuration' => ['gestures' => []]]];

        self::assertContains(MissionGestures::MAIL, MissionGestures::names($process, ['work_folder']));
        self::assertNotContains(MissionGestures::MAIL, MissionGestures::names($chat, ['work_folder']));
        self::assertSame([MissionGestures::MAIL], MissionGestures::names($bare, ['work_folder']));
    }

    public function testWhatThePersonCorrectedIsWhatLeavesAndAnEmptyFieldKeepsThePreparedOne(): void
    {
        $mail = ProcessMailSender::edited(['to' => ' awa@exemple.ci ', 'body' => 'Bonjour Awa, le brief, s’il vous plaît.'], self::PREPARED);

        self::assertSame(['to' => 'awa@exemple.ci', 'subject' => 'Votre brief', 'body' => 'Bonjour Awa, le brief, s’il vous plaît.'], $mail);
        self::assertSame(self::PREPARED, ProcessMailSender::edited(null, self::PREPARED));
    }

    public function testAMailWithoutAValidAddressOrTextIsNotSent(): void
    {
        $this->expectException(ValidationException::class);
        ProcessMailSender::edited(['to' => 'pas une adresse'], self::PREPARED);
    }

    public function testAMailEmptiedOfItsTextIsNotSent(): void
    {
        $this->expectException(ValidationException::class);
        ProcessMailSender::edited(['body' => '   '], self::PREPARED);
    }
}
