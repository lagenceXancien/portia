<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\Tools\LastingApproval;
use PHPUnit\Framework\TestCase;

final class LastingApprovalTest extends TestCase
{
    public function testWhatCannotBeUndoneIsApprovedEachTime(): void
    {
        self::assertFalse((new LastingApproval())->allows('GMAIL_SEND_EMAIL'));
        self::assertFalse((new LastingApproval())->allows('deleteFile'));
        self::assertFalse((new LastingApproval())->allows('call_api', ['methode' => 'POST', 'chemin' => '/api/projects']));
        self::assertTrue((new LastingApproval())->allows('GMAIL_CREATE_EMAIL_DRAFT', ['subject' => 'Bonjour']));
    }
}
