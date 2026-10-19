<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261015100100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remembers the payment webhook events already processed (C2-34).';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('payment_webhook_event')) {
            $this->addSql(<<<'SQL'
CREATE TABLE payment_webhook_event (
    gateway VARCHAR(32) NOT NULL,
    event_id VARCHAR(255) NOT NULL,
    received_at DATETIME NOT NULL,
    PRIMARY KEY (gateway, event_id)
)
SQL);
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('payment_webhook_event')) {
            $this->addSql('DROP TABLE payment_webhook_event');
        }
    }
}
