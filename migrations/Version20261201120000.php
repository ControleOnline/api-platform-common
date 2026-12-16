<?php

declare(strict_types=1);

namespace DoctrineMigrations\Common;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Connections no longer have a type: one number/mailbox serves every attendance context and the
 * customer picks the context in a menu (company config conversation-contexts, app-community#1764).
 * The context of each connection becomes the company's enabled contexts.
 */
final class Version20261201120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop connections.type (attendance contexts are a company config now)';
    }

    public function up(Schema $schema): void
    {
        $hasType = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'connections' AND COLUMN_NAME = 'type'"
        );
        if (!$hasType) {
            $this->addSql('SELECT 1');
            return;
        }

        // Companies that used both kinds of connection get both contexts enabled.
        $this->addSql("
            INSERT INTO config (people_id, config_key, visibility, config_value, module_id)
            SELECT c.people_id, 'conversation-contexts', 'private',
                   CONCAT('[', GROUP_CONCAT(DISTINCT CONCAT('\"', c.type, '\"') ORDER BY FIELD(c.type, 'support', 'relationship')), ']'),
                   (SELECT m.id FROM module m ORDER BY m.id LIMIT 1)
            FROM connections c
            LEFT JOIN config cfg ON cfg.people_id = c.people_id AND cfg.config_key = 'conversation-contexts'
            WHERE c.type IN ('support', 'relationship') AND cfg.id IS NULL
            GROUP BY c.people_id
        ");
        $this->addSql('ALTER TABLE connections DROP COLUMN type');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE connections ADD type VARCHAR(50) DEFAULT NULL AFTER name');
    }
}
