<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Prices a Composio action (decision of 12/10): what Composio bills, $0.0003
 * a call on the Pro plan, at 1 100 credits per dollar, so 0.33 credit. A
 * price already set in the admin is never replaced.
 */
final class Version46750 extends AbstractMigration
{
    public function getDescription(): string { return 'Price a Composio action at 0.33 credit.'; }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('option')) {
            $this->addSql("UPDATE `option` SET value = json_insert(value, '$.\"composio\"', 0.33) WHERE `key` = 'credit_rate' AND json_valid(value)");
        }
    }

    public function down(Schema $schema): void
    {
    }
}
