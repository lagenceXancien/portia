<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version42501 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds unique constraints to client presentation public and recipient tokens.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('client_presentation')) {
            $this->addSql('DROP INDEX IF EXISTS IDX_CLIENT_PRESENTATION_PUBLIC_TOKEN');
            $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS UNIQ_CLIENT_PRESENTATION_PUBLIC_TOKEN ON client_presentation (public_token)');
        }

        if ($schema->hasTable('client_presentation_recipient')) {
            $this->addSql('DROP INDEX IF EXISTS IDX_CLIENT_PRESENTATION_RECIPIENT_TOKEN');
            $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS UNIQ_CLIENT_PRESENTATION_RECIPIENT_TOKEN ON client_presentation_recipient (token)');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('client_presentation')) {
            $this->addSql('DROP INDEX IF EXISTS UNIQ_CLIENT_PRESENTATION_PUBLIC_TOKEN');
            $this->addSql('CREATE INDEX IF NOT EXISTS IDX_CLIENT_PRESENTATION_PUBLIC_TOKEN ON client_presentation (public_token)');
        }

        if ($schema->hasTable('client_presentation_recipient')) {
            $this->addSql('DROP INDEX IF EXISTS UNIQ_CLIENT_PRESENTATION_RECIPIENT_TOKEN');
            $this->addSql('CREATE INDEX IF NOT EXISTS IDX_CLIENT_PRESENTATION_RECIPIENT_TOKEN ON client_presentation_recipient (token)');
        }
    }
}
