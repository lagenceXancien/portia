<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\SavoirFaire;
use PHPUnit\Framework\TestCase;

/** Savoir-faire made by the people of a workspace (lot 7 of « la porte Portia », 15/11). */
final class SavoirFaireTest extends TestCase
{
    public function testTheSheetKeepsWhatIsSavedPersonalUnlessSaidShared(): void
    {
        $sheet = SavoirFaire::sheet(['name' => '  Relancer un devis ', 'when' => 'Quand un devis attend.', 'steps' => '1. Lire.', 'shared' => 'yes', 'extra' => 'x']);
        self::assertSame(['name' => 'Relancer un devis', 'when' => 'Quand un devis attend.', 'steps' => '1. Lire.', 'shared' => false, 'agent' => ''], $sheet);
        self::assertTrue(SavoirFaire::sheet(['shared' => true])['shared']);
        self::assertSame(120, mb_strlen(SavoirFaire::sheet(['name' => str_repeat('é', 300)])['name']));
    }

    public function testTheDocumentAnAgentReadsSaysWhenAndHow(): void
    {
        $content = SavoirFaire::content(['name' => 'Relancer', 'when' => 'Quand un devis attend.', 'steps' => '1. Lire.']);
        self::assertStringStartsWith('# Relancer', $content);
        self::assertStringContainsString("Quand s'en servir** : Quand un devis attend.", $content);
        self::assertStringContainsString('1. Lire.', $content);
    }

    public function testAnAgentIsToldTheListAndToReadOnlyTheOneItNeeds(): void
    {
        self::assertSame('', SavoirFaire::instructions([]));
        $text = SavoirFaire::instructions([['id' => 'abc', 'name' => 'Relancer', 'when' => 'Quand un devis attend.', 'mine' => true, 'updated_at' => null]]);
        self::assertStringContainsString('« Relancer » — Quand un devis attend. (GET /api/library/documents/abc)', $text);
        self::assertStringContainsString('ne les lis pas tous', $text);
    }
}
