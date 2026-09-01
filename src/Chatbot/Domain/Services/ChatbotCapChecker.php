<?php

declare(strict_types=1);

namespace Chatbot\Domain\Services;

use Chatbot\Domain\Repositories\ChatbotRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

class ChatbotCapChecker
{
    public function __construct(
        private ChatbotRepositoryInterface $repo
    ) {}

    public function isChatbotCapExceeded(WorkspaceEntity $ws): bool
    {
        // No subscription = cap exceeded (no access)
        if (!$ws->getSubscription()) {
            return true;
        }

        $config = $ws->getSubscription()->getPlan()->getConfig();
        $cap = $config->extensions['chatbots']['chatbot_cap'] ?? null;

        // null = unlimited
        if ($cap === null) {
            return false;
        }

        // 0 = chatbots disabled for this plan
        if ($cap === 0) {
            return true;
        }

        $count = $this->repo
            ->filterByWorkspace($ws)
            ->count();

        return $count >= (int) $cap;
    }
}
