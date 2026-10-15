<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Records the failed charge reported by the payment provider on a subscription (C2-30).';
    }

    public function up(Schema $schema): void
    {
        if (
            $schema->hasTable('subscription')
            && !$schema->getTable('subscription')->hasColumn('payment_failed_at')
        ) {
            $this->addSql('ALTER TABLE subscription ADD payment_failed_at DATETIME DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if (
            $schema->hasTable('subscription')
            && $schema->getTable('subscription')->hasColumn('payment_failed_at')
        ) {
            $this->addSql('ALTER TABLE subscription DROP COLUMN payment_failed_at');
        }
    }
}
