<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\Services\ActionWording;

/** 08/12: when the model cannot word an action, its name still reads as words, not as a code. */
final class ActionWordingTest extends TestCase
{
    public function testANameIsMadeReadable(): void
    {
        $this->assertSame('Create draft', ActionWording::plain('OUTLOOK_CREATE_DRAFT', 'Outlook'));
        $this->assertSame('To recipients', ActionWording::plain('to_recipients', ''));
        $this->assertSame('User id', ActionWording::plain('userId', ''));
        $this->assertSame('Get file', ActionWording::plain('GOOGLE_DRIVE_GET_FILE', 'google drive'));
    }
}
