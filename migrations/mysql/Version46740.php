<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Prices the models the 5.1 release added (k08), at 1 100 credits per dollar,
 * from the providers' pages read on 2026-10-09. Without a price ModelGate
 * refuses the model. A price already set in the admin is never replaced.
 * ponytail: the long-context prices (beyond 200K / 272K tokens) are not
 * modelled by CostCalculator; such requests are billed at the base price.
 */
final class Version46740 extends AbstractMigration
{
    public const RATES = [
        'claude-opus-5-5-input' => 0.0044,          // $4 / MTok
        'claude-opus-5-5-output' => 0.022,          // $20 / MTok
        'claude-sonnet-5-5-input' => 0.0022,        // $2 / MTok
        'claude-sonnet-5-5-output' => 0.011,        // $10 / MTok
        'gpt-6.1-sol-input' => 0.0022,              // $2 / MTok
        'gpt-6.1-sol-output' => 0.011,              // $10 / MTok
        'gpt-6-luna-input' => 0.00011,              // $0.10 / MTok
        'gpt-6-luna-output' => 0.00055,             // $0.50 / MTok
        'grok-4.7-input' => 0.0022,                 // $2 / MTok
        'grok-4.7-output' => 0.0066,                // $6 / MTok
        'grok-imagine-video-1.5-lite' => 22,        // $0.02 / second
    ];

    public function getDescription(): string { return 'Price the models the 5.1 release added (k08).'; }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('option')) {
            return;
        }

        $paths = [];
        foreach (self::RATES as $key => $rate) {
            $paths[] = "'$.\"" . $key . "\"', " . $rate;
        }

        $this->addSql("UPDATE `option` SET value = JSON_INSERT(value, " . implode(', ', $paths) . ") "
            . "WHERE `key` = 'credit_rate' AND JSON_VALID(value)");
    }

    public function down(Schema $schema): void
    {
        // Prices may have been edited since; they are left in place.
    }
}
