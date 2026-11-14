<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\AgentSketch;
use AgentWork\Domain\MissionException;
use PHPUnit\Framework\TestCase;

/** « Describe your agent » (14/11): what the AI answers is kept to what the owner's sheet offers. */
final class AgentSketchTest extends TestCase
{
    private const TOOLS = [['name' => 'read_selected_document', 'label' => 'Lire', 'description' => 'Lit un document. Puis le reste.']];
    private const CONNECTORS = [['toolkit' => 'outlook', 'label' => 'Outlook']];

    public function testTheAnswerIsKeptToWhatTheSheetOffers(): void
    {
        $answer = "Voici la fiche :\n```json\n" . json_encode([
            'name' => 'Suivi prospects', 'role' => 'Commercial', 'usage' => 'Suivre un nouveau prospect.',
            'instructions' => "1. Pose les questions.\n2. Prépare les mails.",
            'tools' => ['read_selected_document', 'delete_everything'], 'connectors' => ['outlook', 'slack'],
            'gestures' => ['folder_give_task', 'folder_notify', 'drop_table'], 'gestures_ask' => ['folder_notify', 'folder_set_stage'],
            'portia_access' => ['folders' => 'write', 'library' => 'read', 'documents' => 'everything'], 'automation' => true,
        ]) . "\n```";

        $sheet = AgentSketch::sheet($answer, 'claude-sonnet-5-5', self::TOOLS, self::CONNECTORS);

        self::assertSame('Suivi prospects', $sheet['name']);
        self::assertSame('claude-sonnet-5-5', $sheet['model']);
        self::assertSame(['read_selected_document'], $sheet['tools']);
        self::assertSame(['outlook'], $sheet['connectors']);
        self::assertSame(['folder_give_task', 'folder_notify'], $sheet['gestures']);
        // Only a gesture it has can ask first.
        self::assertSame(['folder_notify'], $sheet['gestures_ask']);
        self::assertSame(['folders' => 'write', 'pages' => 'write', 'library' => 'read', 'documents' => 'write', 'media' => 'write', 'documents_scope' => 'workspace'], $sheet['portia_access']);
        self::assertTrue($sheet['automation']);
        // The choices reach the model in short.
        self::assertStringContainsString('- read_selected_document: Lire — Lit un document.', AgentSketch::system(self::TOOLS, self::CONNECTORS));
    }

    public function testAnAnswerWithoutInstructionsIsAFailure(): void
    {
        $this->expectException(MissionException::class);
        AgentSketch::sheet('Désolé, je ne peux pas.', 'm', self::TOOLS, self::CONNECTORS);
    }
}
