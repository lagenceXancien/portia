<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Infrastructure\Services\Tools\ProcessDrawingContext;
use PHPUnit\Framework\TestCase;
use Presentation\Services\ProcessTags;
use Presentation\Services\ProcessTemplates;

/** The side chat of the Processes page (12/11): who may change a process, and what the assistant is taught. */
final class ProcessChatTest extends TestCase
{
    public function testAMemberChangesOnlyTheDraftTheyStarted(): void
    {
        $draft = ['status' => ProcessTemplates::DRAFT, 'owner_id' => 'awa'];

        self::assertTrue(ProcessTemplates::mayEdit($draft, 'awa', false));
        self::assertFalse(ProcessTemplates::mayEdit($draft, 'yann', false));
        self::assertFalse(ProcessTemplates::mayEdit($draft, '', false));
        // Once published it is the managers', its starter included.
        self::assertFalse(ProcessTemplates::mayEdit(['status' => 'active'] + $draft, 'awa', false));
        self::assertTrue(ProcessTemplates::mayEdit(['status' => 'active'] + $draft, 'yann', true));
    }

    /** What the guide teaches is what Portia reads: every form it shows becomes its block, none is refused. */
    public function testTheGuideWritesWhatPortiaReads(): void
    {
        $guide = (string) (new ProcessDrawingContext())->getSystemInstructions();
        self::assertStringContainsString('```processus', $guide);
        self::assertStringContainsString('Never invent an Agent', $guide);
        self::assertStringContainsString('Never write that link when the quote does not give the address', $guide);

        $text = <<<'TEXT'
            [Processus : Devis ; description : Du brief au devis signé. ; lancé par : @Direction ; au lancement, demander : Client, Urgent oui/non, Taille (A / B / C), Livraison (date) ; délais : jours ouvrés]
            [Phase : Préparer ; délai : 21 jours
              [Tâche : Chiffrer pour {Client} ; qui : @Direction ; délai : 5 jours ouvrés ; message : « Bonjour »]
              [Agent : Lire le brief ; agent : Lecteur de brief ; consigne : Résume le brief.]
              [Si : {Urgent} = oui ; si oui → #valider ; si non → #choisir]
              [Choix #choisir : Quel format ? ; qui : @Direction ; si « Court » → #valider ; si « Long » → #valider]
            ]
            [Validation #valider : Valider le devis ; qui : @Direction ; si oui → #client ; si non → #fin]
            [Avis du client #client : Réponse du client ; délai : 7 jours ; relance : 3 jours, 7 jours, puis 14 jours ; si pas de réponse : attendre ; si oui → #ranger ; si non → #fin ; si refus → #fin]
            [Dossier #ranger : Ranger le dossier ; sous-dossiers : Devis, Contrat]
            [Désigner : Qui suit le client ? ; qui : @Direction ; parmi : @Direction ; devient : @Suivi]
            [Répartir : Distribuer le travail ; qui : @Suivi]
            [Demander : Compléter ; qui : @Suivi ; questions : Budget, Signé oui/non]
            [Réunion : Lancer le projet ; qui : @Suivi ; délai : 3 jours]
            [Document : Le contrat signé ; qui : @Suivi ; relance : tous les 3 jours]
            [Présentation client : Envoyer la présentation ; qui : @Suivi]
            [Prévenir : Dire que c'est signé ; qui : @Direction ; message : « Signé »]
            [Attendre : Laisser passer ; pendant : 3 jours]
            [Jalon : Projet lancé]
            [Fin #fin]
            TEXT;
        $read = ProcessTags::read($text);
        $types = array_values(array_filter(array_map(
            static fn (array $segment): string => (string) ($segment['step']['type'] ?? ''),
            $read['segments'],
        )));

        self::assertSame('Devis', $read['name']);
        self::assertTrue($read['working_days']);
        self::assertCount(4, $read['ask']);
        self::assertNotContains('todo', $types);
        foreach (['task', 'agent', 'if', 'choice', 'approval', 'client', 'folder', 'designate', 'share', 'ask', 'meeting', 'document', 'present', 'notify', 'wait', 'milestone', 'end'] as $type) {
            self::assertContains($type, $types, $type);
        }
        self::assertSame([], array_values(array_filter($read['notes'], static fn (array $note): bool => $note['level'] !== 'ok')), json_encode($read['notes'], JSON_UNESCAPED_UNICODE));
    }
}
