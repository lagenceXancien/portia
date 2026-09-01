<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Infrastructure\Services\LegacyContentMigrator;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Assistant\Application\Commands\ReadAssistantCommand;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Exceptions\AssistantNotFoundException;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\AssistantAccessControl;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\AssistantResource;
use Presentation\Resources\Api\ConversationResource;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Preset\Domain\Placeholder\ParserService;
use Preset\Domain\Placeholder\PlaceholderFactory;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/chat/[uuid:id]?', method: RequestMethod::GET)]
class ChatView  extends AppView implements
    RequestHandlerInterface
{
    private const CHAT_MODEL_CATEGORIES = [
        'instant' => [
            'label' => 'Instant',
            'description' => 'Rapide pour les questions simples.',
        ],
        'standard' => [
            'label' => 'Standard',
            'description' => 'Equilibre recommande pour le quotidien.',
        ],
        'pro' => [
            'label' => 'Pro',
            'description' => 'Meilleure qualite pour documents et analyses.',
        ],
        'expert' => [
            'label' => 'Expert',
            'description' => 'Raisonnement fort pour demandes complexes.',
        ],
    ];

    public function __construct(
        private AssistantAccessControl $assistantAc,
        private Dispatcher $dispatcher,
        private LegacyContentMigrator $legacyContentMigrator,
        private ParserService $parser,
        private PlaceholderFactory $factory,
        private LibraryItemAccessControl $ac,
        private ModelRegistry $registry,

        #[Inject('option.features.chat.is_enabled')]
        private bool $isEnabled = false,

        #[Inject('option.features.chat.model_categories')]
        private mixed $modelCategories = []
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isEnabled) {
            return new RedirectResponse('/app');
        }

        $data = [];
        $data['services'] = $this->getServices($request);

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $id = $request->getAttribute('id');

        if (!$id) {
            return new ViewResponse(
                '/templates/app/chat.twig',
                $data
            );
        }

        $conversation = null;
        $assistant = null;

        // First check if the ID belongs to a document
        $cmd = new ReadLibraryItemCommand($id);

        try {
            /** @var AbstractLibraryItemEntity */
            $conversation = $this->dispatcher->dispatch($cmd);

            if (
                !($conversation instanceof ConversationEntity)
                || !$this->ac->isGranted(Permission::LIBRARY_ITEM_READ, $user, $conversation)
            ) {
                return new RedirectResponse('/app/chat');
            }

            $this->legacyContentMigrator->migrateConversation($conversation);

            $data['conversation'] = new ConversationResource(
                $conversation,
                ['messages']
            );

            $last = $conversation->getLastMessage();

            if ($last) {
                $assistant = $last->getAssistant();

                if (
                    $assistant
                    && $this->assistantAc->isGranted(
                        Permission::ASSISTANT_USE,
                        $user,
                        $assistant
                    )
                ) {
                    $data['assistant'] = new AssistantResource($assistant);
                }

                $data['model'] = $last->getModel()->value;
            }
        } catch (LibraryItemNotFoundException $th) {
            // Do nothing
        }

        if (!$conversation) {
            $cmd = new ReadAssistantCommand($id);

            try {
                /** @var AssistantEntity $assistant */
                $assistant = $this->dispatcher->dispatch($cmd);
                $data['assistant'] = new AssistantResource($assistant);

                if (!$this->assistantAc->isGranted(
                    Permission::ASSISTANT_USE,
                    $user,
                    $assistant
                )) {
                    return new RedirectResponse('/app/chat');
                }
            } catch (AssistantNotFoundException $th) {
                // Neither conversation nor assistant found
                return new RedirectResponse('/app/chat');
            }
        }

        return new ViewResponse(
            '/templates/app/chat.twig',
            $data
        );
    }

    private function getServices(ServerRequestInterface $request): array
    {
        $granted = [];
        $categories = $this->normalizeModelCategories($this->modelCategories);

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);
        $sub = $ws->getSubscription();

        if ($sub) {
            $granted = $sub->getPlan()->getConfig()->models;
        }

        $services = [];
        foreach ($this->registry['directory'] as $service) {

            $models = array_filter(
                $service['models'],
                fn($model) => $model['type'] === 'llm'
                    && ($model['enabled'] ?? false)
            );

            array_walk(
                $models,
                function (&$model) use ($granted, $categories) {
                    unset($model['rates']);
                    $model['granted'] = $granted === null || ($granted[$model['key']] ?? false);
                    $category = $this->modelCategory((string) ($model['key'] ?? ''), $categories);
                    $model['chat_category'] = $category;
                    $model['chat_category_label'] = self::CHAT_MODEL_CATEGORIES[$category]['label'];
                    $model['chat_category_description'] = self::CHAT_MODEL_CATEGORIES[$category]['description'];
                }
            );
            $models = array_values($models);

            if (count($models) === 0) {
                continue;
            }

            $service['models'] = $models;

            $accepted = ['key', 'name', 'icon', 'models'];
            $services[] = array_intersect_key($service, array_flip($accepted));
        }

        return $services;
    }

    /**
     * @return array<string,string>
     */
    private function normalizeModelCategories(mixed $value): array
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }

        if (!is_array($value)) {
            return [];
        }

        $normalized = [];
        foreach ($value as $model => $category) {
            if (!is_scalar($model) || !is_scalar($category)) {
                continue;
            }

            $category = (string) $category;
            if (!array_key_exists($category, self::CHAT_MODEL_CATEGORIES)) {
                continue;
            }

            $normalized[(string) $model] = $category;
        }

        return $normalized;
    }

    /**
     * @param array<string,string> $categories
     */
    private function modelCategory(string $modelKey, array $categories): string
    {
        return $categories[$modelKey] ?? 'standard';
    }
}
