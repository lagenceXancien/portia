<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
        // Les comptes créés sans langue (SSO, installation) portaient en-US
        // sans que personne l'ait choisi. Tant que les textes d'Avatawork
        // étaient des clés françaises, cela ne se voyait pas ; avec des clés
        // anglaises (25/09), ces comptes seraient passés en anglais.
        $this->addSql("UPDATE `user` SET language = 'fr-FR' WHERE language = 'en-US'");
    }

    public function down(Schema $schema): void
    {
        // Irréversible : on ne sait plus quels comptes portaient en-US.
    }
}
