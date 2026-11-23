<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\AiContextAccessService;
use Ai\Infrastructure\Services\Tools\WorkFolderContext;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryWorkFolderRepository;
use WorkFolder\Application\Services\WorkFolderContextPackBuilder;
use WorkFolder\Application\Services\WorkFolderContextRetrievalService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/**
 * Lot 8 of « Projets »: the Chat follows the project's style only for a message sent with « Style du projet » on;
 * a conversation in a folder reads its project's style.
 */
final class ProjectStyleInChatTest extends TestCase
{
    public function testTheStyleJoinsTheInstructionsOnlyForAMessageThatAsksForIt(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Promo', $user);
        $project->setBrandKit(['colors' => [['name' => 'Rouge', 'hex' => '#B3262E']], 'tone' => 'Chaleureux',
            'files' => [['id' => '01a1f000-0000-7000-8000-000000000001', 'role' => 'logo']]]);
        $folder = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Visuels', $user))->setParent($project);
        $conversation = Fixtures::conversation($workspace, $user);
        $conversation->addMeta('work_folder_id', (string) $folder->getId());
        $message = Fixtures::userMessage($conversation, $user, 'Une affiche');

        $tool = new WorkFolderContext(
            (new InMemoryWorkFolderRepository())->add($project)->add($folder),
            (new ReflectionClass(WorkFolderContextPackBuilder::class))->newInstanceWithoutConstructor(),
            (new ReflectionClass(WorkFolderContextRetrievalService::class))->newInstanceWithoutConstructor(),
            (new ReflectionClass(AiContextAccessService::class))->newInstanceWithoutConstructor(),
        );

        self::assertStringNotContainsString('style', (string) $tool->getSystemInstructions($message));

        $message->addMeta('project_style', true);
        $instructions = (string) $tool->getSystemInstructions($message);
        self::assertStringContainsString('Follow the style of the project « Promo »', $instructions);
        self::assertStringContainsString('- Colours: Rouge #B3262E', $instructions);
        self::assertStringContainsString('- Tone: Chaleureux', $instructions);
        self::assertStringContainsString('library image 01a1f000-0000-7000-8000-000000000001', $instructions);
    }
}
