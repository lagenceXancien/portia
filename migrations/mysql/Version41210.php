<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version41210 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Backfill legacy project work rows into canonical work folder tasks';
    }

    public function up(Schema $schema): void
    {
        if (
            !$schema->hasTable('library_item')
            || !$schema->hasTable('work_folder_work')
            || !$schema->hasTable('work_folder_task')
        ) {
            return;
        }

        $this->addSql(<<<'SQL'
            INSERT INTO library_item (
                id, workspace_id, user_id, preset_id, output_file_id, input_file_id,
                voice_id, visibility, created_at, updated_at, request_params, model,
                used_credit_count, discr, title, content, cover_image_file_id, state,
                progress, meta, external_id, is_pinned, pinned_at, editor_value,
                editor_version, editor_updated_at, editor_review_state,
                editor_review_version, editor_review_updated_at
            )
            SELECT
                w.id,
                wf.workspace_id,
                COALESCE(w.user_id, wf.owner_user_id, ws.owner_id),
                NULL,
                NULL,
                NULL,
                NULL,
                0,
                w.created_at,
                w.updated_at,
                JSON_OBJECT(),
                NULL,
                0,
                'document',
                w.title,
                w.description,
                NULL,
                3,
                NULL,
                JSON_OBJECT(
                    'legacy_source', 'work_folder_work',
                    'legacy_work_id', LOWER(CONCAT(SUBSTR(HEX(w.id), 1, 8), '-', SUBSTR(HEX(w.id), 9, 4), '-', SUBSTR(HEX(w.id), 13, 4), '-', SUBSTR(HEX(w.id), 17, 4), '-', SUBSTR(HEX(w.id), 21))),
                    'work_folder_id', LOWER(CONCAT(SUBSTR(HEX(wf.id), 1, 8), '-', SUBSTR(HEX(wf.id), 9, 4), '-', SUBSTR(HEX(wf.id), 13, 4), '-', SUBSTR(HEX(wf.id), 17, 4), '-', SUBSTR(HEX(wf.id), 21))),
                    'work_folder_name', wf.name,
                    'work_folder_task_id', LOWER(CONCAT(SUBSTR(HEX(w.id), 1, 8), '-', SUBSTR(HEX(w.id), 9, 4), '-', SUBSTR(HEX(w.id), 13, 4), '-', SUBSTR(HEX(w.id), 17, 4), '-', SUBSTR(HEX(w.id), 21))),
                    'work_folder_parent_id', CASE
                        WHEN parent.id IS NULL THEN NULL
                        ELSE LOWER(CONCAT(SUBSTR(HEX(parent.id), 1, 8), '-', SUBSTR(HEX(parent.id), 9, 4), '-', SUBSTR(HEX(parent.id), 13, 4), '-', SUBSTR(HEX(parent.id), 17, 4), '-', SUBSTR(HEX(parent.id), 21)))
                    END,
                    'work_folder_parent_name', parent.name
                ),
                CONCAT(
                    'work-folder-task:',
                    LOWER(CONCAT(SUBSTR(HEX(w.id), 1, 8), '-', SUBSTR(HEX(w.id), 9, 4), '-', SUBSTR(HEX(w.id), 13, 4), '-', SUBSTR(HEX(w.id), 17, 4), '-', SUBSTR(HEX(w.id), 21))),
                    ':document'
                ),
                0,
                NULL,
                NULL,
                0,
                NULL,
                JSON_OBJECT('comments', JSON_ARRAY()),
                0,
                NULL
            FROM work_folder_work w
            INNER JOIN work_folder wf ON wf.id = w.folder_id AND wf.type = 'project'
            INNER JOIN workspace ws ON ws.id = wf.workspace_id
            LEFT JOIN work_folder parent ON parent.id = wf.parent_id
            WHERE COALESCE(w.user_id, wf.owner_user_id, ws.owner_id) IS NOT NULL
              AND NOT EXISTS (
                  SELECT 1
                  FROM library_item existing
                  WHERE existing.id = w.id
              )
        SQL);

        $this->addSql(<<<'SQL'
            INSERT INTO work_folder_task (
                id, folder_id, document_id, user_id, title, description,
                status, priority, due_at, remind_at, completed_at, sort_order,
                metadata, created_at, updated_at
            )
            SELECT
                w.id,
                w.folder_id,
                li.id,
                w.user_id,
                w.title,
                w.description,
                CASE w.state
                    WHEN 'done' THEN 'done'
                    WHEN 'cancelled' THEN 'cancelled'
                    WHEN 'waiting' THEN 'waiting'
                    WHEN 'in_progress' THEN 'in_progress'
                    ELSE 'todo'
                END,
                CASE w.priority
                    WHEN 'urgent' THEN 'urgent'
                    WHEN 'high' THEN 'high'
                    WHEN 'low' THEN 'low'
                    ELSE 'normal'
                END,
                w.due_at,
                NULL,
                CASE WHEN w.state = 'done' THEN COALESCE(w.updated_at, w.created_at) ELSE NULL END,
                0,
                JSON_OBJECT(
                    'legacy_source', 'work_folder_work',
                    'legacy_work_id', LOWER(CONCAT(SUBSTR(HEX(w.id), 1, 8), '-', SUBSTR(HEX(w.id), 9, 4), '-', SUBSTR(HEX(w.id), 13, 4), '-', SUBSTR(HEX(w.id), 17, 4), '-', SUBSTR(HEX(w.id), 21)))
                ),
                w.created_at,
                w.updated_at
            FROM work_folder_work w
            INNER JOIN work_folder wf ON wf.id = w.folder_id AND wf.type = 'project'
            INNER JOIN library_item li
                ON li.id = w.id
               AND li.external_id = CONCAT(
                    'work-folder-task:',
                    LOWER(CONCAT(SUBSTR(HEX(w.id), 1, 8), '-', SUBSTR(HEX(w.id), 9, 4), '-', SUBSTR(HEX(w.id), 13, 4), '-', SUBSTR(HEX(w.id), 17, 4), '-', SUBSTR(HEX(w.id), 21))),
                    ':document'
               )
            WHERE NOT EXISTS (
                SELECT 1
                FROM work_folder_task existing
                WHERE existing.id = w.id
            )
        SQL);

        $this->addSql(<<<'SQL'
            UPDATE work_folder_task task
            INNER JOIN work_folder_work w ON w.id = task.id
            INNER JOIN library_item li
                ON li.id = w.id
               AND li.external_id = CONCAT(
                    'work-folder-task:',
                    LOWER(CONCAT(SUBSTR(HEX(w.id), 1, 8), '-', SUBSTR(HEX(w.id), 9, 4), '-', SUBSTR(HEX(w.id), 13, 4), '-', SUBSTR(HEX(w.id), 17, 4), '-', SUBSTR(HEX(w.id), 21))),
                    ':document'
               )
            SET task.document_id = li.id
            WHERE task.document_id IS NULL
        SQL);
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('work_folder_task')) {
            return;
        }

        $this->addSql(<<<'SQL'
            DELETE FROM work_folder_task
            WHERE JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.legacy_source')) = 'work_folder_work'
        SQL);

        if ($schema->hasTable('library_item')) {
            $this->addSql(<<<'SQL'
                DELETE FROM library_item
                WHERE external_id LIKE 'work-folder-task:%:document'
                  AND JSON_UNQUOTE(JSON_EXTRACT(meta, '$.legacy_source')) = 'work_folder_work'
            SQL);
        }
    }
}
