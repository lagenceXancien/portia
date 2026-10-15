<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Prices the image and video models opened on 12/10, at 1 100 credits per
 * dollar, from the providers' pages read that day. fal video prices are per
 * fal billable unit: a probe call showed that Wan 3.0 (4 units for 2 s at
 * 720p) and Gemini Omni Flash (10.03 for 3 s at 720p) already count the
 * resolution in their units. A price already set in the admin is never replaced.
 */
final class Version46760 extends AbstractMigration
{
    public const RATES = [
        'bytedance/seedance-2.5' => 23.54,                  // $0.0214 / 1 000 tokens
        'bytedance/seedance-2.5-1080p' => 25.74,            // $0.0234 / 1 000 tokens
        'alibaba/wan-3.0' => 55,                            // $0.05 / unit (a 480p second)
        'alibaba/wan-3.0-prime' => 55,                      // $0.05 / unit, 1.36 of them a 480p second ($0.068)
        'google/gemini-omni-flash/v1.1' => 33,              // $0.03 / unit (a 360p second)
        'bytedance/seedream/v5/pro' => 74.25,               // $0.0675 / image
        'google/nano-banana-2.1' => 48.4,                   // $0.044 / 1K image (edit price)
        'google/nano-banana-2.1-1k' => 48.4,
        'google/nano-banana-2.1-2k' => 69.3,                // $0.063
        'google/nano-banana-2.1-4k' => 151.8,               // $0.138
        'blackforestlabs/flux-3/text-to-image' => 52.8,     // $0.048 / megapixel
        'ideogram/v4.5' => 66,                              // $0.06 / image, medium
        'ideogram/v4.5-low' => 33,                          // $0.03
        'ideogram/v4.5-medium' => 66,
        'ideogram/v4.5-high' => 242,                        // $0.22
        'gpt-image-2.5-flare-input' => 0.0055,              // $5 / MTok
        'gpt-image-2.5-flare-image' => 0.0088,              // $8 / MTok
        'gpt-image-2.5-flare-output' => 0.033,              // $30 / MTok
        'gpt-image-2.5-sunburst-input' => 0.0055,
        'gpt-image-2.5-sunburst-image' => 0.0088,
        'gpt-image-2.5-sunburst-output' => 0.033,
        'grok-imagine-video-1.5' => 88,                     // $0.08 / second, 480p
        'grok-imagine-video-1.5-480p' => 88,
        'grok-imagine-video-1.5-720p' => 154,               // $0.14
        'grok-imagine-video-1.5-1080p' => 275,              // $0.25
        'grok-imagine-video-1.5-image' => 11,               // $0.01 / input image
    ];

    public function getDescription(): string { return 'Price the image and video models opened on 12/10.'; }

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
