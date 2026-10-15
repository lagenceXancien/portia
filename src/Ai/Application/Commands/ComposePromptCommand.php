<?php

declare(strict_types=1);

namespace Ai\Application\Commands;

use Ai\Application\CommandHandlers\ComposePromptCommandHandler;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Handler(ComposePromptCommandHandler::class)]
class ComposePromptCommand
{
    public const MODE_ENHANCE = 'enhance';
    public const MODE_GENERATE = 'generate';

    public Id|WorkspaceEntity $workspace;
    public Id|UserEntity $user;

    /**
     * @param string $mode One of MODE_ENHANCE or MODE_GENERATE
     * @param string $tool 'image' or 'video' -- what the prompt is destined
     *                     for, which changes what is worth describing
     * @param null|string $prompt The user's prompt. Required to enhance,
     *                            ignored when generating.
     */
    public function __construct(
        string|Id|WorkspaceEntity $workspace,
        string|Id|UserEntity $user,
        public string $mode,
        public string $tool,
        public ?string $prompt = null,
    ) {
        $this->workspace = is_string($workspace) ? new Id($workspace) : $workspace;
        $this->user = is_string($user) ? new Id($user) : $user;
    }
}
