<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools\Media;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\MessageRole;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\StudioBrief;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;

/**
 * The price of a creation asked in a conversation, announced before it is
 * made (e12, everywhere since 22/12): above the threshold, the tool makes
 * nothing and has the model ask the person, who agrees by answering; the call
 * is then made again with `confirmed`. The Studio settings chosen in the
 * composer already showed the price: what they make is not asked twice.
 */
final class MediaApproval
{
    /** Credits above which a creation waits for the person's agreement. */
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
     *
     * @SuppressWarnings(PHPMD.StaticAccess) StudioBrief reads the conversation, without state
     */
    public function ask(ConversationEntity $conversation, float $price, ?array $params, string $what): ?CallResponse
    {
        $limit = is_numeric($this->threshold) ? (float) $this->threshold : self::DEFAULT_THRESHOLD;
        $confirmed = in_array($params['confirmed'] ?? false, [true, 'true'], true);

        if (
            $price <= $limit
            || ($confirmed && $this->agreed($conversation, $price))
            || StudioBrief::ofConversation($conversation, $what) !== null
        ) {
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

    /**
     * `confirmed` is the model's word: it counts only once a price at least this high was announced, and the
     * person has written since.
     */
    private function agreed(ConversationEntity $conversation, float $price): bool
    {
        $announced = 0.0;
        $agreed = 0.0;
        foreach ($conversation->getMessages() as $message) {
            if ($message->getRole() === MessageRole::USER) {
                $agreed = max($agreed, $announced);
                continue;
            }
            foreach ($message->getParts()->toArray() as $part) {
                $result = json_decode((string) ($part['result'] ?? ''), true);
                if (is_array($result) && ($result['needs_approval'] ?? false) === true) {
                    $announced = max($announced, (float) ($result['price_credits'] ?? 0));
                } elseif (in_array($part['params']['confirmed'] ?? false, [true, 'true'], true)) {
                    // Made: the agreement was for that one.
                    $announced = $agreed = 0.0;
                }
            }
        }

        return $agreed + 0.01 >= $price;
    }
}
