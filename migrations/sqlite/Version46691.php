<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version46691 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Put accounts left on the en-US default in French, the platform language.';
    }

    public function up(Schema $schema): void
    {
        // Voir la migration MySQL du même numéro.
        $this->addSql("UPDATE \"user\" SET language = 'fr-FR' WHERE language = 'en-US'");
    }

    public function down(Schema $schema): void
    {
        // Irréversible : on ne sait plus quels comptes portaient en-US.
    }
}
