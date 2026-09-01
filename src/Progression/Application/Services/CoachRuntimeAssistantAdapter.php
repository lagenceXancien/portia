<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Ai\Application\Commands\CreateConversationCommand;
use Ai\Application\Commands\GenerateMessageCommand;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Title;
use Progression\Domain\Entities\LearningGoalEntity;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class CoachRuntimeAssistantAdapter
{
    public function __construct(
        private CoachRuntimeAssistantResolver $resolver,
        private Dispatcher $dispatcher,
        private LibraryItemRepositoryInterface $libraryItems,
        private CoachLlmModelResolver $modelResolver,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param array<string,mixed> $meta
     */
    public function runJson(
        string $stage,
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $taskPrompt,
        array $meta = []
    ): CoachRuntimeAssistantResult {
        $result = $this->run($stage, $workspace, $user, $taskPrompt, $meta);
        if (!$result->isSuccess()) {
            return $result;
        }

        $payload = $this->decodeJson((string) $result->content());
        if ($payload === null) {
            return CoachRuntimeAssistantResult::failure(
                CoachRuntimeAssistantResult::INVALID_CONTRACT,
                'Coach runtime assistant did not return valid JSON.',
                $result->content(),
                $result->conversationId()
            );
        }

        return CoachRuntimeAssistantResult::success(
            $payload,
            (string) $result->content(),
            $result->conversationId()
        );
    }

    /**
     * @param array<string,mixed> $meta
     */
    public function runText(
        string $stage,
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $taskPrompt,
        array $meta = []
    ): CoachRuntimeAssistantResult {
        $result = $this->run($stage, $workspace, $user, $taskPrompt, $meta);
        if (!$result->isSuccess()) {
            return $result;
        }

        $content = trim($this->stripRuntimeNoise((string) $result->content()));
        if ($content === '') {
            return CoachRuntimeAssistantResult::failure(
                CoachRuntimeAssistantResult::INVALID_CONTRACT,
                'Coach runtime assistant returned an empty text response.'
            );
        }

        return CoachRuntimeAssistantResult::text($content, $result->conversationId());
    }

    /**
     * @param array<string,mixed> $meta
     */
    private function run(
        string $stage,
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $taskPrompt,
        array $meta
    ): CoachRuntimeAssistantResult {
        if (!$this->resolver->isEnabled()) {
            return CoachRuntimeAssistantResult::failure(
                CoachRuntimeAssistantResult::COACH_RUNTIME_DISABLED,
                'Coach runtime assistant is disabled.'
            );
        }

        $assistant = $this->resolver->resolve();
        if ($assistant === null) {
            return CoachRuntimeAssistantResult::failure(
                CoachRuntimeAssistantResult::COACH_RUNTIME_MISSING,
                'Coach runtime assistant is missing.'
            );
        }

        try {
            $conversation = $this->createRuntimeConversation($workspace, $user, $stage, $meta);
            $command = new GenerateMessageCommand(
                $workspace,
                $user,
                $conversation,
                trim((string) ($assistant->getModel()->value ?? '')) ?: $this->modelResolver->resolve(CoachLlmModelResolver::PURPOSE_COACHING)
            );
            $command->setAssistant($assistant);
            $command->setPrompt($this->missionPrompt($stage, $taskPrompt, $meta));

            $content = '';
            $messages = [];
            $stream = $this->dispatcher->dispatch($command);
            foreach ($stream as $item) {
                if ($item instanceof MessageEntity) {
                    $messages[] = $item;
                    $content = (string) ($item->getContent()->value ?? '');
                } elseif ($item instanceof Chunk) {
                    continue;
                }
            }

            $this->markMessages($messages, $stage, $meta);
            $this->libraryItems->flush();

            return CoachRuntimeAssistantResult::text(
                $this->stripRuntimeNoise($content),
                (string) $conversation->getId()
            );
        } catch (Throwable $th) {
            $this->logger?->warning('Coach runtime assistant call failed.', [
                'stage' => $stage,
                'goal_id' => $meta['coach_goal_id'] ?? null,
                'attempt_id' => $meta['coach_generation_attempt_id'] ?? null,
                'error' => $th::class,
                'message' => $th->getMessage(),
            ]);

            return CoachRuntimeAssistantResult::failure(
                CoachRuntimeAssistantResult::PROVIDER_UNAVAILABLE,
                $th->getMessage()
            );
        }
    }

    /**
     * @param array<string,mixed> $meta
     */
    private function createRuntimeConversation(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $stage,
        array $meta
    ): ConversationEntity {
        /** @var ConversationEntity $conversation */
        $conversation = $this->dispatcher->dispatch(new CreateConversationCommand($workspace, $user));
        $conversation
            ->setTitle(new Title('Coach Runtime: ' . $stage))
            ->addMeta('coach_runtime', true)
            ->addMeta('coach_stage', $stage);

        foreach ($this->normalizedMeta($meta) as $key => $value) {
            $conversation->addMeta($key, $value);
        }

        return $conversation;
    }

    /**
     * @param list<MessageEntity> $messages
     * @param array<string,mixed> $meta
     */
    private function markMessages(array $messages, string $stage, array $meta): void
    {
        foreach ($messages as $message) {
            $message
                ->addMeta('coach_runtime', true)
                ->addMeta('coach_stage', $stage);

            foreach ($this->normalizedMeta($meta) as $key => $value) {
                $message->addMeta($key, $value);
            }
        }
    }

    /**
     * @param array<string,mixed> $meta
     * @return array<string,scalar|null>
     */
    private function normalizedMeta(array $meta): array
    {
        $allowed = [
            'coach_goal_id',
            'coach_generation_attempt_id',
            'coach_activity_id',
            'coach_attempt_id',
        ];
        $normalized = [];

        foreach ($allowed as $key) {
            if (!array_key_exists($key, $meta)) {
                continue;
            }

            $value = $meta[$key];
            if (is_scalar($value) || $value === null) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

    /**
     * @param array<string,mixed> $meta
     */
    private function missionPrompt(string $stage, string $taskPrompt, array $meta): string
    {
        $mission = [
            'runtime' => 'coach_runtime',
            'stage' => $stage,
            'goal_id' => $meta['coach_goal_id'] ?? null,
            'generation_attempt_id' => $meta['coach_generation_attempt_id'] ?? null,
        ];
        $json = json_encode($mission, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        return <<<PROMPT
Mission interne Coach Avatawork.

Tu dois exécuter l'étape suivante et retourner uniquement la réponse demandée par le contrat de la mission. Ne publie rien directement.

Métadonnées:
{$json}

Mission:
{$taskPrompt}
PROMPT;
    }

    /**
     * @return null|array<string,mixed>
     */
    private function decodeJson(string $content): ?array
    {
        $content = trim($this->stripRuntimeNoise($content));
        $decoded = json_decode($content, true);

        if (is_array($decoded)) {
            return $decoded;
        }

        $start = strpos($content, '{');
        $end = strrpos($content, '}');

        if ($start === false || $end === false || $end <= $start) {
            return null;
        }

        $decoded = json_decode(substr($content, $start, $end - $start + 1), true);

        return is_array($decoded) ? $decoded : null;
    }

    private function stripRuntimeNoise(string $content): string
    {
        $content = preg_replace('/<think>.*?<\/think>/is', '', $content) ?? $content;
        $content = preg_replace('/<tool\b[^>]*>.*?<\/tool>/is', '', $content) ?? $content;
        $content = preg_replace('/```(?:json)?\s*(.*?)```/is', '$1', $content) ?? $content;

        return trim($content);
    }

    public static function metaForGoal(LearningGoalEntity $goal): array
    {
        return ['coach_goal_id' => (string) $goal->getId()];
    }
}
