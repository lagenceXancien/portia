<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version43000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds work folder explorer indexes.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('work_folder')) {
            return;
        }

        $table = $schema->getTable('work_folder');

        if (!$table->hasIndex('IDX_WORK_FOLDER_WORKSPACE_CREATED')) {
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_WORKSPACE_CREATED ON work_folder (workspace_id, created_at)');
        }

        if (!$table->hasIndex('IDX_WORK_FOLDER_WORKSPACE_UPDATED')) {
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_WORKSPACE_UPDATED ON work_folder (workspace_id, updated_at)');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('work_folder')) {
            return;
        }

        $table = $schema->getTable('work_folder');

        if ($table->hasIndex('IDX_WORK_FOLDER_WORKSPACE_CREATED')) {
            $this->addSql('DROP INDEX IDX_WORK_FOLDER_WORKSPACE_CREATED ON work_folder');
        }

        if ($table->hasIndex('IDX_WORK_FOLDER_WORKSPACE_UPDATED')) {
            $this->addSql('DROP INDEX IDX_WORK_FOLDER_WORKSPACE_UPDATED ON work_folder');
        }
    }
}
