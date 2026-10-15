<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version46600 extends AbstractMigration
{
    public function getDescription(): string { return 'Add durable agent missions, operations, outbox and local events.'; }
    public function up(Schema $schema): void { AgentWorkSchema::addTo($schema); }
    public function down(Schema $schema): void
    {
        if ($schema->hasTable('library_item')) {
            $table = $schema->getTable('library_item');
            $table->removeForeignKey('fk_library_document_file');
            $table->dropIndex('idx_library_document_file');
            $table->dropColumn('document_file_id');
        }
        if ($schema->hasTable('agent_work_dependency')) { $schema->dropTable('agent_work_dependency'); }
        $schema->dropTable('agent_work_event');
        $schema->dropTable('agent_work_record');
    }
}
