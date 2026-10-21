<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Prices Kling 4.0 and FLUX 3 Max, opened on 21/10, at 1 100 credits per dollar. fal's pricing
 * API bills its four endpoints in seconds at $0.157, a 720p second; the model
 * pages ask $0.235 a 1080p second, and for an edit or video references $0.094
 * (720p) or $0.141 (1080p) a second of source plus output. The catalogue says
 * how many units a second counts (fal_units_per_second). A price already set
 * in the admin is never replaced.
 *
 * FLUX 3 Max: a probe call billed 10 units for 5 s at 720p and 17.06 at
 * 1080p. fal sells the unit $0.02125 until 07/11 (75 % off), then $0.085: it
 * is priced at the full rate, so that the end of the offer never bills at a loss.
 */
final class Version46780 extends AbstractMigration
{
    public const RATES = [
        'kling/v4' => 172.7,                        // $0.157 / unit
        'kling/v4/video-to-video/edit' => 172.7,    // $0.157 / unit
        'blackforestlabs/flux-3-max' => 93.5,       // $0.085 / unit after the offer
    ];

    public function getDescription(): string { return 'Price Kling 4.0 and FLUX 3 Max.'; }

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
