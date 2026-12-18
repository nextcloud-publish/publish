<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Creates collective, identified by nextcloud_instance_id and collective_id, and links every static_site to one.
 * The new static_site columns have no default, so this fails while static_site holds entries:
 * an existing site has no collective to link to, and has to be removed first.
 */
final class Version20261208120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create collective and link static_site to it';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE collective (
              nextcloud_instance_id VARCHAR(64) NOT NULL,
              collective_id VARCHAR(255) NOT NULL,
              PRIMARY KEY (nextcloud_instance_id, collective_id)
            )
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE static_site
              ADD nextcloud_instance_id VARCHAR(64) NOT NULL,
              ADD collective_id VARCHAR(255) NOT NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE static_site
              ADD CONSTRAINT fk_static_site_collective FOREIGN KEY (nextcloud_instance_id, collective_id)
              REFERENCES collective (nextcloud_instance_id, collective_id)
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_static_site_collective ON static_site (nextcloud_instance_id, collective_id)
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE static_site DROP CONSTRAINT fk_static_site_collective');
        $this->addSql('DROP INDEX idx_static_site_collective');
        $this->addSql('ALTER TABLE static_site DROP nextcloud_instance_id, DROP collective_id');
        $this->addSql('DROP TABLE collective');
    }
}
