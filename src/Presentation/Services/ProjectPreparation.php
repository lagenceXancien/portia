<?php

declare(strict_types=1);

namespace Presentation\Services;

use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Title;
use Billing\Domain\ValueObjects\CreditCount;
use InvalidArgumentException;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\CreateWorkFolderTaskRequestHandler;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * « Préparer le projet avec l'IA » (lot 9 of « Projets »): from its name and what it is about, the AI proposes a few
 * things to do and a first text, put in the project for the person to keep or remove. Sold at the price the window
 * « Nouveau projet » shows, the most the answer can cost in whole credits, debited once both are in the project and
 * never for an answer that cannot be used. The text carries that price, so the project counts it.
 */
final class ProjectPreparation
{
    /** The most the prompt holds: its instructions, a name and what the project is about, cut to SUMMARY. */
    public const INPUT_TOKENS = 2000;
    public const OUTPUT_TOKENS = 2500;
    private const SUMMARY = 2000;
    private const TASKS = 6;

    public function __construct(
        private UtilityModelJson $model,
        private LibraryItemRepositoryInterface $documents,
        private WorkFolderTaskRepositoryInterface $tasks,
        private EditorDocumentFormatter $formatter,
        private ProjectFiling $filing,
    ) {
    }

    /** Null when the workspace may not use the model that prepares: the window then offers nothing. */
    public function price(WorkspaceEntity $workspace): ?CreditCount
    {
        return $this->model->price($workspace, self::INPUT_TOKENS, self::OUTPUT_TOKENS);
    }

    /** @return array{price: CreditCount, text: DocumentEntity, tasks: list<WorkFolderTaskEntity>} */
    public function prepare(WorkFolderEntity $project, UserEntity $user): array
    {
        $workspace = $project->getWorkspace();
        $price = $this->price($workspace) ?? throw new ModelNotAccessibleException($this->model->model());
        $answer = $this->model->quote($workspace, self::prompt($project, $user), self::OUTPUT_TOKENS);

        $body = trim((string) ($answer['text']['body'] ?? ''));
        if ($body === '') {
            throw new InvalidArgumentException('The AI wrote no text.');
        }

        $text = new DocumentEntity($workspace, $user, $this->model->model(), new Title(trim((string) ($answer['text']['title'] ?? '')) ?: $project->getName()));
        $text->setContent(new Content($body));
        $text->setEditorValue($this->formatter->markdownToEditorValue($body));
        $text->setCost($price);
        $text->addMeta('work_folder_name', $project->getName());
        $this->documents->add($text);

        $tasks = [];
        foreach (array_slice(array_filter(array_map(
            fn ($title) => is_string($title) ? mb_substr(trim($title), 0, 255) : '',
            (array) ($answer['tasks'] ?? [])
        )), 0, self::TASKS) as $title) {
            $task = CreateWorkFolderTaskRequestHandler::make($project, $title, null, $user, $this->formatter);
            $this->documents->add($task->getDocument());
            $this->tasks->add($task);
            $tasks[] = $task;
        }

        // Filed as a creation of the project (its Routines hear of it), then the price; both flush.
        $this->filing->file($project, $text, $user);
        $this->model->debit($workspace, $price);

        return ['price' => $price, 'text' => $text, 'tasks' => $tasks];
    }

    private static function prompt(WorkFolderEntity $project, UserEntity $user): string
    {
        $name = $project->getName();
        $about = mb_substr(trim((string) $project->getSummary()), 0, self::SUMMARY) ?: '(not given)';
        $language = $user->getLanguage()->value;

        return <<<PROMPT
            Someone has just created a project named « {$name} ». What it is about: {$about}

            Prepare it for them. Answer with one JSON object and nothing else:
            {"tasks": ["…"], "text": {"title": "…", "body": "…"}}

            - tasks: 3 to 6 things to do for this project, in the order to do them. Each one short (at most 80
              characters), starting with a verb, concrete for this very project.
            - text: the first text this project needs, ready to use: for a promotion its announcement, for a video
              its script, for an event its invitation; when nothing fits, a short brief of the project. A title of a
              few words, and a body of 120 to 300 words in Markdown (paragraphs, a list if useful, no title in it).

            Write in the language of the project's name and of what it is about; when unclear, in {$language}.
            Never invent prices, dates or facts that were not given: leave a blank such as [date] instead.
            PROMPT;
    }
}
