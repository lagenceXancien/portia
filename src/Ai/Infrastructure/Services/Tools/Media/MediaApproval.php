<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools\Media;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;

/**
 * The price of a creation asked of a document's agent, announced before it
 * is made (e12): above the threshold, the tool makes nothing and has the
 * agent ask the person, who agrees by answering; the call is then made again
 * with `confirmed`. The Studios show their price in the box; the agent says
 * it in the conversation. The chat outside a document is unchanged.
 */
final class MediaApproval
{
    /** Credits above which a creation for a page waits for the person's agreement. */
    public const DEFAULT_THRESHOLD = 300;

    public function __construct(
        private CostCalculator $costs,
        #[Inject('option.features.editor.media_approval_credits')]
        private mixed $threshold = null,
    ) {
    }

    /** The definition of the parameter the media tools take. */
    public static function definition(): array
    {
        return [
            'type' => 'boolean',
            'description' => 'Set to true only after the person agreed to the price you announced for this creation.',
        ];
    }

    /** The price, in credits, of `$units` of the model (a take, an image, seconds, characters). */
    public function price(string $model, float|int $units = 1, ?int $opt = null): float
    {
        return (float) ($units == 1
            ? $this->costs->estimate($model, $opt)->value
            : $this->costs->calculate($units, new Model($model), $opt)->value);
    }

    /**
     * The tool's answer instead of the creation, while the person has not
     * agreed to a price above the threshold; null when it may be made.
     */
    public function ask(ConversationEntity $conversation, float $price, ?array $params, string $what): ?CallResponse
    {
        $confirmed = $params['confirmed'] ?? false;
        $limit = is_numeric($this->threshold) ? (float) $this->threshold : self::DEFAULT_THRESHOLD;
        $inDocument = is_string($conversation->getMeta('editor_document_id'))
            && $conversation->getMeta('editor_document_id') !== '';

        if (!$inDocument || $confirmed === true || $confirmed === 'true' || $price <= $limit) {
            return null;
        }

        return new CallResponse(
            (string) json_encode([
                'success' => false,
                'needs_approval' => true,
                'price_credits' => round($price, 2),
                'message' => 'Nothing was made yet. Making this ' . $what . ' costs about ' . (int) ceil($price)
                    . ' credits. Tell the person the price in one line and ask whether to go ahead. Call the '
                    . 'tool again, with the same request and confirmed: true, only once they agree.',
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            new CreditCount(0),
        );
    }
}
