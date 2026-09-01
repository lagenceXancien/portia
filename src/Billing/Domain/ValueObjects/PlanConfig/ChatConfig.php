<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects\PlanConfig;

use JsonSerializable;
use Override;

class ChatConfig implements JsonSerializable
{
    /**
     * @param bool $isEnabled Whether or not chat is enabled
     * @param null|int $cap The maximum number of custom assistants
     * @param bool $temporaryChat Whether temporary (non-saved) chats are allowed
     * @return void
     */
    public function __construct(
        public readonly bool $isEnabled,
        public readonly ?int $cap = null,
        public readonly bool $temporaryChat = false,
    ) {}

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'is_enabled' => $this->isEnabled,
            'custom_assistants_cap' => $this->cap,
            'temporary_chat' => $this->temporaryChat,
        ];
    }
}
