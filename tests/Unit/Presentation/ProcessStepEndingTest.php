<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\Services\ProcessSteps;
use Presentation\Services\TaskNotices;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\Fixtures;

/** Audit 22/12: a step ticked is never told as done, and a folder put in a team says who gains access. */
final class ProcessStepEndingTest extends TestCase
{
    public function testHowAStepEndedIsKnownAndWhoGainsAccessIsSaid(): void
    {
        $steps = (new ReflectionClass(ProcessSteps::class))->newInstanceWithoutConstructor();
        self::assertSame('ticked', $steps->ending(['type' => 'task'], []));
        self::assertSame('ticked', $steps->ending(['type' => 'document'], []));
        self::assertSame('filed', $steps->ending(['type' => 'document'], ['document_id' => 'd']));
        self::assertSame('answered', $steps->ending(['type' => 'approval'], []));
        // The mail's task cannot be read: never told as sent.
        self::assertSame('ticked', $steps->ending(['type' => 'approval'], ['has_mail' => true]));
        self::assertSame('skipped', $steps->ending(['type' => 'task'], ['skipped' => true]));
        self::assertSame('done_by_portia', $steps->ending(['type' => 'agent'], []));

        $notices = $this->createMock(TaskNotices::class);
        $notices->method('within')->willReturnCallback(static fn ($person, callable $line): string => $line());
        (new ReflectionProperty(ProcessSteps::class, 'notices'))->setValue($steps, $notices);
        [$reader] = Fixtures::userAndWorkspace();
        $node = ['type' => 'folder', 'label' => 'File'];
        $line = static fn (array $step): ?string => $steps->autoStepTimelineSummary($node, $step, '', $reader);
        self::assertSame('File', $line(['team' => 'Sales']));
        self::assertStringContainsString('3 people', (string) $line(['team' => 'Sales', 'gained' => 3]));
        self::assertStringContainsString('whole workspace', (string) $line(['team' => 'Sales', 'gained' => 1, 'gained_all' => true]));
    }
}
