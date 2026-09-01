<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version31200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add blog and newsletter publication module';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE publication_site (
                title VARCHAR(255) NOT NULL,
                description TEXT DEFAULT NULL,
                logo_url TEXT DEFAULT NULL,
                sender_name VARCHAR(255) DEFAULT NULL,
                sender_email VARCHAR(255) DEFAULT NULL,
                reply_to_email VARCHAR(255) DEFAULT NULL,
                footer_text TEXT DEFAULT NULL,
                consent_text TEXT DEFAULT NULL,
                double_opt_in TINYINT(1) DEFAULT 1 NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME DEFAULT NULL,
                id BINARY(16) NOT NULL,
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE publication_post (
                site_id BINARY(16) NOT NULL,
                title VARCHAR(255) NOT NULL,
                subtitle VARCHAR(255) DEFAULT NULL,
                slug VARCHAR(255) NOT NULL,
                excerpt TEXT DEFAULT NULL,
                cover_image_url TEXT DEFAULT NULL,
                body_markdown TEXT NOT NULL,
                body_html TEXT NOT NULL,
                body_text TEXT NOT NULL,
                post_type VARCHAR(255) NOT NULL,
                delivery_mode VARCHAR(255) NOT NULL,
                status VARCHAR(255) NOT NULL,
                email_subject VARCHAR(255) DEFAULT NULL,
                email_preheader VARCHAR(255) DEFAULT NULL,
                seo_title VARCHAR(255) DEFAULT NULL,
                seo_description TEXT DEFAULT NULL,
                view_count INT DEFAULT 0 NOT NULL,
                published_at DATETIME DEFAULT NULL,
                scheduled_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME DEFAULT NULL,
                id BINARY(16) NOT NULL,
                UNIQUE INDEX UNIQ_PUBLICATION_POST_SLUG (slug),
                INDEX IDX_PUBLICATION_POST_SITE (site_id),
                INDEX IDX_PUBLICATION_POST_STATUS (status),
                INDEX IDX_PUBLICATION_POST_TYPE (post_type),
                INDEX IDX_PUBLICATION_POST_PUBLISHED (published_at),
                INDEX IDX_PUBLICATION_POST_SCHEDULED (scheduled_at),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql('ALTER TABLE publication_post ADD CONSTRAINT FK_PUBLICATION_POST_SITE FOREIGN KEY (site_id) REFERENCES publication_site (id) ON DELETE CASCADE');

        $this->addSql(<<<'SQL'
            CREATE TABLE publication_subscriber (
                site_id BINARY(16) NOT NULL,
                email VARCHAR(255) NOT NULL,
                status VARCHAR(255) NOT NULL,
                source VARCHAR(255) DEFAULT NULL,
                confirm_token VARCHAR(64) DEFAULT NULL,
                unsubscribe_token VARCHAR(64) NOT NULL,
                subscribed_at DATETIME DEFAULT NULL,
                confirmed_at DATETIME DEFAULT NULL,
                unsubscribed_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME DEFAULT NULL,
                id BINARY(16) NOT NULL,
                UNIQUE INDEX UNIQ_PUBLICATION_SUBSCRIBER_CONFIRM (confirm_token),
                UNIQUE INDEX UNIQ_PUBLICATION_SUBSCRIBER_UNSUB (unsubscribe_token),
                UNIQUE INDEX UNIQ_PUBLICATION_SUBSCRIBER_SITE_EMAIL (site_id, email),
                INDEX IDX_PUBLICATION_SUBSCRIBER_STATUS (status),
                INDEX IDX_PUBLICATION_SUBSCRIBER_CONFIRMED (confirmed_at),
                INDEX IDX_PUBLICATION_SUBSCRIBER_UNSUBSCRIBED (unsubscribed_at),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql('ALTER TABLE publication_subscriber ADD CONSTRAINT FK_PUBLICATION_SUBSCRIBER_SITE FOREIGN KEY (site_id) REFERENCES publication_site (id) ON DELETE CASCADE');

        $this->addSql(<<<'SQL'
            CREATE TABLE publication_send (
                post_id BINARY(16) NOT NULL,
                status VARCHAR(255) NOT NULL,
                recipients_count INT DEFAULT 0 NOT NULL,
                sent_count INT DEFAULT 0 NOT NULL,
                failed_count INT DEFAULT 0 NOT NULL,
                scheduled_at DATETIME DEFAULT NULL,
                started_at DATETIME DEFAULT NULL,
                completed_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME DEFAULT NULL,
                id BINARY(16) NOT NULL,
                INDEX IDX_PUBLICATION_SEND_POST (post_id),
                INDEX IDX_PUBLICATION_SEND_STATUS (status),
                INDEX IDX_PUBLICATION_SEND_SCHEDULED (scheduled_at),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql('ALTER TABLE publication_send ADD CONSTRAINT FK_PUBLICATION_SEND_POST FOREIGN KEY (post_id) REFERENCES publication_post (id) ON DELETE CASCADE');

        $this->addSql(<<<'SQL'
            CREATE TABLE publication_send_recipient (
                send_id BINARY(16) NOT NULL,
                subscriber_id BINARY(16) NOT NULL,
                status VARCHAR(255) NOT NULL,
                error_message TEXT DEFAULT NULL,
                sent_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME DEFAULT NULL,
                id BINARY(16) NOT NULL,
                UNIQUE INDEX UNIQ_PUBLICATION_SEND_RECIPIENT_PAIR (send_id, subscriber_id),
                INDEX IDX_PUBLICATION_SEND_RECIPIENT_STATUS (status),
                INDEX IDX_PUBLICATION_SEND_RECIPIENT_SENT (sent_at),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql('ALTER TABLE publication_send_recipient ADD CONSTRAINT FK_PUBLICATION_SEND_RECIPIENT_SEND FOREIGN KEY (send_id) REFERENCES publication_send (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE publication_send_recipient ADD CONSTRAINT FK_PUBLICATION_SEND_RECIPIENT_SUBSCRIBER FOREIGN KEY (subscriber_id) REFERENCES publication_subscriber (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE publication_send_recipient DROP FOREIGN KEY FK_PUBLICATION_SEND_RECIPIENT_SEND');
        $this->addSql('ALTER TABLE publication_send_recipient DROP FOREIGN KEY FK_PUBLICATION_SEND_RECIPIENT_SUBSCRIBER');
        $this->addSql('DROP TABLE publication_send_recipient');

        $this->addSql('ALTER TABLE publication_send DROP FOREIGN KEY FK_PUBLICATION_SEND_POST');
        $this->addSql('DROP TABLE publication_send');

        $this->addSql('ALTER TABLE publication_subscriber DROP FOREIGN KEY FK_PUBLICATION_SUBSCRIBER_SITE');
        $this->addSql('DROP TABLE publication_subscriber');

        $this->addSql('ALTER TABLE publication_post DROP FOREIGN KEY FK_PUBLICATION_POST_SITE');
        $this->addSql('DROP TABLE publication_post');

        $this->addSql('DROP TABLE publication_site');
    }
}
