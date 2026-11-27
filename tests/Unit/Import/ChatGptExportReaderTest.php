<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use Import\Infrastructure\Adapters\ChatGpt\ChatGptExportReader;
use Import\Infrastructure\Adapters\ChatGpt\ImportedAttachment;
use Import\Infrastructure\Adapters\ChatGpt\ImportedMessage;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Import des conversations ChatGPT : lecture et nettoyage d'un export de
 * l'extension ChatVault, sur des fixtures anonymisées.
 */
final class ChatGptExportReaderTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../Fixtures/import/chatgpt';

    private const PLAN = self::FIXTURES . '/Plan-marketing-0a1b2c3d/Plan-marketing.json';

    private const WORKSHOP = self::FIXTURES . '/Atelier-idees-1b2c3d4e/Atelier-idees.json';

    public function testLaConversationEstLueNettoyeeEtDatee(): void
    {
        $conversation = (new ChatGptExportReader())->read(self::PLAN);

        self::assertSame('0a1b2c3d-1111-4222-8333-444455556666', $conversation->originalId);
        self::assertSame('Plan marketing Exemple', $conversation->title);
        self::assertSame('2025-03-10T09:00:00+00:00', $conversation->firstMessageAt()->format(DATE_ATOM));
        self::assertSame('2025-03-10T09:05:30+00:00', $conversation->lastMessageAt()->format(DATE_ATOM));
        self::assertSame('2026-10-20T15:46:00+00:00', $conversation->exportedAt?->format(DATE_ATOM));

        $roles = array_map(static fn (ImportedMessage $message): string => $message->role, $conversation->messages);
        self::assertSame(
            ['user', 'assistant', 'user', 'assistant', 'assistant'],
            $roles,
            'tool chatter and blank messages are dropped, a tool image is kept',
        );
        self::assertSame(2, $conversation->droppedMessages, 'the tool instruction and the blank answer');
    }

    public function testLesMarqueursDeCitationEtLesLiensEnDoubleSontRetires(): void
    {
        $conversation = (new ChatGptExportReader())->read(self::PLAN);

        $answer = $conversation->messages[1]->text;
        self::assertSame("Voici le plan.\n\n1. **Cible** : les PME.\n\n2. **Canaux** : réseaux sociaux.", $answer);
        self::assertStringNotContainsString("\u{E200}", $answer);
        self::assertStringNotContainsString('†', $answer);

        $question = $conversation->messages[0];
        self::assertSame(
            "Prépare un plan marketing pour la marque Exemple.\n\n- brief.pdf: https://exemple.test/brief.pdf",
            $question->text,
        );
        self::assertCount(
            1,
            $question->attachments(ImportedAttachment::LINK),
            'the same link given twice is kept once',
        );
    }

    public function testLesPiecesJointesSontClasseesPresentesOuManquantes(): void
    {
        $conversation = (new ChatGptExportReader())->read(self::PLAN);

        $local = $conversation->attachments(ImportedAttachment::LOCAL);
        self::assertCount(2, $local);
        self::assertSame('assets/logo-file-abc.png', $local[0]->localPath);
        self::assertTrue($local[0]->isImage());
        self::assertSame(
            'Ajoute le logo.',
            $conversation->messages[2]->text,
            'a file present in the export adds no line',
        );

        $missing = $conversation->attachments(ImportedAttachment::MISSING);
        self::assertCount(1, $missing);
        self::assertSame('visuel.png', $missing[0]->name);
        self::assertSame(
            ImportedMessage::ASSISTANT,
            $conversation->messages[3]->role,
            'the tool message that produced a file becomes the assistant\'s',
        );
        self::assertSame('- visuel.png (file missing from the export)', $conversation->messages[3]->text);
    }

    public function testUneConversationQuiCommenceParLAssistantDemarreAuPremierMessageUtilisateur(): void
    {
        $conversation = (new ChatGptExportReader())->read(self::WORKSHOP);

        self::assertSame('1b2c3d4e-2222-4333-8444-555566667777', $conversation->originalId);
        self::assertCount(2, $conversation->messages);
        self::assertSame(ImportedMessage::USER, $conversation->messages[0]->role);
        self::assertSame(1, $conversation->droppedMessages);
    }

    public function testLeRapportGlobalEtLesAutresFichiersNeSontPasDesConversations(): void
    {
        $reader = new ChatGptExportReader();

        self::assertFalse($reader->supports(self::FIXTURES . '/ChatGPT-Export-report.json'));
        self::assertFalse($reader->supports(self::FIXTURES . '/Plan-marketing-0a1b2c3d/assets/logo-file-abc.png'));
        self::assertTrue($reader->supports(self::FIXTURES . '/Atelier-idees-1b2c3d4e/Atelier-idees.json'));

        $this->expectException(InvalidArgumentException::class);
        $reader->read(self::FIXTURES . '/ChatGPT-Export-report.json');
    }

    public function testUneConversationSansUrlRecoitUnIdentifiantStable(): void
    {
        $path = sys_get_temp_dir() . '/chatgpt-reader-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($path, json_encode([
            'schema' => ChatGptExportReader::SCHEMA,
            'title' => 'Sans adresse',
            'messages' => [
                ['role' => 'user', 'text' => 'Bonjour', 'timestamp' => '2025-01-01T10:00:00Z'],
                ['role' => 'assistant', 'text' => 'Bonjour !', 'timestamp' => '2025-01-01T10:00:02Z'],
            ],
        ]));
        try {
            $reader = new ChatGptExportReader();
            self::assertSame($reader->read($path)->originalId, $reader->read($path)->originalId);
            self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $reader->read($path)->originalId);
        } finally {
            unlink($path);
        }
    }
}
