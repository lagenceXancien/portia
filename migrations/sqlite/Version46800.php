<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** What a workspace calls its teams, e.g. « BU » at L'Agence X (trou n°7, 23/10). Empty = « Team ». */
final class Version46800 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Workspace team labels, singular and plural.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->hasTable('workspace') ? $schema->getTable('workspace') : null;
        if ($table === null) {
            return;
        }
        if (!$table->hasColumn('team_label_singular')) {
            $this->addSql('ALTER TABLE workspace ADD team_label_singular VARCHAR(40) DEFAULT NULL');
        }
        if (!$table->hasColumn('team_label_plural')) {
            $this->addSql('ALTER TABLE workspace ADD team_label_plural VARCHAR(40) DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
    }
}
