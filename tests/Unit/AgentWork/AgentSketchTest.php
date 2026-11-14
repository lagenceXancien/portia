<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\AgentSketch;
use AgentWork\Domain\MissionException;
use PHPUnit\Framework\TestCase;

/** Making an Agent by talking (14/11): what the AI answers is kept to what the owner's page offers. */
final class AgentSketchTest extends TestCase
{
    private const TOOLS = [['name' => 'read_selected_document', 'label' => 'Lire', 'description' => 'Lit un document. Puis le reste.']];
    private const CONNECTORS = [['toolkit' => 'outlook', 'label' => 'Outlook']];

    public function testATurnIsKeptToWhatThePageOffers(): void
    {
        $answer = "Voici :\n```json\n" . json_encode([
            'reply' => 'Je prépare un Agent qui suit vos prospects.',
            'questions' => ['preamble' => 'Deux points :', 'questions' => [
                ['question' => 'Qui valide les mails ?', 'options' => [['label' => 'Moi', 'recommended' => true], ['label' => 'Le directeur', 'description' => 'Avant envoi']]],
                ['question' => 'Une seule option', 'options' => ['Oui']],
                ['question' => '', 'options' => ['A', 'B']],
            ]],
            'ready' => false,
            'sheet' => [
                'name' => 'Suivi prospects', 'role' => 'Commercial', 'usage' => 'Suivre un nouveau prospect.',
                'instructions' => "1. Pose les questions.\n2. Prépare les mails.",
                'tools' => ['read_selected_document', 'delete_everything'], 'connectors' => ['outlook', 'slack'],
                'gestures' => ['folder_give_task', 'folder_notify', 'drop_table'], 'gestures_ask' => ['folder_notify', 'folder_set_stage'],
                'portia_access' => ['folders' => 'write', 'library' => 'read', 'documents' => 'everything'], 'automation' => true,
            ],
        ]) . "\n```";

        $turn = AgentSketch::turn($answer, 'claude-sonnet-5-5', self::TOOLS, self::CONNECTORS);

        self::assertSame('Je prépare un Agent qui suit vos prospects.', $turn['reply']);
        self::assertFalse($turn['ready']);
        // The chat's question card: the questions that hold, with ids, at least two options, « something else » open.
        self::assertSame(['preamble' => 'Deux points :', 'questions' => [[
            'id' => 'q1', 'question' => 'Qui valide les mails ?',
            'options' => [['label' => 'Moi', 'recommended' => true], ['label' => 'Le directeur', 'description' => 'Avant envoi']],
            'multiple' => false, 'allow_other' => true,
        ]]], $turn['questions']);
        $sheet = $turn['sheet'];
        self::assertSame('claude-sonnet-5-5', $sheet['model']);
        self::assertSame(['read_selected_document'], $sheet['tools']);
        self::assertSame(['outlook'], $sheet['connectors']);
        self::assertSame(['folder_give_task', 'folder_notify'], $sheet['gestures']);
        self::assertSame(['folder_notify'], $sheet['gestures_ask']);
        self::assertSame(['folders' => 'write', 'pages' => 'write', 'library' => 'read', 'documents' => 'write', 'media' => 'write', 'documents_scope' => 'workspace'], $sheet['portia_access']);
        self::assertTrue($sheet['automation']);
    }

    public function testASheetLeftOutStaysAsItWas(): void
    {
        $turn = AgentSketch::turn('{"reply": "C’est noté.", "ready": true}', 'm', self::TOOLS, self::CONNECTORS, ['name' => 'Mon Agent', 'tools' => ['read_selected_document']]);
        self::assertSame('Mon Agent', $turn['sheet']['name']);
        self::assertSame(['read_selected_document'], $turn['sheet']['tools']);
        self::assertNull($turn['questions']);
        self::assertTrue($turn['ready']);
    }

    public function testTheModelReadsTheTalkTheSheetAndTheDocuments(): void
    {
        $prompt = AgentSketch::prompt([['role' => 'user', 'text' => 'Un Agent prospects'], ['role' => 'assistant', 'text' => 'Qui valide ?'], ['role' => 'user', 'text' => 'Moi']],
            ['name' => 'Prospects', 'model' => 'secret-engine'], [['name' => 'workflow.docx', 'text' => 'Étape 1 : accueillir.']]);
        self::assertStringContainsString('"name":"Prospects"', $prompt);
        self::assertStringNotContainsString('secret-engine', $prompt);
        self::assertStringContainsString('Document « workflow.docx »', $prompt);
        self::assertStringContainsString("Person: Un Agent prospects\n\nYou: Qui valide ?\n\nPerson: Moi", $prompt);
        self::assertStringContainsString('- read_selected_document: Lire — Lit un document.', AgentSketch::system(self::TOOLS, self::CONNECTORS));
    }

    public function testAnAnswerWithNeitherReplyNorSheetIsAFailure(): void
    {
        $this->expectException(MissionException::class);
        AgentSketch::turn('Désolé, je ne peux pas.', 'm', self::TOOLS, self::CONNECTORS);
    }
}
