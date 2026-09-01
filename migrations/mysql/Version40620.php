<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version40620 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Align preset data unit join table indexes with ORM metadata';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('preset_data_unit')) {
            return;
        }

        $table = $schema->getTable('preset_data_unit');

        if (
            !$table->hasIndex('idx_9912247840a63bd8')
            && !$table->hasIndex('idx_99122478e93268f8')
        ) {
            return;
        }

        $this->addSql('ALTER TABLE preset_data_unit DROP FOREIGN KEY FK_99122478E93268F8');
        $this->addSql('ALTER TABLE preset_data_unit DROP FOREIGN KEY FK_9912247840A63BD8');
        $this->addSql('DROP INDEX idx_9912247840a63bd8 ON preset_data_unit');
        $this->addSql('CREATE INDEX IDX_A5AF56CC80688E6F ON preset_data_unit (preset_id)');
        $this->addSql('DROP INDEX idx_99122478e93268f8 ON preset_data_unit');
        $this->addSql('CREATE INDEX IDX_A5AF56CC9CB626FC ON preset_data_unit (data_unit_id)');
        $this->addSql(<<<'SQL'
            ALTER TABLE preset_data_unit
                ADD CONSTRAINT FK_99122478E93268F8 FOREIGN KEY (data_unit_id) REFERENCES data_unit (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE preset_data_unit
                ADD CONSTRAINT FK_9912247840A63BD8 FOREIGN KEY (preset_id) REFERENCES preset (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('preset_data_unit')) {
            return;
        }

        $table = $schema->getTable('preset_data_unit');

        if (
            !$table->hasIndex('idx_a5af56cc80688e6f')
            && !$table->hasIndex('idx_a5af56cc9cb626fc')
        ) {
            return;
        }

        $this->addSql('ALTER TABLE preset_data_unit DROP FOREIGN KEY FK_99122478E93268F8');
        $this->addSql('ALTER TABLE preset_data_unit DROP FOREIGN KEY FK_9912247840A63BD8');
        $this->addSql('DROP INDEX IDX_A5AF56CC80688E6F ON preset_data_unit');
        $this->addSql('CREATE INDEX idx_9912247840a63bd8 ON preset_data_unit (preset_id)');
        $this->addSql('DROP INDEX IDX_A5AF56CC9CB626FC ON preset_data_unit');
        $this->addSql('CREATE INDEX idx_99122478e93268f8 ON preset_data_unit (data_unit_id)');
        $this->addSql(<<<'SQL'
            ALTER TABLE preset_data_unit
                ADD CONSTRAINT FK_99122478E93268F8 FOREIGN KEY (data_unit_id) REFERENCES data_unit (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE preset_data_unit
                ADD CONSTRAINT FK_9912247840A63BD8 FOREIGN KEY (preset_id) REFERENCES preset (id) ON DELETE CASCADE
        SQL);
    }
}
