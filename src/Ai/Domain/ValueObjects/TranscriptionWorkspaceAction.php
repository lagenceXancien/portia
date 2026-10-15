<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

enum TranscriptionWorkspaceAction: string
{
    case SUMMARY = 'summary';
    case ACTION_ITEMS = 'action_items';
    case MEETING_NOTES = 'meeting_notes';
    case FOLLOW_UP_EMAIL = 'follow_up_email';

    /**
     * @return array<int,string>
     */
    public static function values(): array
    {
        return array_map(
            static fn(self $action): string => $action->value,
            self::cases()
        );
    }

    public function label(): string
    {
        $label = match ($this) {
            self::SUMMARY => 'Summary',
            self::ACTION_ITEMS => 'Action items',
            self::MEETING_NOTES => 'Meeting notes',
            self::FOLLOW_UP_EMAIL => 'Follow-up email',
        };

        return function_exists('__') ? __($label) : $label;
    }

    public function promptTask(): string
    {
        return match ($this) {
            self::SUMMARY => implode("\n", [
                'Crée une synthèse de travail concise à partir de la transcription.',
                'Réponds en français.',
                'Utilise cette structure :',
                '# Résumé',
                '## Vue d’ensemble',
                '## Points clés',
                '## Questions ouvertes',
                'Mentionne les timestamps quand ils aident à vérifier un point important.',
            ]),

            self::ACTION_ITEMS => implode("\n", [
                'Extrais les actions concrètes à faire à partir de la transcription.',
                'Réponds en français.',
                'Retourne un tableau Markdown strict. Chaque ligne du tableau doit être sur sa propre ligne.',
                'N’ajoute pas de prose avant ou après le tableau, sauf s’il n’y a aucune action.',
                'Utilise cette structure :',
                '# Actions à faire',
                '| Action | Responsable | Échéance | Preuve / timestamp |',
                '| --- | --- | --- | --- |',
                'Utilise "Non précisé" quand le responsable ou l’échéance manque.',
                'N’invente aucune action qui n’est pas fondée sur la transcription.',
            ]),

            self::MEETING_NOTES => implode("\n", [
                'Transforme la transcription en compte rendu clair.',
                'Réponds en français.',
                'Utilise cette structure :',
                '# Compte rendu',
                '## Contexte',
                '## Discussion',
                '## Participants',
                '## Décisions',
                '## Actions à faire',
                '## Questions',
                // 28/09 (t05) : responsables et échéances, comme la liste d'actions ; les voix sont séparées.
                'Sous « Participants », liste les intervenants (Intervenant A, B…) et leur rôle quand la transcription le dit. '
                    . 'Donne le nom d’un intervenant seulement s’il est prononcé dans la transcription ; sinon garde « Intervenant A ».',
                'Sous « Actions à faire », un tableau Markdown : | Action | Responsable | Échéance | Moment |. '
                    . 'Le responsable est l’intervenant qui s’engage ; « Non précisé » quand le responsable ou l’échéance manque.',
                'Utilise les timestamps pour les décisions, les actions et les affirmations importantes quand c’est utile.',
            ]),

            self::FOLLOW_UP_EMAIL => implode("\n", [
                'Rédige un email de suivi pratique en te basant uniquement sur la transcription.',
                'Réponds en français.',
                'Utilise cette structure :',
                '# Email de suivi',
                '## Objet',
                '## Corps',
                'Si le destinataire, l’expéditeur ou la relation exacte ne sont pas clairs, garde une formulation générique.',
                'N’invente aucun nom, délai, offre ou engagement.',
            ]),
        };
    }
}
