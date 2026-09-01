<?php

declare(strict_types=1);

namespace Migrations\Update;

use Easy\Container\Attributes\Inject;
use Option\Application\Commands\SaveOptionCommand;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Migrations\MigrationInterface;

final class Version40100 implements MigrationInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        #[Inject('option.billing')]
        private array $billing = [],
        #[Inject('option.site')]
        private array $site = [],
        #[Inject('option.features')]
        private array $features = [],
    ) {
    }

    public function up(): void
    {
        $billing = $this->billing;

        if (!array_key_exists('credits_per_currency', $billing)) {
            $billing['credits_per_currency'] = $billing['custom_credits']['rate'] ?? 1;
        }

        $billing['usage_mode'] ??= 'unpaced';
        $billing['session_hours'] ??= 6;
        $billing['pricing_page_url'] ??= '/#pricing';
        $this->save('billing', $billing);

        $site = $this->site;
        $site['allow_account_deletion'] ??= false;
        $this->save('site', $site);

        $features = $this->features;
        $features['chat'] ??= [];
        $features['chat']['temporary_chat'] ??= [];
        $features['chat']['temporary_chat']['is_enabled'] ??= false;
        $features['chat']['temporary_chat']['retention_days'] ??= 1;
        $this->save('features', $features);
    }

    private function save(string $key, array $value): void
    {
        $this->dispatcher->dispatch(
            new SaveOptionCommand(
                $key,
                json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
            )
        );
    }
}
