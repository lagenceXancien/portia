<?php

declare(strict_types=1);

namespace Chatbot\Infrastructure;

use Application;
use Chatbot\Domain\Repositories\ChatbotRepositoryInterface;
use Chatbot\Domain\Repositories\ContactRepositoryInterface;
use Chatbot\Domain\Repositories\ConversationRepositoryInterface;
use Chatbot\Infrastructure\Repositories\DoctrineOrm\ChatbotRepository;
use Chatbot\Infrastructure\Repositories\DoctrineOrm\ContactRepository;
use Chatbot\Infrastructure\Repositories\DoctrineOrm\ConversationRepository;
use Override;
use Shared\Infrastructure\BootstrapperInterface;

class ChatbotModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app
    ) {}

    #[Override]
    public function bootstrap(): void
    {
        // Register repository implementations
        $this->app->set(
            ConversationRepositoryInterface::class,
            ConversationRepository::class
        );

        $this->app->set(
            ChatbotRepositoryInterface::class,
            ChatbotRepository::class
        );

        $this->app->set(
            ContactRepositoryInterface::class,
            ContactRepository::class
        );
    }
}
