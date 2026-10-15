<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Intelligence;

use Ai\Domain\Exceptions\ApiException;

final class WatchArticlePayloadParser
{
    private const MAX_TAKEAWAY_LENGTH = 220;

    public function __construct(private WatchJsonPayloadDecoder $decoder)
    {
    }

    /**
     * @return array{
     *     headline:string,summary:string,analysis:string,
     *     takeaways:list<string>,so_what:string
     * }
     */
    public function parse(string $json): array
    {
        $payload = $this->decoder->decode(
            $json,
            16,
            'The AI provider returned invalid watch article JSON.',
        );
        $payload = is_array($payload) ? $payload : [];
        $headline = trim((string) ($payload['headline'] ?? ''));
        $summary = trim((string) ($payload['summary'] ?? ''));
        $analysis = trim((string) ($payload['analysis'] ?? ''));
        if ($headline === '' || $summary === '' || $analysis === '') {
            throw new ApiException(
                'The AI provider returned an incomplete watch article.',
            );
        }

        return [
            'headline' => mb_substr($headline, 0, 140),
            'summary' => mb_substr($summary, 0, 400),
            'analysis' => mb_substr($analysis, 0, 2400),
            'takeaways' => $this->takeaways($payload),
            'so_what' => mb_substr(
                trim((string) ($payload['so_what'] ?? '')),
                0,
                600,
            ),
        ];
    }

    /** @param array<string,mixed> $payload @return list<string> */
    private function takeaways(array $payload): array
    {
        $items = is_array($payload['takeaways'] ?? null)
            ? $payload['takeaways']
            : [];
        $takeaways = [];
        foreach ($items as $item) {
            $takeaway = trim((string) $item);
            if (
                $takeaway !== ''
                && mb_strlen($takeaway) <= self::MAX_TAKEAWAY_LENGTH
            ) {
                $takeaways[] = $takeaway;
            }
        }

        return array_values(array_slice(array_unique($takeaways), 0, 4));
    }
}
