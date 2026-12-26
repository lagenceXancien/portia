<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Billing\Domain\ValueObjects\CreditCount;
use Generator;
use Override;
use Traversable;

/**
 * Deterministic provider used only by the authenticated release suite.
 *
 * Registration is guarded by both the test environment and an explicit E2E
 * flag in AiModuleBootstrapper, so this service is unreachable in production.
 */
final class DeterministicReleaseMessageService implements MessageServiceInterface
{
    public const MODEL = 'openrouter/perplexity/sonar';

    /**
     * La capacité agent que le banc ajoute à son registre y est déclarée
     * `llm` : elle arrive donc en tête du catalogue de chat, et c'est elle
     * que le composeur choisit par défaut. Sans cette ligne, une demande
     * envoyée depuis l'écran tombait sur un fournisseur absent.
     */
    public const AGENT_MODEL = 'avatawork-e2e-agent';

    #[Override]
    public function supportsModel(Model $model): bool
    {
        return in_array($model->value, [self::MODEL, self::AGENT_MODEL], true);
    }

    #[Override]
    public function getSupportedModels(): Traversable
    {
        yield new Model(self::MODEL);
        yield new Model(self::AGENT_MODEL);
    }

    #[Override]
    public function generateMessage(
        Model $model,
        MessageEntity $message,
        ?array $params = null,
    ): Generator {
        unset($model, $params);
        // « Say: … » asks for these very words: a scenario then plays what the chat answers.
        $asked = (string) $message->getContent()->value;

        yield new TextDeltaPart(
            str_starts_with($asked, 'Say: ') ? substr($asked, 5) : 'Release E2E assistant response.'
        );

        return new CreditCount(0);
    }
}
