<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

enum TranscriptionWorkspaceAction: string
{
    case SUMMARY = 'summary';
    case ACTION_ITEMS = 'action_items';
    case MEETING_NOTES = 'meeting_notes';
    case FOLLOW_UP_EMAIL = 'follow_up_email';
    /** The meeting's one shared report (29/10), written once for everyone who sees the meeting. */
    case MEETING_REPORT = 'meeting_report';
    /** A dictated note as clean text: punctuation, paragraphs, no hesitations (29/10). */
    case CLEAN_TEXT = 'clean_text';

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
            self::MEETING_REPORT => 'Meeting report',
            self::CLEAN_TEXT => 'Clean text',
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

            self::MEETING_REPORT => implode("\n", [
                'Write the meeting report in the language spoken in the transcription, headings included.',
                'Use five sections with a ## heading each, in this order:',
                '1. two or three sentences: what was discussed and what came out of it;',
                '2. the decisions, one bullet each;',
                '3. the actions, one bullet each: what, who, when if said;',
                '4. the main topics, in short paragraphs;',
                '5. the open questions.',
                'Name the sections in the language of the meeting. In French: En bref, Décisions, Actions, '
                    . 'Discussion, Questions ouvertes. In English: In brief, Decisions, Actions, Discussion, '
                    . 'Open questions. In any other language: the same words, translated.',
                'Leave out a section that would be empty, except the first.',
                'End each decision, action and important claim with the time it is said, in square brackets, '
                    . 'exactly as written in the transcription, e.g. [12:34] or [01:02:03].',
                'Refer to a voice exactly as the transcription names it (« Speaker A » stays « Speaker A »); '
                    . 'never guess a name in the report itself.',
                'After the report, on a last line of its own, add an HTML comment listing the first names that clearly '
                    . 'belong to an unnamed voice because someone addresses it by that name or it introduces itself: '
                    . '<!-- speakers: {"A": {"name": "Awa", "at": "32:10"}} -->. '
                    . 'Write <!-- speakers: {} --> when none is certain.',
                'On one more line, add an HTML comment listing the actions, in the language of the meeting: '
                    . '<!-- actions: [{"title": "Send the quote", "who": "Speaker B", "due": "2026-11-07", '
                    . '"at": "00:32"}] -->. "who" is the person who commits to it, written exactly as the '
                    . 'transcription names them, or null. "due" is the date if one is said, worked out from '
                    . 'the date of the meeting, or null. Write <!-- actions: [] --> when there is none.',
            ]),

            self::CLEAN_TEXT => implode("\n", [
                'Rewrite this dictated note as clean text, in the language it was dictated in.',
                'Add punctuation and paragraphs, remove hesitations, repetitions and filler words.',
                'Keep every idea and the speaker’s wording; add nothing, summarise nothing.',
                'No timestamps, no headings unless the speaker dictated them.',
            ]),
        };
    }
}
