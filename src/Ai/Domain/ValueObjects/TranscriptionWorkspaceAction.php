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
                'Write the notes of this meeting in the language spoken in the transcription.',
                'Read the whole transcription, from its first line to its last, and cover every subject, '
                    . 'even one discussed briefly near the end or between two others.',
                'Group the notes by theme, with no introduction: one ## heading per theme actually discussed, '
                    . 'four to eight for a long meeting, the last one for the decisions and next steps.',
                'Under each theme, one bullet per point: a short factual phrase ending with the time it starts, '
                    . 'in square brackets, exactly as written in the transcription, e.g. [12:34] or [01:02:03].',
                'Under each point, two to four indented sub-bullets with the concrete facts: who, what, '
                    . 'figures, reasons, what was decided or left open. No filler, no general remark.',
                'Refer to a voice exactly as the transcription names it (« Speaker A » stays « Speaker A »); '
                    . 'never guess a name in the notes.',
                'Do not list the actions in the notes: they go in the comment below.',
                'After the notes, on a line of its own, add an HTML comment with the first names that clearly '
                    . 'belong to an unnamed voice because someone addresses it by that name or it introduces itself: '
                    . '<!-- speakers: {"A": {"name": "Awa", "at": "32:10"}} -->. '
                    . 'Write <!-- speakers: {} --> when none is certain.',
                'On one more line, add an HTML comment with every task, commitment or follow-up that someone '
                    . 'takes on or is asked to do, the small ones too; a long meeting usually has ten or more: '
                    . '<!-- actions: {"heading": "Action items", "unassigned": "Unassigned", "items": [{"title": '
                    . '"Send the quote", "who": "Speaker B", "due": "2026-11-07", "at": "00:32", "details": [], '
                    . '"portia": true}]} -->.',
                '"heading" and "unassigned" are in the language of the meeting. "title" is short and starts with '
                    . 'a verb, in that language. "who" is the person who must do it, written exactly as the '
                    . 'transcription names them, or their name if they are only mentioned, or null. "due" is the '
                    . 'date if one is said, worked out from the date of the meeting, or null. "details" holds up '
                    . 'to four short sentences only when the action needs explaining, else stays empty. '
                    . '"portia" is true when an assistant could do the work from what was said, by writing, '
                    . 'summarising or researching (a draft, an email, a plan, a comparison), and false when it '
                    . 'takes a person: calling someone, deciding, attending, or a tool it has no access to.',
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
