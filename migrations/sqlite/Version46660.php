<?php
declare(strict_types=1);
namespace Migrations\Sqlite;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version46660 extends AbstractMigration
{
    public function getDescription(): string { return 'Drop the agent mode of assistants: the Agent is now a capability of the chat.'; }
    public function isTransactional(): bool { return false; }
    public function up(Schema $schema): void
    {
        if ($schema->hasTable('assistant') && $schema->getTable('assistant')->hasColumn('agent')) {
            $this->addSql('ALTER TABLE assistant DROP COLUMN agent');
        }
    }
    public function down(Schema $schema): void
    {
    }
}
