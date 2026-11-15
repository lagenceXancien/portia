<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\AgentSheet;
use PHPUnit\Framework\TestCase;

/** Making an Agent in the chat (14/11): what the chat writes is kept to what the owner's page offers. */
final class AgentSheetTest extends TestCase
{
    private const MODELS = [
        ['id' => 'claude-sonnet-5-5', 'label' => 'Claude Sonnet 5.5', 'tools' => [['name' => 'read_selected_document', 'label' => 'Lire', 'description' => 'Lit un document. Puis le reste.']]],
        ['id' => 'gpt-6', 'label' => 'GPT 6', 'tools' => [['name' => 'web_search', 'label' => 'Chercher', 'description' => 'Cherche sur le web.']]],
    ];
    private const CONNECTORS = [['toolkit' => 'outlook', 'label' => 'Outlook']];

    public function testASheetIsKeptToWhatThePageOffers(): void
    {
        $sheet = AgentSheet::sheet([
            'name' => 'Suivi prospects', 'role' => 'Commercial', 'usage' => 'Suivre un nouveau prospect.', 'model' => 'unknown',
            'instructions' => "1. Pose les questions.\n2. Prépare les mails.",
            'tools' => ['read_selected_document', 'web_search', 'delete_everything'], 'connectors' => ['outlook', 'slack'],
            'gestures' => ['folder_give_task', 'folder_notify', 'drop_table'], 'gestures_ask' => ['folder_notify', 'folder_set_stage'],
            'portia_access' => ['folders' => 'write', 'library' => 'read', 'documents' => 'everything'], 'automation' => true,
        ], self::MODELS, self::CONNECTORS);

        self::assertSame('claude-sonnet-5-5', $sheet['model']);
        // The actions of the model chosen, never another model's.
        self::assertSame(['read_selected_document'], $sheet['tools']);
        self::assertSame(['outlook'], $sheet['connectors']);
        self::assertSame(['folder_give_task', 'folder_notify'], $sheet['gestures']);
        self::assertSame(['folder_notify'], $sheet['gestures_ask']);
        self::assertSame(['folders' => 'write', 'pages' => 'write', 'library' => 'read', 'documents' => 'write', 'media' => 'write', 'documents_scope' => 'workspace'], $sheet['portia_access']);
        self::assertTrue($sheet['automation']);
        self::assertSame(['web_search'], AgentSheet::sheet(['model' => 'gpt-6', 'tools' => ['web_search', 'read_selected_document']], self::MODELS, [])['tools']);
    }

    public function testTheGuideListsWhatAnAgentMayUse(): void
    {
        $guide = AgentSheet::guide(self::MODELS, self::CONNECTORS);
        // No action to tick since 15/11: the Agent has them all, its access in Portia decides.
        self::assertStringNotContainsString('read_selected_document', $guide);
        self::assertStringContainsString('portia_access', $guide);
        self::assertStringContainsString('- claude-sonnet-5-5: Claude Sonnet 5.5', $guide);
        self::assertStringContainsString('- outlook: Outlook', $guide);
        self::assertStringContainsString('- none', AgentSheet::guide(self::MODELS, []));
    }
}
