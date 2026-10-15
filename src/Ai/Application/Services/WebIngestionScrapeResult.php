<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Billing\Domain\ValueObjects\CreditCount;

final readonly class WebIngestionScrapeResult
{
    public function __construct(
        public WebResearchResponse $response,
        public CreditCount $readCost,
        public string $correlationId,
        public ?string $reservationId = null,
    ) {
    }
}
