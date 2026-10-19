<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44500 extends AbstractMigration
{
    private const TRASH_TABLES = [
        'work_folder',
        'library_item',
        'assistant',
        'preset',
        'visual_studio_project',
        'voice',
        'data_unit',
        'client_presentation',
    ];

    public function getDescription(): string
    {
        return 'Adds unified resource ACLs, folder inheritance, containment and 30-day trash metadata.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('resource_access_grant')) {
            $this->addSql(
                "CREATE TABLE resource_access_grant ("
                . "id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)', "
                . "workspace_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)', "
                . "resource_type VARCHAR(48) NOT NULL, "
                . "resource_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)', "
                . "principal_type VARCHAR(16) NOT NULL, "
                . "principal_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)', "
                . "role VARCHAR(16) NOT NULL, origin_key VARCHAR(96) NOT NULL, "
                . "created_by_user_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid_binary)', "
                . "created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', "
                . "updated_at DATETIME DEFAULT NULL, "
                . "INDEX IDX_ACCESS_GRANT_RESOURCE (workspace_id, resource_type, resource_id), "
                . "INDEX IDX_ACCESS_GRANT_PRINCIPAL (principal_type, principal_id), "
                . "INDEX IDX_ACCESS_GRANT_ORIGIN (origin_key), "
                . "INDEX IDX_ACCESS_GRANT_CREATED_BY (created_by_user_id), "
                . "UNIQUE INDEX UNIQ_ACCESS_GRANT_SOURCE "
                . "(workspace_id, resource_type, resource_id, principal_type, principal_id, origin_key), "
                . "PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 "
                . "COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB"
            );
            $this->addSql(
                'ALTER TABLE resource_access_grant ADD CONSTRAINT FK_ACCESS_GRANT_WORKSPACE '
                . 'FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE'
            );
            $this->addSql(
                'ALTER TABLE resource_access_grant ADD CONSTRAINT FK_ACCESS_GRANT_CREATED_BY '
                . 'FOREIGN KEY (created_by_user_id) REFERENCES user (id) ON DELETE SET NULL'
            );
        }

        if (!$schema->hasTable('work_folder_closure')) {
            $this->addSql(
                "CREATE TABLE work_folder_closure ("
                . "workspace_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)', "
                . "ancestor_folder_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)', "
                . "descendant_folder_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)', "
                . "depth INT UNSIGNED NOT NULL, "
                . "INDEX IDX_FOLDER_CLOSURE_DESCENDANT (workspace_id, descendant_folder_id, depth), "
                . "INDEX IDX_FOLDER_CLOSURE_ANCESTOR (workspace_id, ancestor_folder_id, depth), "
                . "PRIMARY KEY(ancestor_folder_id, descendant_folder_id)) "
                . "DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB"
            );
            $this->addSql(
                'ALTER TABLE work_folder_closure ADD CONSTRAINT FK_FOLDER_CLOSURE_WORKSPACE '
                . 'FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE'
            );
            $this->addSql(
                'ALTER TABLE work_folder_closure ADD CONSTRAINT FK_FOLDER_CLOSURE_ANCESTOR '
                . 'FOREIGN KEY (ancestor_folder_id) REFERENCES work_folder (id) ON DELETE CASCADE'
            );
            $this->addSql(
                'ALTER TABLE work_folder_closure ADD CONSTRAINT FK_FOLDER_CLOSURE_DESCENDANT '
                . 'FOREIGN KEY (descendant_folder_id) REFERENCES work_folder (id) ON DELETE CASCADE'
            );
        }

        if (!$schema->hasTable('access_migration_issue')) {
            $this->addSql(
                "CREATE TABLE access_migration_issue ("
                . "id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL, resource_type VARCHAR(48) NOT NULL, "
                . "resource_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid_binary)', "
                . "issue_code VARCHAR(64) NOT NULL, raw_reference VARCHAR(255) DEFAULT NULL, "
                . "created_at DATETIME NOT NULL, INDEX IDX_ACCESS_MIGRATION_ISSUE_CODE (issue_code), "
                . "PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB"
            );
        }

        foreach (self::TRASH_TABLES as $tableName) {
            if (!$schema->hasTable($tableName)) {
                continue;
            }
            $table = $schema->getTable($tableName);
            $parts = [];
            if (!$table->hasColumn('deleted_at')) {
                $parts[] = 'ADD deleted_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\'';
            }
            if (!$table->hasColumn('deleted_by_user_id')) {
                $parts[] = "ADD deleted_by_user_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid_binary)'";
            }
            if (!$table->hasColumn('purge_at')) {
                $parts[] = 'ADD purge_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\'';
            }
            if ($parts !== []) {
                $this->addSql('ALTER TABLE ' . $tableName . ' ' . implode(', ', $parts));
                $this->addSql('CREATE INDEX IDX_' . strtoupper($tableName) . '_PURGE_AT ON ' . $tableName . ' (purge_at)');
                $this->addSql('CREATE INDEX IDX_' . strtoupper($tableName) . '_DELETED_BY ON ' . $tableName . ' (deleted_by_user_id)');
                $this->addSql(
                    'ALTER TABLE ' . $tableName . ' ADD CONSTRAINT FK_' . strtoupper($tableName)
                    . '_DELETED_BY FOREIGN KEY (deleted_by_user_id) REFERENCES user (id) ON DELETE SET NULL'
                );
            }
        }

        if ($schema->hasTable('library_item') && !$schema->getTable('library_item')->hasColumn('work_folder_id')) {
            $this->addSql("ALTER TABLE library_item ADD work_folder_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid_binary)'");
            $this->addSql('CREATE INDEX IDX_LIBRARY_ITEM_WORK_FOLDER ON library_item (work_folder_id)');
            $this->addSql('ALTER TABLE library_item ADD CONSTRAINT FK_LIBRARY_ITEM_WORK_FOLDER FOREIGN KEY (work_folder_id) REFERENCES work_folder (id) ON DELETE SET NULL');
        }
        if ($schema->hasTable('visual_studio_project') && !$schema->getTable('visual_studio_project')->hasColumn('work_folder_id')) {
            $this->addSql("ALTER TABLE visual_studio_project ADD work_folder_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid_binary)'");
            $this->addSql('CREATE INDEX IDX_VISUAL_STUDIO_WORK_FOLDER ON visual_studio_project (work_folder_id)');
            $this->addSql('ALTER TABLE visual_studio_project ADD CONSTRAINT FK_VISUAL_STUDIO_WORK_FOLDER FOREIGN KEY (work_folder_id) REFERENCES work_folder (id) ON DELETE SET NULL');
        }
        if ($schema->hasTable('work_folder_link') && !$schema->getTable('work_folder_link')->hasColumn('share_mode')) {
            $this->addSql("ALTER TABLE work_folder_link ADD share_mode VARCHAR(24) NOT NULL DEFAULT 'locked'");
        }
        if ($schema->hasTable('client_presentation_comment') && !$schema->getTable('client_presentation_comment')->hasColumn('author_user_id')) {
            $this->addSql("ALTER TABLE client_presentation_comment ADD author_user_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid_binary)'");
            $this->addSql('CREATE INDEX IDX_CLIENT_PRESENTATION_COMMENT_AUTHOR_USER ON client_presentation_comment (author_user_id)');
            $this->addSql('ALTER TABLE client_presentation_comment ADD CONSTRAINT FK_CLIENT_PRESENTATION_COMMENT_AUTHOR_USER FOREIGN KEY (author_user_id) REFERENCES user (id) ON DELETE SET NULL');
        }

        $this->backfill();
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('client_presentation_comment') && $schema->getTable('client_presentation_comment')->hasColumn('author_user_id')) {
            $this->addSql('ALTER TABLE client_presentation_comment DROP FOREIGN KEY FK_CLIENT_PRESENTATION_COMMENT_AUTHOR_USER');
            $this->addSql('DROP INDEX IDX_CLIENT_PRESENTATION_COMMENT_AUTHOR_USER ON client_presentation_comment');
            $this->addSql('ALTER TABLE client_presentation_comment DROP author_user_id');
        }
        if ($schema->hasTable('work_folder_link') && $schema->getTable('work_folder_link')->hasColumn('share_mode')) {
            $this->addSql('ALTER TABLE work_folder_link DROP share_mode');
        }
        if ($schema->hasTable('visual_studio_project') && $schema->getTable('visual_studio_project')->hasColumn('work_folder_id')) {
            $this->addSql('ALTER TABLE visual_studio_project DROP FOREIGN KEY FK_VISUAL_STUDIO_WORK_FOLDER');
            $this->addSql('DROP INDEX IDX_VISUAL_STUDIO_WORK_FOLDER ON visual_studio_project');
            $this->addSql('ALTER TABLE visual_studio_project DROP work_folder_id');
        }
        if ($schema->hasTable('library_item') && $schema->getTable('library_item')->hasColumn('work_folder_id')) {
            $this->addSql('ALTER TABLE library_item DROP FOREIGN KEY FK_LIBRARY_ITEM_WORK_FOLDER');
            $this->addSql('DROP INDEX IDX_LIBRARY_ITEM_WORK_FOLDER ON library_item');
            $this->addSql('ALTER TABLE library_item DROP work_folder_id');
        }
        foreach (self::TRASH_TABLES as $tableName) {
            if (!$schema->hasTable($tableName) || !$schema->getTable($tableName)->hasColumn('deleted_at')) {
                continue;
            }
            $this->addSql('ALTER TABLE ' . $tableName . ' DROP FOREIGN KEY FK_' . strtoupper($tableName) . '_DELETED_BY');
            $this->addSql('ALTER TABLE ' . $tableName . ' DROP deleted_at, DROP deleted_by_user_id, DROP purge_at');
        }
        if ($schema->hasTable('work_folder_closure')) {
            $this->addSql('DROP TABLE work_folder_closure');
        }
        if ($schema->hasTable('resource_access_grant')) {
            $this->addSql('DROP TABLE resource_access_grant');
        }
        if ($schema->hasTable('access_migration_issue')) {
            $this->addSql('DROP TABLE access_migration_issue');
        }
    }

    private function backfill(): void
    {
        $this->addSql('UPDATE work_folder folder INNER JOIN workspace ON workspace.id = folder.workspace_id SET folder.owner_user_id = workspace.owner_id WHERE folder.owner_user_id IS NULL');
        $this->addSql(
            'INSERT IGNORE INTO work_folder_closure (workspace_id, ancestor_folder_id, descendant_folder_id, depth) '
            . 'WITH RECURSIVE folder_tree(workspace_id, ancestor_folder_id, descendant_folder_id, depth) AS ('
            . 'SELECT workspace_id, id, id, 0 FROM work_folder '
            . 'UNION ALL '
            . 'SELECT parent.workspace_id, parent.parent_id, tree.descendant_folder_id, tree.depth + 1 '
            . 'FROM folder_tree tree INNER JOIN work_folder parent ON parent.id = tree.ancestor_folder_id '
            . 'WHERE parent.parent_id IS NOT NULL AND tree.depth < 128) '
            . 'SELECT workspace_id, ancestor_folder_id, descendant_folder_id, depth FROM folder_tree'
        );

        $this->backfillWorkspaceGrants('work_folder', 'work_folder', "'editor'", 'workspace_id IS NOT NULL');
        $this->backfillWorkspaceGrants('library_item', 'library_item', "'editor'", 'visibility = 1');
        $this->backfillWorkspaceGrants('assistant', 'assistant', "'viewer'", 'visibility = 1 AND workspace_id IS NOT NULL');
        $this->backfillWorkspaceGrants('preset', 'preset', "'viewer'", "scope = 'workspace' AND workspace_id IS NOT NULL");
        $this->backfillWorkspaceGrants('voice', 'voice', "'viewer'", 'visibility = 1 AND workspace_id IS NOT NULL');
        $this->backfillWorkspaceGrants('data_unit', 'data_unit', "'viewer'", 'visibility = 1 AND workspace_id IS NOT NULL');
        $this->backfillWorkspaceGrants('library_item', 'library_item', "'viewer'", 'visibility = 2 AND workspace_id IS NOT NULL');
        $this->backfillWorkspaceGrants('assistant', 'assistant', "'viewer'", 'visibility = 2 AND workspace_id IS NOT NULL');
        $this->backfillWorkspaceGrants('voice', 'voice', "'viewer'", 'visibility = 2 AND workspace_id IS NOT NULL');
        $this->backfillWorkspaceGrants('data_unit', 'data_unit', "'viewer'", 'visibility = 2 AND workspace_id IS NOT NULL');

        $this->addSql(
            "INSERT INTO access_migration_issue (resource_type, resource_id, issue_code, raw_reference, created_at) "
            . "SELECT 'library_item', item.id, 'invalid_or_cross_workspace_folder', "
            . "JSON_UNQUOTE(JSON_EXTRACT(item.meta, '$.work_folder_id')), UTC_TIMESTAMP() FROM library_item item "
            . "WHERE item.meta IS NOT NULL AND JSON_EXTRACT(item.meta, '$.work_folder_id') IS NOT NULL "
            . "AND NOT EXISTS (SELECT 1 FROM work_folder folder WHERE folder.workspace_id = item.workspace_id "
            . "AND folder.id = UNHEX(REPLACE(JSON_UNQUOTE(JSON_EXTRACT(item.meta, '$.work_folder_id')), '-', '')))"
        );
        $this->addSql(
            "INSERT INTO access_migration_issue (resource_type, resource_id, issue_code, raw_reference, created_at) "
            . "SELECT 'visual_studio_project', project.id, 'invalid_or_cross_workspace_folder', "
            . "JSON_UNQUOTE(JSON_EXTRACT(project.metadata, '$.work_folder_id')), UTC_TIMESTAMP() FROM visual_studio_project project "
            . "WHERE project.metadata IS NOT NULL AND JSON_EXTRACT(project.metadata, '$.work_folder_id') IS NOT NULL "
            . "AND NOT EXISTS (SELECT 1 FROM work_folder folder WHERE folder.workspace_id = project.workspace_id "
            . "AND folder.id = UNHEX(REPLACE(JSON_UNQUOTE(JSON_EXTRACT(project.metadata, '$.work_folder_id')), '-', '')))"
        );

        $this->addSql(
            "UPDATE library_item item JOIN work_folder folder "
            . "ON folder.id = UNHEX(REPLACE(JSON_UNQUOTE(JSON_EXTRACT(item.meta, '$.work_folder_id')), '-', '')) "
            . 'AND folder.workspace_id = item.workspace_id SET item.work_folder_id = folder.id '
            . "WHERE item.meta IS NOT NULL AND JSON_EXTRACT(item.meta, '$.work_folder_id') IS NOT NULL"
        );
        $this->addSql(
            "UPDATE visual_studio_project project JOIN work_folder folder "
            . "ON folder.id = UNHEX(REPLACE(JSON_UNQUOTE(JSON_EXTRACT(project.metadata, '$.work_folder_id')), '-', '')) "
            . 'AND folder.workspace_id = project.workspace_id SET project.work_folder_id = folder.id '
            . "WHERE project.metadata IS NOT NULL AND JSON_EXTRACT(project.metadata, '$.work_folder_id') IS NOT NULL"
        );
        $this->addSql(
            "INSERT INTO access_migration_issue (resource_type, resource_id, issue_code, raw_reference, created_at) "
            . "SELECT 'library_item', item.id, 'task_folder_cross_workspace', "
            . "LOWER(CONCAT(SUBSTRING(HEX(task.folder_id), 1, 8), '-', "
            . "SUBSTRING(HEX(task.folder_id), 9, 4), '-', SUBSTRING(HEX(task.folder_id), 13, 4), '-', "
            . "SUBSTRING(HEX(task.folder_id), 17, 4), '-', SUBSTRING(HEX(task.folder_id), 21, 12))), "
            . "UTC_TIMESTAMP() FROM library_item item "
            . 'INNER JOIN work_folder_task task ON task.document_id = item.id '
            . 'INNER JOIN work_folder folder ON folder.id = task.folder_id '
            . 'WHERE folder.workspace_id <> item.workspace_id'
        );
        $this->addSql(
            'UPDATE library_item item INNER JOIN work_folder_task task ON task.document_id = item.id '
            . 'INNER JOIN work_folder folder ON folder.id = task.folder_id '
            . 'SET item.work_folder_id = folder.id WHERE item.work_folder_id IS NULL '
            . 'AND folder.workspace_id = item.workspace_id'
        );
    }

    private function backfillWorkspaceGrants(
        string $table,
        string $resourceType,
        string $role,
        string $condition,
    ): void {
        $this->addSql(
            "INSERT IGNORE INTO resource_access_grant "
            . '(id, workspace_id, resource_type, resource_id, principal_type, principal_id, role, origin_key, created_by_user_id, created_at) '
            . "SELECT UNHEX(REPLACE(UUID(), '-', '')), workspace_id, '$resourceType', id, "
            . "'workspace', workspace_id, $role, 'direct', NULL, UTC_TIMESTAMP() "
            . "FROM $table WHERE $condition"
        );
    }
}
