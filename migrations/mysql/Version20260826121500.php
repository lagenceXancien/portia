<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260826121500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Inline Canvas: artifact_kind on library_item';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE library_item ADD artifact_kind VARCHAR(24) DEFAULT NULL
        SQL);

        // Everything written before this column existed was shown in the
        // panel, and must keep being shown there.
        $this->addSql(<<<'SQL'
            UPDATE library_item SET artifact_kind = 'document' WHERE artifact_identifier IS NOT NULL
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE library_item DROP artifact_kind
        SQL);
    }
}
