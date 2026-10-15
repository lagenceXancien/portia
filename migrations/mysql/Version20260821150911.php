<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260821150911 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Canvas: artifact columns on library_item, the artifact_version table, and message comments';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE artifact_version (version INT NOT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, content LONGTEXT DEFAULT NULL, artifact_id BINARY(16) NOT NULL, INDEX IDX_C03190FBE28B07AC (artifact_id), UNIQUE INDEX UNIQ_C03190FBE28B07ACBF1CD3C3 (artifact_id, version), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE artifact_version ADD CONSTRAINT FK_C03190FBE28B07AC FOREIGN KEY (artifact_id) REFERENCES library_item (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE library_item ADD artifact_identifier VARCHAR(128) DEFAULT NULL, ADD artifact_format VARCHAR(24) DEFAULT NULL, ADD artifact_language VARCHAR(64) DEFAULT NULL, ADD artifact_version INT DEFAULT NULL, ADD conversation_id BINARY(16) DEFAULT NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE library_item ADD CONSTRAINT FK_B9D4EF739AC0396 FOREIGN KEY (conversation_id) REFERENCES library_item (id) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_B9D4EF739AC0396 ON library_item (conversation_id)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE message ADD comments JSON DEFAULT NULL
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE artifact_version DROP FOREIGN KEY FK_C03190FBE28B07AC
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE artifact_version
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE library_item DROP FOREIGN KEY FK_B9D4EF739AC0396
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_B9D4EF739AC0396 ON library_item
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE library_item DROP artifact_identifier, DROP artifact_format, DROP artifact_language, DROP artifact_version, DROP conversation_id
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE message DROP comments
        SQL);
    }
}
