<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Video\VideoServiceInterface;
use Ai\Infrastructure\Services\Tools\Media\AbstractMediaTool;
use Ai\Infrastructure\Services\Tools\Media\ConversationMediaCatalogue;
use Ai\Infrastructure\Services\Tools\Media\MediaResult;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use File\Infrastructure\FileService;
use Override;
use Psr\Http\Message\StreamFactoryInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class GenerateVideo extends AbstractMediaTool implements ToolInterface
{
    /** The tool the model calls. Gated by `generate_media`, like its siblings. */
    public const LOOKUP_KEY = 'generate_video';

    public function __construct(
        private Dispatcher $dispatcher,
        AiServiceFactoryInterface $aiServiceFactory,
        ConversationMediaCatalogue $catalogue,
        FileService $files,
        StreamFactoryInterface $streamFactory,
        ModelRegistry $registry,

        #[Inject('option.features.tools.generate_media.is_enabled')]
        private ?bool $isEnabled = null,
        private ?\Ai\Infrastructure\Services\Tools\Media\MediaApproval $approval = null,
    ) {
        parent::__construct($catalogue, $files, $streamFactory, $registry);

        $this->loadModels($aiServiceFactory, VideoServiceInterface::class);
    }

    #[Override]
    public function isEnabled(): bool
    {
        return (bool) $this->isEnabled && count($this->models) > 0;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Generates a video from a prompt, optionally starting from an
        image already in the conversation. Video generation is slow -- the
        video is almost never ready when this returns, and appears in the
        conversation on its own once it is. Use it when the user asks for a
        video, an animation or for a still image to be brought to life. Some
        models are not available on every plan, and only some accept a
        starting image; the conversation instructions say which.';
    }

    #[Override]
    public function getSystemInstructions(
        ?MessageEntity $message = null
    ): ?string {
        if (!$message) {
            return null;
        }

        $granted = $this->grantedModels(
            $message->getConversation()->getWorkspace()
        );

        if ($granted === []) {
            return null;
        }

        $parts = array_merge(
            ['VIDEO GENERATION'],
            $this->describeModels($granted, 'frames', 'video'),
            [
                'Video takes minutes rather than seconds. When you have asked '
                . 'for one, say it is on the way and stop -- do not offer a '
                . 'link, do not promise to check back, and do not ask the '
                . 'user to wait for you. It arrives on its own.',
            ],
            $this->describeCatalogue($message),
            $this->describeBrief($message, 'video'),
        );

        return implode("\n\n", $parts);
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            "type" => "object",
            "properties" => [
                "prompt" => [
                    "type" => "string",
                    "description" => "What happens in the video. Describe the "
                        . "motion and the shot, not just the subject -- a "
                        . "still description produces a still-looking video."
                ],
                "model" => [
                    "type" => "string",
                    "description" => "The AI model to use. Omit to use the "
                        . "workspace default. Not every listed model is "
                        . "available on every plan.",
                    // A "/" in a model id is encoded, because some models
                    // reject the escaping the tool JSON gives it.
                    "enum" => $this->modelEnum(),
                ],
                "images" => [
                    "type" => "array",
                    "items" => ["type" => "string"],
                    "description" => "References of images from this "
                        . "conversation to start the video from, as listed in "
                        . "the conversation instructions (for example "
                        . "\"img_9f3ac1b2\"). Use this when the user asks to "
                        . "animate or move an image that already exists. Omit "
                        . "to generate from the prompt alone.",
                ],
                "confirmed" => \Ai\Infrastructure\Services\Tools\Media\MediaApproval::definition(),
            ],
            "required" => ["prompt"]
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
        $granted = $this->grantedModels($workspace);

        if ($granted === []) {
            throw new CallException(
                'No video models are available on this plan.'
            );
        }

        $resolved = $this->resolveModel($params['model'] ?? null, $granted);
        // Le mode Vidéo du chat : le modèle et les réglages choisis par la personne l'emportent.
        $brief = \Ai\Infrastructure\Services\StudioBrief::ofConversation($conversation, 'video');
        if ($brief && in_array($brief->model, $granted, true)) {
            $resolved = ['model' => $brief->model, 'substituted' => false];
        }
        $model = $resolved['model'];
        $substituted = $resolved['substituted'];

        $wanted = $params['images'] ?? null;

        $references = $this->resolveReferences(
            $conversation,
            $wanted,
            $this->referenceLimit($model, 'frames')
        );

        // Animating an image with a model that takes no starting frame would
        // quietly produce something unrelated, so move to one that does.
        if (
            $references['files'] === []
            && is_array($wanted)
            && $wanted !== []
            && $this->referenceLimit($model, 'frames') === 0
        ) {
            $animatable = array_values(array_filter(
                $granted,
                fn(string $m): bool => $this->referenceLimit($m, 'frames') > 0
            ));

            if ($animatable === []) {
                throw new CallException(
                    'None of the video models on this plan can start from an '
                    . 'existing image. Tell the user that, and offer to '
                    . 'generate a video from a description instead.'
                );
            }

            $model = $animatable[0];
            $substituted = true;

            $references = $this->resolveReferences(
                $conversation,
                $wanted,
                $this->referenceLimit($model, 'frames')
            );
        }

        // For a page, the price first above the threshold (e12): a take of the model.
        $ask = $this->approval?->ask($conversation, $this->approval->price($model), $params, 'video');
        if ($ask !== null) {
            return $ask;
        }

        $cmd = new GenerateVideoCommand($workspace, $user, $model);
        $cmd->param('prompt', $brief ? $brief->prompt((string) ($params['prompt'] ?? '')) : ($params['prompt'] ?? ''));
        $brief?->apply($cmd);

        foreach ($references['files'] as $file) {
            $cmd->frame($this->upload($file));
        }

        try {
            /** @var VideoEntity */
            $video = $this->dispatcher->dispatch($cmd);
        } catch (Throwable $th) {
            throw new CallException($th->getMessage(), previous: $th);
        }

        // The cost is already calculated in the command
        $cost = new CreditCount(0);

        return new CallResponse(
            MediaResult::forVideo(
                $video,
                MediaResult::refFor($video),
                $references['refs'],
                $substituted
            ),
            $cost,
            $video
        );
    }
}
