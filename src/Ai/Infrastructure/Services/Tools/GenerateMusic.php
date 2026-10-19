<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Commands\GenerateCompositionCommand;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Infrastructure\Services\Tools\Media\MediaApproval;
use Ai\Infrastructure\Services\Tools\Media\MediaResult;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Override;
use Presentation\Services\StudioModels;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A music or a sound effect, made by the Music studio's engine (e12): the
 * models the Studio offers this workspace, music or sound effect by their
 * workflow, the length kept within what the model takes.
 */
class GenerateMusic extends AbstractTool implements ToolInterface
{
    /** The tool the model calls. Gated by `generate_media`, like its siblings. */
    public const LOOKUP_KEY = 'generate_music';

    public function __construct(
        private Dispatcher $dispatcher,
        private StudioModels $studio,

        #[Inject('option.features.tools.generate_media.is_enabled')]
        private ?bool $isEnabled = null,
        private ?MediaApproval $approval = null,
    ) {
    }

    #[Override]
    public function isEnabled(): bool
    {
        return (bool) $this->isEnabled;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Makes a music or a sound effect, with the Music studio\'s models, and puts the audio in the
        conversation. Use it when the user asks for a music, a jingle, a soundtrack, an ambience or a
        sound effect (a door, rain, a click...). Describe the mood, the genre and the instruments for a
        music; the sound itself for an effect.';
    }

    #[Override]
    public function getSystemInstructions(?MessageEntity $message = null): ?string
    {
        if (!$message || $this->models($message->getConversation()->getWorkspace()) === []) {
            return null;
        }

        return "MUSIC AND SOUND EFFECTS\n\nSay which: kind \"music\" or \"sound_effect\". Give the length in "
            . 'seconds when the person or the page says one (a 30-second spot, a 3-second click); it is kept '
            . 'within what the model takes.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'prompt' => [
                    'type' => 'string',
                    'description' => 'What it sounds like: mood, genre, instruments and tempo for a music; the sound itself for an effect.',
                ],
                'kind' => [
                    'type' => 'string',
                    'enum' => ['music', 'sound_effect'],
                    'description' => 'A music, or a sound effect.',
                ],
                'seconds' => [
                    'type' => 'integer',
                    'description' => 'Its length in seconds. Omit for the model\'s own.',
                ],
                'confirmed' => MediaApproval::definition(),
            ],
            'required' => ['prompt', 'kind'],
        ];
    }

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        unset($assistant);
        $prompt = trim((string) ($params['prompt'] ?? ''));
        if ($prompt === '') {
            throw new CallException('Say what the music or the sound should be.');
        }

        $workflow = ($params['kind'] ?? 'music') === 'sound_effect' ? 'audio.sound-effect' : 'audio.music';
        $models = array_values(array_filter(
            $this->models($workspace),
            fn (array $model): bool => in_array($workflow, $model['config']['product']['workflows'] ?? ['audio.music'], true)
        ));
        if ($models === []) {
            throw new CallException('No ' . ($workflow === 'audio.music' ? 'music' : 'sound effect') . ' model is available on this plan.');
        }

        // The Studio's first, as its list ranks them.
        usort($models, fn (array $a, array $b): int => ($a['config']['product']['rank'] ?? 99) <=> ($b['config']['product']['rank'] ?? 99));
        $model = $models[0];
        $cmd = new GenerateCompositionCommand($workspace, $user, $model['key']);
        $cmd->param('prompt', $prompt);

        // The length, in the field and the unit the model takes, within its bounds.
        $seconds = $this->length($model, isset($params['seconds']) ? (float) $params['seconds'] : null, $cmd);

        $ask = $this->approval?->ask(
            $conversation,
            $this->approval->price($model['key'], $seconds ?? 30),
            $params,
            $workflow === 'audio.music' ? 'music' : 'sound effect',
        );
        if ($ask !== null) {
            return $ask;
        }

        try {
            /** @var CompositionEntity[] $compositions */
            $compositions = $this->dispatcher->dispatch($cmd);
        } catch (Throwable $th) {
            throw new CallException($th->getMessage(), previous: $th);
        }

        $composition = $compositions[0] ?? null;
        if (!$composition instanceof CompositionEntity) {
            throw new CallException('The model returned no audio.');
        }

        // The cost is already calculated in the command.
        return new CallResponse(
            MediaResult::forComposition($composition, $workflow === 'audio.music' ? 'music' : 'sound_effect'),
            new CreditCount(0),
            $composition,
            $composition->getOutputFile(),
        );
    }

    /** @return list<array<string,mixed>> the Music studio's models granted to this workspace */
    private function models(WorkspaceEntity $workspace): array
    {
        $models = [];
        foreach ($this->studio->services($workspace, 'composition') as $service) {
            foreach ($service['models'] as $model) {
                if ($model['granted'] ?? false) {
                    $models[] = $model;
                }
            }
        }

        return $models;
    }

    private function length(array $model, ?float $seconds, GenerateCompositionCommand $cmd): ?float
    {
        $fields = [];
        foreach ($model['config']['params'] ?? [] as $param) {
            if (isset($param['key'])) {
                $fields[$param['key']] = $param;
            }
        }

        foreach (['duration' => 1, 'duration_seconds' => 1, 'music_length_ms' => 1000] as $key => $scale) {
            if (!isset($fields[$key])) {
                continue;
            }

            $field = $fields[$key];
            $value = $seconds ?? (isset($field['default']) ? $field['default'] / $scale : null);
            if ($value === null) {
                return null;
            }

            $value *= $scale;
            if (isset($field['min'])) $value = max((float) $field['min'], $value);
            if (isset($field['max'])) $value = min((float) $field['max'], $value);
            $value = ($field['type'] ?? '') === 'number' ? $value : (int) round($value);
            $cmd->param($key, $value);

            return $value / $scale;
        }

        return $seconds;
    }
}
