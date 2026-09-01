<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version31300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add blog cover uploads and content format foundations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE publication_post
                ADD cover_image_path TEXT DEFAULT NULL AFTER cover_image_url,
                ADD body_json LONGTEXT DEFAULT NULL AFTER body_markdown,
                ADD content_format VARCHAR(32) DEFAULT 'markdown' NOT NULL AFTER body_text
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE publication_post
                DROP COLUMN cover_image_path,
                DROP COLUMN body_json,
                DROP COLUMN content_format
        SQL);
    }
}
