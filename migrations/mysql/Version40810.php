<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version40810 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Align editor document nullable STI columns with Doctrine mapping';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('library_item')) {
            return;
        }

        $table = $schema->getTable('library_item');

        if ($table->hasColumn('editor_version')) {
            $this->addSql('ALTER TABLE library_item CHANGE editor_version editor_version INT DEFAULT 0');
        }

        if ($table->hasColumn('editor_review_version')) {
            $this->addSql('ALTER TABLE library_item CHANGE editor_review_version editor_review_version INT DEFAULT 0');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('library_item')) {
            return;
        }

        $table = $schema->getTable('library_item');

        if ($table->hasColumn('editor_version')) {
            $this->addSql('UPDATE library_item SET editor_version = 0 WHERE editor_version IS NULL');
            $this->addSql('ALTER TABLE library_item CHANGE editor_version editor_version INT DEFAULT 0 NOT NULL');
        }

        if ($table->hasColumn('editor_review_version')) {
            $this->addSql('UPDATE library_item SET editor_review_version = 0 WHERE editor_review_version IS NULL');
            $this->addSql('ALTER TABLE library_item CHANGE editor_review_version editor_review_version INT DEFAULT 0 NOT NULL');
        }
    }
}
