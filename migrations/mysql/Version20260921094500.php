<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Withdraw items the community feed never carried.
 *
 * Community sharing shipped offering itself on every tool, but the feed lists
 * image and video generations only. Anything else that was shared went nowhere
 * and yet had its visibility forced to PUBLIC (2), which is what makes an item
 * readable outside its workspace -- so a shared conversation or speech was
 * reachable by anyone signed in, for no benefit to anybody.
 *
 * Those items go back to PRIVATE (0): sharing is the only thing that made them
 * public, so undoing it is the whole of the repair. Images and videos are left
 * exactly as they are.
 */
final class Version20260921094500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Unshare community items the feed does not list';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE library_item
            SET visibility = 0, is_community = 0, community_shared_at = NULL
            WHERE is_community = 1 AND discr NOT IN ('image', 'video')
        SQL);
    }

    public function down(Schema $schema): void
    {
        // Nothing to undo: which items these were, and what their visibility
        // had been before they were shared, is not recorded anywhere.
    }
}
