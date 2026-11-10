<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The transcription models that replace OpenAI's (10/11): whisper-1 and gpt-4o-transcribe-diarize stop on
 * 26/02/2027. Priced at 1 100 credits per dollar: Scribe v2 (ElevenLabs) 0.22 $/h, gpt-transcribe
 * 0.0045 $/min. A plan that offers an old model offers its replacement. A price already set in the admin
 * and a plan already deciding are left as they are. Both stay off until the admin enables them.
 */
final class Version46840 extends AbstractMigration
{
    public const RATES = [
        'scribe_v2' => 0.0672,       // 0.22 $/h
        'gpt-transcribe' => 0.0825,  // 0.0045 $/min
    ];

    /** Replacement => the model whose plans it joins. */
    public const GRANTS = [
        'scribe_v2' => 'gpt-4o-transcribe-diarize',
        'gpt-transcribe' => 'whisper-1',
    ];

    public function getDescription(): string { return 'Price and grant the replacements of the OpenAI transcription models.'; }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('option')) {
            $paths = [];
            foreach (self::RATES as $key => $rate) {
                $paths[] = "'$.\"" . $key . "\"', " . $rate;
            }
            $this->addSql("UPDATE `option` SET value = JSON_INSERT(value, " . implode(', ', $paths) . ") "
                . "WHERE `key` = 'credit_rate' AND JSON_VALID(value)");
        }

        foreach (['plan', 'plan_snapshot'] as $table) {
            if (!$schema->hasTable($table)) {
                continue;
            }
            foreach (self::GRANTS as $new => $old) {
                $this->addSql("UPDATE `$table` SET config = JSON_INSERT(config, '$.models.\"$new\"', true) "
                    . "WHERE JSON_VALID(config) AND JSON_UNQUOTE(JSON_EXTRACT(config, '$.models.\"$old\"')) IN ('true', '1')");
            }
        }
    }

    public function down(Schema $schema): void
    {
        // Prices and plans may have been edited since; they are left in place.
    }
}
