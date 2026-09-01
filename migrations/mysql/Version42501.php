<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
            $table = $schema->getTable('client_presentation');
            if ($table->hasIndex('IDX_CLIENT_PRESENTATION_PUBLIC_TOKEN')) {
                $this->addSql('DROP INDEX IDX_CLIENT_PRESENTATION_PUBLIC_TOKEN ON client_presentation');
            }
            if (!$table->hasIndex('UNIQ_CLIENT_PRESENTATION_PUBLIC_TOKEN')) {
                $this->addSql('CREATE UNIQUE INDEX UNIQ_CLIENT_PRESENTATION_PUBLIC_TOKEN ON client_presentation (public_token)');
            }
        }

        if ($schema->hasTable('client_presentation_recipient')) {
            $table = $schema->getTable('client_presentation_recipient');
            if ($table->hasIndex('IDX_CLIENT_PRESENTATION_RECIPIENT_TOKEN')) {
                $this->addSql('DROP INDEX IDX_CLIENT_PRESENTATION_RECIPIENT_TOKEN ON client_presentation_recipient');
            }
            if (!$table->hasIndex('UNIQ_CLIENT_PRESENTATION_RECIPIENT_TOKEN')) {
                $this->addSql('CREATE UNIQUE INDEX UNIQ_CLIENT_PRESENTATION_RECIPIENT_TOKEN ON client_presentation_recipient (token)');
            }
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('client_presentation')) {
            $table = $schema->getTable('client_presentation');
            if ($table->hasIndex('UNIQ_CLIENT_PRESENTATION_PUBLIC_TOKEN')) {
                $this->addSql('DROP INDEX UNIQ_CLIENT_PRESENTATION_PUBLIC_TOKEN ON client_presentation');
            }
            if (!$table->hasIndex('IDX_CLIENT_PRESENTATION_PUBLIC_TOKEN')) {
                $this->addSql('CREATE INDEX IDX_CLIENT_PRESENTATION_PUBLIC_TOKEN ON client_presentation (public_token)');
            }
        }

        if ($schema->hasTable('client_presentation_recipient')) {
            $table = $schema->getTable('client_presentation_recipient');
            if ($table->hasIndex('UNIQ_CLIENT_PRESENTATION_RECIPIENT_TOKEN')) {
                $this->addSql('DROP INDEX UNIQ_CLIENT_PRESENTATION_RECIPIENT_TOKEN ON client_presentation_recipient');
            }
            if (!$table->hasIndex('IDX_CLIENT_PRESENTATION_RECIPIENT_TOKEN')) {
                $this->addSql('CREATE INDEX IDX_CLIENT_PRESENTATION_RECIPIENT_TOKEN ON client_presentation_recipient (token)');
            }
        }
    }
}
