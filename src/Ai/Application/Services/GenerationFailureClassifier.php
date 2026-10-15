<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Exceptions\ModelNotSupportedException;
use Ai\Domain\Exceptions\ProviderQuotaExhaustedException;
use Ai\Domain\ValueObjects\GenerationFailure;
use Ai\Infrastructure\Services\Custom\ModelNotSupportedException as CustomModelNotSupportedException;
use Billing\Domain\Exceptions\UsageLimitException;
use Doctrine\DBAL\Exception as DbalException;
use PDOException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Throwable;

/**
 * Sorts a generation failure into the one distinction the reader acts on:
 * whose side broke. A single "la génération a échoué" for every cause sent us
 * auditing the OpenRouter client over a database column that had never been
 * created — the category is what would have pointed at the schema in seconds.
 *
 * The messages are fixed strings, deliberately. Provider and driver text
 * carries request payloads, model routing and connection details, and
 * AiProviderException already established that it stays server-side. Only the
 * category and a log reference cross the wire.
 */
final class GenerationFailureClassifier
{
    public const FALLBACK_CODE = 'generation_failed';

    /**
     * Ordered by precedence, and scanned across the whole `previous` chain: a
     * cause wrapped three layers deep still decides the category, because the
     * outermost frame is usually the least specific one.
     *
     * @var list<array{code:string,types:list<class-string>,message:string,retryable:bool}>
     */
    private const CATEGORIES = [
        [
            'code' => 'knowledge_model_not_approved',
            'types' => [\Ai\Domain\Exceptions\KnowledgeModelNotApprovedException::class],
            'message' => 'This conversation contains internal knowledge. Choose a model your organization allows.',
            'retryable' => false,
        ],
        [
            'code' => 'billing_rejected',
            'types' => [
                InsufficientCreditsException::class,
                UsageLimitException::class,
            ],
            'message' => 'Not enough credits, or usage limit reached.',
            'retryable' => false,
        ],
        [
            // g02 : refusé par les règles de contenu, avant tout fournisseur.
            'code' => 'content_refused',
            'types' => [\Ai\Domain\Exceptions\ContentRefusedException::class],
            'message' => 'This request isn’t allowed on the platform: it breaks the content rules. Rephrase it.',
            'retryable' => false,
        ],
        [
            // Avant provider_error : c'est aussi une ApiException, mais réessayer
            // ou changer de modèle n'y fait rien.
            'code' => 'provider_quota_exhausted',
            'types' => [ProviderQuotaExhaustedException::class],
            'message' => 'Generation is temporarily unavailable: the platform team has been told.',
            'retryable' => false,
        ],
        [
            'code' => 'model_unavailable',
            'types' => [
                ModelNotAccessibleException::class,
                ModelNotSupportedException::class,
                CustomModelNotSupportedException::class,
            ],
            'message' => 'This model isn’t available for this workspace. Choose another one.',
            'retryable' => false,
        ],
        [
            'code' => 'platform_error',
            'types' => [
                DbalException::class,
                PDOException::class,
            ],
            'message' => 'Internal Avatawork error: the model isn’t at fault.'
                . ' The full trace is in the logs.',
            'retryable' => true,
        ],
        [
            'code' => 'provider_unreachable',
            'types' => [
                NetworkExceptionInterface::class,
            ],
            'message' => 'The model provider can’t be reached. Try again in a moment.',
            'retryable' => true,
        ],
        [
            'code' => 'provider_error',
            'types' => [
                ApiException::class,
                ClientExceptionInterface::class,
            ],
            'message' => 'The model provider rejected the request. Try again or switch models.',
            'retryable' => true,
        ],
    ];

    /**
     * Cycles are impossible through `getPrevious()`, but a chain long enough to
     * matter never carries a better answer than its first few frames.
     */
    private const MAX_DEPTH = 10;

    public function classify(
        Throwable $failure,
        ?string $reference = null,
    ): GenerationFailure {
        $chain = $this->chain($failure);

        foreach (self::CATEGORIES as $category) {
            if (!$this->chainMatches($chain, $category['types'])) {
                continue;
            }

            return new GenerationFailure(
                $category['code'],
                $category['message'],
                $category['retryable'],
                $reference,
            );
        }

        return new GenerationFailure(
            self::FALLBACK_CODE,
            'Generation failed. Please try again.',
            true,
            $reference,
        );
    }

    /**
     * @return list<Throwable>
     */
    private function chain(Throwable $failure): array
    {
        $chain = [];
        $current = $failure;
        $depth = 0;

        while ($current !== null && $depth < self::MAX_DEPTH) {
            $chain[] = $current;
            $current = $current->getPrevious();
            $depth++;
        }

        return $chain;
    }

    /**
     * @param list<Throwable> $chain
     * @param list<class-string> $types
     */
    private function chainMatches(array $chain, array $types): bool
    {
        foreach ($chain as $failure) {
            foreach ($types as $type) {
                if ($failure instanceof $type) {
                    return true;
                }
            }
        }

        return false;
    }
}
