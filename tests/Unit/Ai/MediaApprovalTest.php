<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Tools\Media\MediaApproval;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

/** A creation waits for the person's agreement above the threshold (e12), in the chat too (22/12). */
final class MediaApprovalTest extends TestCase
{
    public function testAPricyCreationWaitsForTheAgreementAndNothingElseDoes(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $approval = new MediaApproval($this->createMock(CostCalculator::class), 300);
        $chat = Fixtures::conversation($workspace, $user);
        $page = Fixtures::conversation($workspace, $user);
        $page->addMeta('editor_document_id', '01a0f6a5-8dc5-7294-a72e-925ee3b35dd3');

        $asked = $approval->ask($page, 924.0, ['prompt' => 'A bottle'], 'video');
        self::assertNotNull($asked);
        $payload = json_decode($asked->content, true);
        self::assertTrue($payload['needs_approval']);
        self::assertSame(924, (int) $payload['price_credits']);
        self::assertSame(0.0, (float) $asked->cost->value);

        self::assertNull($approval->ask($page, 8.25, [], 'image'));
        self::assertNotNull($approval->ask($chat, 924.0, [], 'video'));

        // The model's word alone is no agreement: the price announced, then the person's message.
        self::assertNotNull($approval->ask($chat, 924.0, ['confirmed' => true], 'video'));
        $answer = Fixtures::assistantMessage($chat, Fixtures::userMessage($chat, $user, 'Une vidéo'), '');
        $answer->setParts(new PartCollection([new ToolPart('c1', 'generate_video', [], 'result', $asked->content)]));
        self::assertNotNull($approval->ask($chat, 924.0, ['confirmed' => true], 'video'));
        Fixtures::userMessage($chat, $user, 'Oui');
        self::assertNull($approval->ask($chat, 924.0, ['confirmed' => true], 'video'));
        self::assertNotNull($approval->ask($chat, 2000.0, ['confirmed' => true], 'video'));

        // The Studio settings of the composer showed the price already.
        $studio = Fixtures::conversation($workspace, $user);
        Fixtures::userMessage($studio, $user, 'Une vidéo')->addMeta('studio_brief', ['kind' => 'video', 'model' => 'kling']);
        self::assertNull($approval->ask($studio, 924.0, [], 'video'));
    }
}
