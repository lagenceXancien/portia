<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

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
                'CREATE TABLE resource_access_grant ('
                . 'id BLOB NOT NULL, workspace_id BLOB NOT NULL, resource_type VARCHAR(48) NOT NULL, '
                . 'resource_id BLOB NOT NULL, principal_type VARCHAR(16) NOT NULL, principal_id BLOB NOT NULL, '
                . 'role VARCHAR(16) NOT NULL, origin_key VARCHAR(96) NOT NULL, created_by_user_id BLOB DEFAULT NULL, '
                . 'created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, PRIMARY KEY(id), '
                . 'CONSTRAINT FK_ACCESS_GRANT_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, '
                . 'CONSTRAINT FK_ACCESS_GRANT_CREATED_BY FOREIGN KEY (created_by_user_id) REFERENCES user (id) ON DELETE SET NULL)'
            );
            $this->addSql('CREATE INDEX IDX_ACCESS_GRANT_RESOURCE ON resource_access_grant (workspace_id, resource_type, resource_id)');
            $this->addSql('CREATE INDEX IDX_ACCESS_GRANT_PRINCIPAL ON resource_access_grant (principal_type, principal_id)');
            $this->addSql('CREATE INDEX IDX_ACCESS_GRANT_ORIGIN ON resource_access_grant (origin_key)');
            $this->addSql('CREATE INDEX IDX_ACCESS_GRANT_CREATED_BY ON resource_access_grant (created_by_user_id)');
            $this->addSql('CREATE UNIQUE INDEX UNIQ_ACCESS_GRANT_SOURCE ON resource_access_grant (workspace_id, resource_type, resource_id, principal_type, principal_id, origin_key)');
        }

        if (!$schema->hasTable('work_folder_closure')) {
            $this->addSql(
                'CREATE TABLE work_folder_closure ('
                . 'workspace_id BLOB NOT NULL, ancestor_folder_id BLOB NOT NULL, descendant_folder_id BLOB NOT NULL, '
                . 'depth INTEGER UNSIGNED NOT NULL, PRIMARY KEY(ancestor_folder_id, descendant_folder_id), '
                . 'CONSTRAINT FK_FOLDER_CLOSURE_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, '
                . 'CONSTRAINT FK_FOLDER_CLOSURE_ANCESTOR FOREIGN KEY (ancestor_folder_id) REFERENCES work_folder (id) ON DELETE CASCADE, '
                . 'CONSTRAINT FK_FOLDER_CLOSURE_DESCENDANT FOREIGN KEY (descendant_folder_id) REFERENCES work_folder (id) ON DELETE CASCADE)'
            );
            $this->addSql('CREATE INDEX IDX_FOLDER_CLOSURE_DESCENDANT ON work_folder_closure (workspace_id, descendant_folder_id, depth)');
            $this->addSql('CREATE INDEX IDX_FOLDER_CLOSURE_ANCESTOR ON work_folder_closure (workspace_id, ancestor_folder_id, depth)');
        }

        if (!$schema->hasTable('access_migration_issue')) {
            $this->addSql(
                'CREATE TABLE access_migration_issue ('
                . 'id INTEGER PRIMARY KEY AUTOINCREMENT, resource_type VARCHAR(48) NOT NULL, '
                . 'resource_id BLOB DEFAULT NULL, issue_code VARCHAR(64) NOT NULL, '
                . 'raw_reference VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL)'
            );
            $this->addSql('CREATE INDEX IDX_ACCESS_MIGRATION_ISSUE_CODE ON access_migration_issue (issue_code)');
        }

        foreach (self::TRASH_TABLES as $tableName) {
            if (!$schema->hasTable($tableName)) {
                continue;
            }
            $table = $schema->getTable($tableName);
            if (!$table->hasColumn('deleted_at')) {
                $this->addSql('ALTER TABLE ' . $tableName . ' ADD COLUMN deleted_at DATETIME DEFAULT NULL');
            }
            if (!$table->hasColumn('deleted_by_user_id')) {
                $this->addSql('ALTER TABLE ' . $tableName . ' ADD COLUMN deleted_by_user_id BLOB DEFAULT NULL');
            }
            if (!$table->hasColumn('purge_at')) {
                $this->addSql('ALTER TABLE ' . $tableName . ' ADD COLUMN purge_at DATETIME DEFAULT NULL');
            }
            $this->addSql('CREATE INDEX IDX_' . strtoupper($tableName) . '_PURGE_AT ON ' . $tableName . ' (purge_at)');
            $this->addSql('CREATE INDEX IDX_' . strtoupper($tableName) . '_DELETED_BY ON ' . $tableName . ' (deleted_by_user_id)');
        }

        if ($schema->hasTable('library_item') && !$schema->getTable('library_item')->hasColumn('work_folder_id')) {
            $this->addSql('ALTER TABLE library_item ADD COLUMN work_folder_id BLOB DEFAULT NULL');
            $this->addSql('CREATE INDEX IDX_LIBRARY_ITEM_WORK_FOLDER ON library_item (work_folder_id)');
        }
        if ($schema->hasTable('visual_studio_project') && !$schema->getTable('visual_studio_project')->hasColumn('work_folder_id')) {
            $this->addSql('ALTER TABLE visual_studio_project ADD COLUMN work_folder_id BLOB DEFAULT NULL');
            $this->addSql('CREATE INDEX IDX_VISUAL_STUDIO_WORK_FOLDER ON visual_studio_project (work_folder_id)');
        }
        if ($schema->hasTable('work_folder_link') && !$schema->getTable('work_folder_link')->hasColumn('share_mode')) {
            $this->addSql("ALTER TABLE work_folder_link ADD COLUMN share_mode VARCHAR(24) NOT NULL DEFAULT 'locked'");
        }
        if ($schema->hasTable('client_presentation_comment') && !$schema->getTable('client_presentation_comment')->hasColumn('author_user_id')) {
            $this->addSql('ALTER TABLE client_presentation_comment ADD COLUMN author_user_id BLOB DEFAULT NULL');
            $this->addSql('CREATE INDEX IDX_CLIENT_PRESENTATION_COMMENT_AUTHOR_USER ON client_presentation_comment (author_user_id)');
        }

        $this->backfill();
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('client_presentation_comment') && $schema->getTable('client_presentation_comment')->hasColumn('author_user_id')) {
            $this->addSql('DROP INDEX IDX_CLIENT_PRESENTATION_COMMENT_AUTHOR_USER');
            $this->addSql('ALTER TABLE client_presentation_comment DROP COLUMN author_user_id');
        }
        if ($schema->hasTable('work_folder_link') && $schema->getTable('work_folder_link')->hasColumn('share_mode')) {
            $this->addSql('ALTER TABLE work_folder_link DROP COLUMN share_mode');
        }
        if ($schema->hasTable('visual_studio_project') && $schema->getTable('visual_studio_project')->hasColumn('work_folder_id')) {
            $this->addSql('DROP INDEX IDX_VISUAL_STUDIO_WORK_FOLDER');
            $this->addSql('ALTER TABLE visual_studio_project DROP COLUMN work_folder_id');
        }
        if ($schema->hasTable('library_item') && $schema->getTable('library_item')->hasColumn('work_folder_id')) {
            $this->addSql('DROP INDEX IDX_LIBRARY_ITEM_WORK_FOLDER');
            $this->addSql('ALTER TABLE library_item DROP COLUMN work_folder_id');
        }
        foreach (self::TRASH_TABLES as $tableName) {
            if (!$schema->hasTable($tableName) || !$schema->getTable($tableName)->hasColumn('deleted_at')) {
                continue;
            }
            $this->addSql('DROP INDEX IDX_' . strtoupper($tableName) . '_PURGE_AT');
            $this->addSql('DROP INDEX IDX_' . strtoupper($tableName) . '_DELETED_BY');
            $this->addSql('ALTER TABLE ' . $tableName . ' DROP COLUMN deleted_at');
            $this->addSql('ALTER TABLE ' . $tableName . ' DROP COLUMN deleted_by_user_id');
            $this->addSql('ALTER TABLE ' . $tableName . ' DROP COLUMN purge_at');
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
        $this->addSql('UPDATE work_folder SET owner_user_id = (SELECT owner_id FROM workspace WHERE workspace.id = work_folder.workspace_id) WHERE owner_user_id IS NULL');
        $this->addSql(
            'WITH RECURSIVE folder_tree(workspace_id, ancestor_folder_id, descendant_folder_id, depth) AS ('
            . 'SELECT workspace_id, id, id, 0 FROM work_folder '
            . 'UNION ALL '
            . 'SELECT parent.workspace_id, parent.parent_id, tree.descendant_folder_id, tree.depth + 1 '
            . 'FROM folder_tree tree INNER JOIN work_folder parent ON parent.id = tree.ancestor_folder_id '
            . 'WHERE parent.parent_id IS NOT NULL AND tree.depth < 128) '
            . 'INSERT OR IGNORE INTO work_folder_closure (workspace_id, ancestor_folder_id, descendant_folder_id, depth) '
            . 'SELECT workspace_id, ancestor_folder_id, descendant_folder_id, depth FROM folder_tree'
        );

        $this->backfillWorkspaceGrants('work_folder', 'work_folder', 'editor', 'workspace_id IS NOT NULL');
        $this->backfillWorkspaceGrants('library_item', 'library_item', 'editor', 'visibility = 1');
        $this->backfillWorkspaceGrants('assistant', 'assistant', 'viewer', 'visibility = 1 AND workspace_id IS NOT NULL');
        $this->backfillWorkspaceGrants('preset', 'preset', 'viewer', "scope = 'workspace' AND workspace_id IS NOT NULL");
        $this->backfillWorkspaceGrants('voice', 'voice', 'viewer', 'visibility = 1 AND workspace_id IS NOT NULL');
        $this->backfillWorkspaceGrants('data_unit', 'data_unit', 'viewer', 'visibility = 1 AND workspace_id IS NOT NULL');
        $this->backfillWorkspaceGrants('library_item', 'library_item', 'viewer', 'visibility = 2 AND workspace_id IS NOT NULL');
        $this->backfillWorkspaceGrants('assistant', 'assistant', 'viewer', 'visibility = 2 AND workspace_id IS NOT NULL');
        $this->backfillWorkspaceGrants('voice', 'voice', 'viewer', 'visibility = 2 AND workspace_id IS NOT NULL');
        $this->backfillWorkspaceGrants('data_unit', 'data_unit', 'viewer', 'visibility = 2 AND workspace_id IS NOT NULL');

        $this->addSql(
            "INSERT INTO access_migration_issue (resource_type, resource_id, issue_code, raw_reference, created_at) "
            . "SELECT 'library_item', item.id, 'invalid_or_cross_workspace_folder', "
            . "json_extract(item.meta, '$.work_folder_id'), CURRENT_TIMESTAMP FROM library_item item "
            . "WHERE item.meta IS NOT NULL AND json_valid(item.meta) = 1 "
            . "AND json_extract(item.meta, '$.work_folder_id') IS NOT NULL "
            . "AND NOT EXISTS (SELECT 1 FROM work_folder folder WHERE folder.workspace_id = item.workspace_id "
            . "AND lower(hex(folder.id)) = replace(lower(json_extract(item.meta, '$.work_folder_id')), '-', ''))"
        );
        $this->addSql(
            "INSERT INTO access_migration_issue (resource_type, resource_id, issue_code, raw_reference, created_at) "
            . "SELECT 'visual_studio_project', project.id, 'invalid_or_cross_workspace_folder', "
            . "json_extract(project.metadata, '$.work_folder_id'), CURRENT_TIMESTAMP FROM visual_studio_project project "
            . "WHERE project.metadata IS NOT NULL AND json_valid(project.metadata) = 1 "
            . "AND json_extract(project.metadata, '$.work_folder_id') IS NOT NULL "
            . "AND NOT EXISTS (SELECT 1 FROM work_folder folder WHERE folder.workspace_id = project.workspace_id "
            . "AND lower(hex(folder.id)) = replace(lower(json_extract(project.metadata, '$.work_folder_id')), '-', ''))"
        );

        $this->addSql(
            "UPDATE library_item SET work_folder_id = (SELECT folder.id FROM work_folder folder "
            . "WHERE folder.workspace_id = library_item.workspace_id "
            . "AND lower(hex(folder.id)) = replace(lower(json_extract(library_item.meta, '$.work_folder_id')), '-', '') LIMIT 1) "
            . "WHERE meta IS NOT NULL AND json_extract(meta, '$.work_folder_id') IS NOT NULL"
        );
        $this->addSql(
            "UPDATE visual_studio_project SET work_folder_id = (SELECT folder.id FROM work_folder folder "
            . "WHERE folder.workspace_id = visual_studio_project.workspace_id "
            . "AND lower(hex(folder.id)) = replace(lower(json_extract(visual_studio_project.metadata, '$.work_folder_id')), '-', '') LIMIT 1) "
            . "WHERE metadata IS NOT NULL AND json_extract(metadata, '$.work_folder_id') IS NOT NULL"
        );
        $this->addSql(
            "INSERT INTO access_migration_issue (resource_type, resource_id, issue_code, raw_reference, created_at) "
            . "SELECT 'library_item', item.id, 'task_folder_cross_workspace', "
            . "lower(hex(task.folder_id)), CURRENT_TIMESTAMP FROM library_item item "
            . 'INNER JOIN work_folder_task task ON task.document_id = item.id '
            . 'INNER JOIN work_folder folder ON folder.id = task.folder_id '
            . 'WHERE folder.workspace_id <> item.workspace_id'
        );
        $this->addSql(
            'UPDATE library_item SET work_folder_id = (SELECT task.folder_id FROM work_folder_task task '
            . 'INNER JOIN work_folder folder ON folder.id = task.folder_id '
            . 'WHERE task.document_id = library_item.id AND folder.workspace_id = library_item.workspace_id LIMIT 1) '
            . 'WHERE work_folder_id IS NULL AND EXISTS (SELECT 1 FROM work_folder_task task '
            . 'INNER JOIN work_folder folder ON folder.id = task.folder_id '
            . 'WHERE task.document_id = library_item.id AND folder.workspace_id = library_item.workspace_id)'
        );
    }

    private function backfillWorkspaceGrants(
        string $table,
        string $resourceType,
        string $role,
        string $condition,
    ): void {
        $this->addSql(
            'INSERT OR IGNORE INTO resource_access_grant '
            . '(id, workspace_id, resource_type, resource_id, principal_type, principal_id, role, origin_key, created_by_user_id, created_at) '
            . "SELECT randomblob(16), workspace_id, '$resourceType', id, 'workspace', workspace_id, '$role', 'direct', NULL, CURRENT_TIMESTAMP "
            . "FROM $table WHERE $condition"
        );
    }
}
