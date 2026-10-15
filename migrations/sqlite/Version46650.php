<?php
declare(strict_types=1);
namespace Migrations\Sqlite;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version46650 extends AbstractMigration
{
    public function getDescription(): string { return 'Record when a source was indexed, so one left without a vector can say so.'; }
    public function isTransactional(): bool { return false; }
    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('data_unit') || $schema->getTable('data_unit')->hasColumn('indexed_at')) {
            return;
        }

        $this->addSql('ALTER TABLE data_unit ADD COLUMN indexed_at DATETIME DEFAULT NULL');
        // Jusqu'ici l'ingestion refusait de créer une source dont l'indexation
        // avait échoué : toute ligne déjà présente a donc vu cette étape
        // aboutir. C'est ce que la reprise écrit, rien de plus.
        $this->addSql('UPDATE data_unit SET indexed_at = created_at WHERE indexed_at IS NULL');
    }
    public function down(Schema $schema): void
    {
        if ($schema->hasTable('data_unit') && $schema->getTable('data_unit')->hasColumn('indexed_at')) {
            $this->addSql('ALTER TABLE data_unit DROP COLUMN indexed_at');
        }
    }
}
