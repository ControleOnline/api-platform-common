<?php

declare(strict_types=1);

namespace DoctrineMigrations\Common;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The log table kept utf8mb3 columns (type/action/class/object) although its default charset is
 * utf8mb4. Since the connection runs SET NAMES utf8mb4 (api-platform-integration#391), any 4-byte
 * character (emoji) logged in log.object fails with "1366 Incorrect string value" and aborts the
 * request - e.g. the WhatsApp Cloud webhook returned 500 for every message with emoji
 * (app-community#2128). Converting the table is idempotent: it only runs while a text column is
 * still not utf8mb4.
 */
final class Version20261227120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Convert the log table text columns to utf8mb4 so emoji can be logged';
    }

    public function up(Schema $schema): void
    {
        $legacyColumns = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'log'
               AND CHARACTER_SET_NAME IS NOT NULL
               AND CHARACTER_SET_NAME <> 'utf8mb4'"
        );

        if ($legacyColumns > 0) {
            $this->addSql('ALTER TABLE log CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        }
    }

    public function down(Schema $schema): void
    {
        // Converting back to utf8mb3 would corrupt rows that already hold 4-byte characters.
    }
}
