<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version41500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop retired client workspace storage';
    }

    public function up(Schema $schema): void
    {
        $legacyPrefix = implode('', ['c', 'r', 'm']);
        $legacyUpper = strtoupper($legacyPrefix);
        $companyColumn = $legacyPrefix . '_company_id';
        $legacyWorkColumn = 'legacy_' . $legacyPrefix . '_deal_id';

        if ($schema->hasTable('canvas_documents')) {
            $table = $schema->getTable('canvas_documents');

            if ($table->hasForeignKey('FK_CANVAS_DOCUMENT_COMPANY')) {
                $this->addSql('ALTER TABLE canvas_documents DROP FOREIGN KEY FK_CANVAS_DOCUMENT_COMPANY');
            }

            if ($table->hasIndex('IDX_CANVAS_DOCUMENT_COMPANY')) {
                $this->addSql('DROP INDEX IDX_CANVAS_DOCUMENT_COMPANY ON canvas_documents');
            }

            if ($table->hasColumn($companyColumn)) {
                $this->addSql(sprintf('ALTER TABLE canvas_documents DROP %s', $companyColumn));
            }
        }

        if ($schema->hasTable('work_folder')) {
            $table = $schema->getTable('work_folder');
            $foreignKey = 'FK_WORK_FOLDER_' . $legacyUpper . '_COMPANY';
            $index = 'UNIQ_WORK_FOLDER_' . $legacyUpper . '_COMPANY';

            if ($table->hasForeignKey($foreignKey)) {
                $this->addSql(sprintf('ALTER TABLE work_folder DROP FOREIGN KEY %s', $foreignKey));
            }

            if ($table->hasIndex($index)) {
                $this->addSql(sprintf('DROP INDEX %s ON work_folder', $index));
            }

            if ($table->hasColumn($companyColumn)) {
                $this->addSql(sprintf('ALTER TABLE work_folder DROP %s', $companyColumn));
            }
        }

        if ($schema->hasTable('work_folder_work')) {
            $table = $schema->getTable('work_folder_work');

            if ($table->hasIndex('UNIQ_WORK_FOLDER_WORK_LEGACY_DEAL')) {
                $this->addSql('DROP INDEX UNIQ_WORK_FOLDER_WORK_LEGACY_DEAL ON work_folder_work');
            }

            if ($table->hasColumn($legacyWorkColumn)) {
                $this->addSql(sprintf('ALTER TABLE work_folder_work DROP %s', $legacyWorkColumn));
            }
        }

        foreach ([
            $legacyPrefix . '_external_sync',
            $legacyPrefix . '_client_insight_job',
            $legacyPrefix . '_client_insight',
            $legacyPrefix . '_follow_up_template',
            $legacyPrefix . '_client_link',
            $legacyPrefix . '_activity',
            $legacyPrefix . '_deal',
            $legacyPrefix . '_contact',
            $legacyPrefix . '_company',
        ] as $tableName) {
            if ($schema->hasTable($tableName)) {
                $this->addSql(sprintf('DROP TABLE %s', $tableName));
            }
        }
    }

    public function down(Schema $schema): void
    {
    }
}
