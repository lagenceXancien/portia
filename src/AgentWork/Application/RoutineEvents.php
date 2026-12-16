<?php

declare(strict_types=1);

namespace AgentWork\Application;

use Shared\Infrastructure\I18n\LocaleTranslator;
use User\Domain\Entities\UserEntity;

/**
 * What starts a routine besides its schedule (trou n°11, n°12), and what its run is told about it.
 * An event reaches the routines of its folder and of every folder above it: a client's routine hears its projects.
 */
final class RoutineEvents
{
    public const FOLDER_DOCUMENT = 'folder.document_added';
    public const SHAREPOINT_DOCUMENT = 'sharepoint.document_ready';
    public const MEETING = 'meeting.transcribed';
    public const APPROVED = 'presentation.approved';
    public const CHANGES_REQUESTED = 'presentation.changes_requested';
    public const TASK_COMPLETED = 'task.completed';
    public const FOLDER_CREATED = 'folder.created';
    /** A project created in a team (« Projets », 18/11): its own event, apart from a folder made inside a project. */
    public const PROJECT_CREATED = 'project.created';

    public function __construct(private ?LocaleTranslator $locales = null)
    {
    }

    /** Whether a routine watching $routineFolder hears an event of that folder or of one below it. */
    public function reaches(string $routineFolder, array $event): bool
    {
        if (!isset($event['payload']['folder_id'])) {
            return true;
        }
        $folders = $event['payload']['folders'] ?? [$event['payload']['folder_id']];

        return in_array($routineFolder, $folders, true);
    }

    /** The run gets what started it first among its sources, and a line on what happened, in its owner's language. */
    public function intoRun(array $input, array $event, UserEntity $owner): array
    {
        // A mission's own outcome (mission.succeeded, mission.failed) adds nothing, as before.
        if (!isset(self::LINES[(string) ($event['payload']['type'] ?? '')])) {
            return $input;
        }
        $source = $event['payload']['source'] ?? null;
        if (is_array($source)) {
            $others = array_filter($input['sources'] ?? [], static fn ($item): bool => $item !== $source);
            $input['sources'] = array_slice([$source, ...$others], 0, 10);
        }
        $line = $this->locales?->within($owner->getLanguage()->value, fn (): string => self::line($event))
            ?? self::line($event);
        $input['prompt'] = ($input['prompt'] ?? '') . "\n\n" . $line;

        return $input;
    }

    /** What the run is told, by event: English source text, translated in the owner's language. */
    private const LINES = [
        self::FOLDER_DOCUMENT => 'This run was started by a document arriving in the folder: '
            . 'it is the first attached document.',
        self::SHAREPOINT_DOCUMENT => 'This run was started by a SharePoint document becoming ready in the folder: '
            . 'it is the first attached document.',
        self::MEETING => 'This run was started by a meeting transcript arriving in the folder: '
            . 'it is the first attached document.',
        self::APPROVED => 'This run was started by the client approving the presentation “:title”.',
        self::CHANGES_REQUESTED => 'This run was started by the client asking for changes '
            . 'to the presentation “:title”: “:message”',
        self::TASK_COMPLETED => 'This run was started by the task “:title” being completed: '
            . 'its document is the first attached document.',
        self::FOLDER_CREATED => 'This run was started by the folder “:title” being created: '
            . 'it is the first attached source.',
        self::PROJECT_CREATED => 'This run was started by the project “:title” being created: '
            . 'it is the first attached source.',
    ];

    private static function line(array $event): string
    {
        $context = $event['payload']['context'] ?? [];
        $type = (string) ($event['payload']['type'] ?? '');

        return __(self::LINES[$type] ?? self::LINES[self::FOLDER_DOCUMENT], [
            ':title' => (string) ($context['title'] ?? ''),
            ':message' => (string) ($context['message'] ?? ''),
        ]);
    }
}
