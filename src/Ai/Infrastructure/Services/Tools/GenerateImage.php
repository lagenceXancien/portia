<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Commands\GenerateImageCommand;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\MessageEntity;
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
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class GenerateImage extends AbstractMediaTool implements ToolInterface
{
    /**
     * The name the model calls, and the name persisted in every tool part
     * ever written. It is deliberately not the same as the capability key
     * (`generate_media`) that gates it -- one gate covers several tools, as
     * it already does for Canvas. Renaming this would blank the tool rows of
     * every conversation in the database.
     */
    public const LOOKUP_KEY = 'generate_image';

    public function __construct(
        private Dispatcher $dispatcher,
        private ImageToolModelCatalog $modelCatalog,
        ConversationMediaCatalogue $catalogue,
        FileService $files,
        StreamFactoryInterface $streamFactory,
        ModelRegistry $registry,

        #[Inject('option.features.tools.generate_media.is_enabled')]
        private ?bool $isEnabled = null,
        private ?\Ai\Infrastructure\Services\Tools\Media\MediaApproval $approval = null,
    ) {
        parent::__construct($catalogue, $files, $streamFactory, $registry);

        $this->models = $modelCatalog->all();
    }

    #[Override]
    public function isEnabled(): bool
    {
        return (bool) $this->isEnabled && count($this->models) > 0;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Generates an image from a prompt, or edits an image already in
        the conversation. Pass `images` with the references of one or more
        images from this conversation to edit or remix them instead of starting
        from nothing -- that is how a follow-up such as "make the jacket red"
        or "same scene at night" is done. Some models are not available on
        every plan, and only some accept reference images; the conversation
        instructions say which. Some models generate asynchronously, in which
        case the image appears in the conversation on its own once it is
        ready.';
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
            ['IMAGE GENERATION'],
            $this->describeModels($granted, 'images', 'image'),
            $this->describeCatalogue($message),
            $this->describeBrief($message, 'image'),
        );

        return implode("\n\n", $parts);
    }

    /**
     * Narrower than the parent: the model must also be enabled in the
     * registry and be an image model, not merely granted by the plan.
     *
     * @return list<string>
     */
    #[Override]
    protected function grantedModels(WorkspaceEntity $workspace): array
    {
        return array_values(array_intersect(
            parent::grantedModels($workspace),
            $this->modelCatalog->accessibleTo($workspace)
        ));
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            "type" => "object",
            "properties" => [
                "prompt" => [
                    "type" => "string",
                    "description" => "The prompt to generate the image. When "
                        . "editing, describe the change and the result you "
                        . "want, not the whole original scene."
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
                        . "conversation to edit or use as a reference, as "
                        . "listed in the conversation instructions (for "
                        . "example \"img_9f3ac1b2\"). Omit to generate from "
                        . "scratch.",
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
        $prompt = $params['prompt'] ?? '';

        $granted = $this->grantedModels($workspace);

        if ($granted === []) {
            throw new CallException(
                'No image models are available on this plan.'
            );
        }

        $resolved = $this->resolveModel($params['model'] ?? null, $granted);
        // Le mode Image du chat : le modèle et les réglages choisis par la personne l'emportent.
        $brief = \Ai\Infrastructure\Services\StudioBrief::ofConversation($conversation, 'image');
        if ($brief && in_array($brief->model, $granted, true)) {
            $resolved = ['model' => $brief->model, 'substituted' => false];
        }
        $model = $resolved['model'];
        $substituted = $resolved['substituted'];

        $wanted = $params['images'] ?? null;

        $references = $this->resolveReferences(
            $conversation,
            $wanted,
            $this->referenceLimit($model)
        );

        // Asking for an edit with a model that cannot edit would silently
        // produce an unrelated image, so move to one that can.
        if ($references['files'] === [] && is_array($wanted) && $wanted !== []) {
            $editable = array_values(array_filter(
                $granted,
                fn(string $m): bool => $this->referenceLimit($m) > 0
            ));

            if ($editable === []) {
                throw new CallException(
                    'None of the image models on this plan can edit an '
                    . 'existing image. Tell the user that, and offer to '
                    . 'generate a new image instead.'
                );
            }

            if ($this->referenceLimit($model) === 0) {
                $model = $editable[0];
                $substituted = true;

                $references = $this->resolveReferences(
                    $conversation,
                    $wanted,
                    $this->referenceLimit($model)
                );
            }
        }

        // For a page, the price first above the threshold (e12).
        $ask = $this->approval?->ask($conversation, $this->approval->price($model, 1, \Ai\Infrastructure\Services\CostCalculator::OUTPUT), $params, 'image');
        if ($ask !== null) {
            return $ask;
        }

        $cmd = new GenerateImageCommand(
            $workspace,
            $user,
            $model
        );

        $cmd->param('prompt', $brief ? $brief->prompt($prompt) : $prompt);
        $brief?->apply($cmd);

        foreach ($references['files'] as $file) {
            $cmd->image($this->upload($file));
        }

        try {
            /** @var ImageEntity */
            $image = $this->dispatcher->dispatch($cmd);
        } catch (\Throwable $th) {
            throw new CallException($th->getMessage(), previous: $th);
        }

        // The cost is already calculated in the command
        $cost = new CreditCount(0);

        return new CallResponse(
            MediaResult::forImage(
                $image,
                MediaResult::refFor($image),
                $references['refs'],
                $substituted
            ),
            $cost,
            $image,
            $image->getOutputFile()
        );
    }
}
