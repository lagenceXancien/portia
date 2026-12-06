<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Services;

use Easy\Container\Attributes\Inject;
use Option\Application\Commands\SaveOptionCommand;
use Shared\Infrastructure\CommandBus\Dispatcher;

/**
 * The credit price of a text model added from a catalog (06/12): the
 * provider's dollar price times the credits a dollar buys, set once by the
 * admin. Without that setting the model waits for a price set by hand.
 */
class ModelCatalogPrices
{
    public function __construct(
        private Dispatcher $dispatcher,
        #[Inject('option.credit_rate')]
        private ?array $creditRates = null,
        #[Inject('option.model_catalog.credits_per_usd')]
        private mixed $creditsPerUsd = null,
    ) {
    }

    public function creditsPerUsd(): ?float
    {
        $value = $this->creditsPerUsd;

        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }

    public function saveCreditsPerUsd(?float $value): void
    {
        $this->creditsPerUsd = $value !== null && $value > 0 ? $value : null;
        $json = json_encode(['credits_per_usd' => $this->creditsPerUsd]);
        $this->dispatcher->dispatch(new SaveOptionCommand('model_catalog', $json));
    }

    /**
     * Writes the credit rates of a new text model.
     *
     * @return bool false when its price stays to set by hand
     */
    public function price(string $key, array $entry): bool
    {
        $ratio = $this->creditsPerUsd();
        if ($entry['type'] !== 'llm' || $ratio === null || $entry['input'] === null || $entry['output'] === null) {
            return false;
        }

        // Rates are in credits per token; catalog prices in dollars per million tokens.
        $rates = $this->creditRates ?? [];
        $rates[$key . '-input'] = $this->number($entry['input'] / 1_000_000 * $ratio);
        $rates[$key . '-output'] = $this->number($entry['output'] / 1_000_000 * $ratio);
        $this->dispatcher->dispatch(new SaveOptionCommand('credit_rate', json_encode($rates)));
        $this->creditRates = $rates;

        return true;
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(sprintf('%.12F', $value), '0'), '.');
    }
}
