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

    /** 08/12: each field gets the input its schema asks for, a file being a document of the Library. */
    public function testEachFieldGetsItsInput(): void
    {
        $file = ['anyOf' => [['type' => 'object', 'properties' => ['portia_document_id' => ['type' => 'string']]], ['type' => 'object', 'file_uploadable' => true]]];
        $this->assertSame(['input' => 'file'], \Presentation\Services\ProcessActions::input($file));
        $this->assertSame(['input' => 'files'], \Presentation\Services\ProcessActions::input(['type' => 'array', 'items' => $file]));
        $this->assertSame(['input' => 'switch'], \Presentation\Services\ProcessActions::input(['type' => 'boolean']));
        $this->assertSame(['input' => 'choice', 'options' => ['low', 'high']], \Presentation\Services\ProcessActions::input(['type' => 'string', 'enum' => ['low', 'high']]));
        $this->assertSame(['input' => 'number'], \Presentation\Services\ProcessActions::input(['type' => 'integer']));
        $this->assertSame(['input' => 'list'], \Presentation\Services\ProcessActions::input(['type' => 'array', 'items' => ['type' => 'string']]));
        $this->assertSame(['input' => 'text'], \Presentation\Services\ProcessActions::input(['type' => 'string']));
    }
}
