<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Prices FLUX Video Upscale (23/10) at 1 100 credits per dollar. fal's pricing API bills it in
 * seconds at $0.045 a unit; the model page asks, per second of output, $0.084 / $0.15 / $0.33
 * (1080p / 2K / 4K) in precise mode and $0.12 / $0.21 / $0.474 in creative mode, so a second
 * counts 1.9 to 10.5 units. A price already set in the admin is never replaced.
 */
final class Version46790 extends AbstractMigration
{
    public const RATES = [
        'blackforestlabs/flux-video-upscale' => 49.5,   // $0.045 / unit
    ];

    public function getDescription(): string { return 'Price FLUX Video Upscale.'; }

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
