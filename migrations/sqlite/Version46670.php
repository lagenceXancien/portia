<?php
declare(strict_types=1);
namespace Migrations\Sqlite;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version46670 extends AbstractMigration
{
    public function getDescription(): string { return 'Mark the text answers of Agent work so the Library lists only their deliverables.'; }
    public function up(Schema $schema): void
    {
        // Une réponse texte d'Agent n'a pas de fichier ; un livrable déposé en a un.
        $this->addSql(<<<'SQL'
UPDATE library_item SET meta = json_set(meta, '$.agent_answer', json('true'))
WHERE discr = 'document' AND document_file_id IS NULL AND meta LIKE '%"agent_mission_id"%'
SQL);
    }
    public function down(Schema $schema): void
    {
    }
}
