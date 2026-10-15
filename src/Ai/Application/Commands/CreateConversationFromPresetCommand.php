<?php

declare(strict_types=1);

namespace Ai\Application\Commands;

use Ai\Application\CommandHandlers\CreateConversationFromPresetCommandHandler;
use Ai\Domain\ValueObjects\Model;
use Preset\Domain\Entities\PresetEntity;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Starts a chat from a Writer preset.
 *
 * The conversation is created with its first turn already in place but nothing
 * generated: the browser navigates to the chat page, which then streams the
 * reply through the ordinary message endpoint. Splitting it that way is what
 * lets the wizard be a plain form post rather than a page that has to hold an
 * SSE stream open across a navigation.
 */
#[Handler(CreateConversationFromPresetCommandHandler::class)]
class CreateConversationFromPresetCommand
{
    public Id|WorkspaceEntity $workspace;
    public Id|UserEntity $user;
    public Id|PresetEntity $preset;
    public Model $model;

    /**
     * The wizard's questions and what the user answered, in the order asked.
     *
     * Labels come from the client because they are translated, and translation
     * in this codebase lives only in Twig — the domain has no way to render
     * "Tone of voice" in the user's language. Values are what fill the preset
     * template; labels are only ever displayed back to the same user.
     *
     * @var array<int, array{name: string, label: string, value: string}>
     */
    public array $answers = [];

    /** A knowledge source whose excerpts ground the reply, if one was picked. */
    public ?string $sourceId = null;

    public function __construct(
        string|Id|WorkspaceEntity $workspace,
        string|Id|UserEntity $user,
        string|Id|PresetEntity $preset,
        string|Model $model,
    ) {
        $this->workspace = is_string($workspace) ? new Id($workspace) : $workspace;
        $this->user = is_string($user) ? new Id($user) : $user;
        $this->preset = is_string($preset) ? new Id($preset) : $preset;
        $this->model = is_string($model) ? new Model($model) : $model;
    }
}
