<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version46698 extends AbstractMigration
{
    public function getDescription(): string { return 'Add the points a client places on a render to their comment (e26).'; }

    public function up(Schema $schema): void
    {
        if (!$this->platform instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) { return; }
        if ($schema->hasTable('client_presentation_comment') && !$schema->getTable('client_presentation_comment')->hasColumn('annotations')) {
            $this->addSql('ALTER TABLE client_presentation_comment ADD COLUMN annotations CLOB DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$this->platform instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) { return; }
        if ($schema->hasTable('client_presentation_comment') && $schema->getTable('client_presentation_comment')->hasColumn('annotations')) {
            $this->addSql('ALTER TABLE client_presentation_comment DROP COLUMN annotations');
        }
    }
}
