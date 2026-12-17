<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Presentation\Services\ProcessSteps;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;

/**
 * The questions an Agent's step asked the person (`agent_question`), answered from the chat in their words
 * (essai 17/12): the chat could tell the question and had no way to hand the answer on.
 */
final class AgentQuestions
{
    public function __construct(
        private WorkFolderTaskRepositoryInterface $tasks,
        private MissionStore $store,
        private OperationGateway $operations,
    ) {
    }

    /** @return list<WorkFolderTaskEntity> the open ones given to this person, in this project or below it */
    public function waitingFor(UserEntity $user, WorkFolderEntity $project): array
    {
        $found = [];
        foreach ($this->tasks->filterByWorkspace($project->getWorkspace())->filterByAssignee($user->getId())->open() as $task) {
            if (!is_array(($task->getMetadata() ?? [])['agent_question'] ?? null)) {
                continue;
            }
            for ($folder = $task->getFolder(); $folder !== null; $folder = $folder->getParent()) {
                if ($folder->getId()->equals($project->getId())) {
                    $found[] = $task;
                    break;
                }
            }
        }

        return $found;
    }

    /** @return array<string, mixed> what the Agent asks, every question of it; an approval is given on its own card */
    public static function view(WorkFolderTaskEntity $task): array
    {
        $asked = (array) (($task->getMetadata() ?? [])['agent_question'] ?? []);
        $one = static fn (array $question): array => [
            'question' => (string) ($question['question'] ?? ''),
            'options' => array_values((array) ($question['options'] ?? [])),
        ];

        return [
            'task_id' => (string) $task->getId(),
            'agent' => (string) (($task->getMetadata() ?? [])['process_name'] ?? 'Agent'),
        ] + (($asked['approval'] ?? false) === true
            ? ['asks_approval_for' => (string) ($asked['question'] ?? ''), 'answered_on' => 'its card in the conversation, never by you']
            : ['questions' => array_map($one, [$asked, ...array_values((array) ($asked['more_questions'] ?? []))])]);
    }

    /**
     * Every question of the task answered at once, in order, by its assignee.
     *
     * @param list<string> $answers
     * @return bool false when the question was already closed
     */
    public function answer(WorkFolderTaskEntity $task, UserEntity $user, array $answers): bool
    {
        $asked = (array) (($task->getMetadata() ?? [])['agent_question'] ?? []);
        if (!$task->isAssignee($user) || $asked === [] || ($asked['approval'] ?? false) === true) {
            throw new MissionException('question_not_found', 404);
        }
        $workspaceId = (string) $task->getFolder()->getWorkspace()->getId();
        $operation = $this->store->get((string) $asked['operation_id'], $workspaceId);
        $open = $operation['status'] === 'waiting_answer';
        if ($open) {
            $given = [];
            foreach ([$asked, ...array_values((array) ($asked['more_questions'] ?? []))] as $index => $question) {
                $given[] = self::picked((array) ($question['options'] ?? []), trim((string) ($answers[$index] ?? '')));
            }
            $first = array_shift($given);
            $this->operations->answer($operation, (string) $user->getId(), (string) $asked['fingerprint'], $first['selected'], $first['text'], $given);
        }
        $record = $this->store->byKey(ProcessSteps::AGENT_QUESTION, $workspaceId, (string) $asked['operation_id']);
        if ($record !== null && $record['status'] !== 'done') {
            ProcessSteps::closeQuestion($this->tasks, $this->store, $record, $open || $operation['status'] === 'done');
        }

        return $open;
    }

    /** @return array{selected: list<string>, text: string} one of the options as offered, or the words as said */
    private static function picked(array $options, string $answer): array
    {
        foreach ($options as $option) {
            if (is_string($option) && mb_strtolower(trim($option)) === mb_strtolower($answer)) {
                return ['selected' => [$option], 'text' => ''];
            }
        }

        return ['selected' => [], 'text' => $answer];
    }
}
