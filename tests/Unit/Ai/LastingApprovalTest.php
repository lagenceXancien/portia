<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\Tools\LastingApproval;
use PHPUnit\Framework\TestCase;

final class LastingApprovalTest extends TestCase
{
    public function testWhatCannotBeUndoneIsApprovedEachTime(): void
    {
        self::assertFalse(LastingApproval::allowed('GMAIL_SEND_EMAIL'));
        self::assertFalse(LastingApproval::allowed('deleteFile'));
        self::assertFalse(LastingApproval::allowed('call_api', ['methode' => 'POST', 'chemin' => '/api/projects']));
        self::assertTrue(LastingApproval::allowed('GMAIL_CREATE_EMAIL_DRAFT', ['subject' => 'Bonjour']));
    }
}
