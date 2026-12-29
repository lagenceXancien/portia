<?php

declare(strict_types=1);

namespace Composio\Infrastructure\Tools;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\ToolListChangingInterface;
use Billing\Domain\ValueObjects\CreditCount;
use Override;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The one tool a message carries for the person's connected apps (15/10). Their
 * actions' full descriptions weighed 87 % of every chat request (80 actions,
 * 239 000 characters, about 0.18 $ a message on Sonnet 5.5) whether or not the
 * message needed them. The model lists an app's actions here, then loads the
 * few it needs; those become ordinary tools, approval card included.
 */
final class ComposioLoadActionsTool implements ToolListChangingInterface
{
    /** A load brings in this many actions at most. */
    public const MAX_LOAD = 6;

    /**
     * @param array<string,string> $toolkits slug => label of the apps this person connected
     */
    public function __construct(
        private ComposioToolProvider $provider,
        private array $toolkits,
    ) {
    }

    #[Override]
    public function isEnabled(): bool
    {
        return $this->toolkits !== [];
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Use the person\'s connected apps (' . implode(', ', $this->toolkits) . '). '
            . 'Call it with `toolkit` and a `query` to list that app\'s closest actions, then again with `actions` '
            . '(at most ' . self::MAX_LOAD . ' names from the list) to load them: they then become tools you can call.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'toolkit' => [
                    'type' => 'string',
                    'enum' => array_keys($this->toolkits),
                    'description' => 'The connected app.',
                ],
                'query' => [
                    'type' => 'string',
                    'description' => 'A few English words for what you want to do, e.g. "send email", "find file".',
                ],
                'actions' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Action names from the list to load as tools.',
                ],
            ],
            'required' => ['toolkit'],
        ];
    }

    #[Override]
    public function getSystemInstructions(?MessageEntity $message = null): ?string
    {
        return null;
    }

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        $free = new CreditCount(0);
        $toolkit = (string) ($params['toolkit'] ?? '');
        if (!isset($this->toolkits[$toolkit])) {
            return new CallResponse(
                'Unknown app. Connected apps: ' . implode(', ', array_keys($this->toolkits)) . '.',
                $free
            );
        }

        $wanted = array_values(array_filter(array_map('strval', (array) ($params['actions'] ?? []))));
        if ($wanted !== []) {
            $loaded = $this->provider->load($toolkit, array_slice($wanted, 0, self::MAX_LOAD));

            return new CallResponse($loaded === []
                ? 'None of these actions exist for ' . $this->toolkits[$toolkit] . '. List them first.'
                : 'Loaded, now callable as tools: ' . implode(', ', $loaded) . '.', $free);
        }

        $lines = $this->provider->describe($toolkit, (string) ($params['query'] ?? ''));

        return new CallResponse($lines === []
            ? 'No action of ' . $this->toolkits[$toolkit] . ' is open to this person right now.'
            : $this->toolkits[$toolkit] . " actions (name — what it does):\n" . implode("\n", $lines), $free);
    }
}
