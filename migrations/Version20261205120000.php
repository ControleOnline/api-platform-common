<?php

declare(strict_types=1);

namespace DoctrineMigrations\Common;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Configs are grouped by the new config.context column instead of a configKey prefix
 * (app-community#1800). The column is nullable: rows that are not backfilled here keep being
 * found through the legacy prefix fallback in ConfigRepository.
 */
final class Version20261205120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add config.context and backfill it from the legacy configKey prefixes';
    }

    public function up(Schema $schema): void
    {
        $hasContext = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'config' AND COLUMN_NAME = 'context'"
        );
        if (!$hasContext) {
            $this->addSql('ALTER TABLE config ADD context VARCHAR(100) DEFAULT NULL AFTER config_key');
        }

        $hasIndex = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'config' AND INDEX_NAME = 'config_people_context'"
        );
        if (!$hasIndex) {
            $this->addSql('CREATE INDEX config_people_context ON config (people_id, context)');
        }

        // Fixed contexts that were read by prefix (most specific first).
        foreach (['itau-shopline', 'mautic', 'provider'] as $context) {
            $this->addSql(
                "UPDATE config SET context = '" . $context . "' WHERE context IS NULL AND config_key LIKE '" . $context . "-%'"
            );
        }

        // Signature provider credentials are read by the provider name configured in
        // provider-signature (e.g. "clicksign-token" => context "clicksign").
        $this->addSql("
            UPDATE config c
            JOIN config p
              ON p.people_id = c.people_id
             AND p.config_key = 'provider-signature'
             AND TRIM(BOTH '\"' FROM p.config_value) <> ''
            SET c.context = LOWER(TRIM(BOTH '\"' FROM p.config_value))
            WHERE c.context IS NULL
              AND c.config_key LIKE CONCAT(LOWER(TRIM(BOTH '\"' FROM p.config_value)), '-%')
        ");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX config_people_context ON config');
        $this->addSql('ALTER TABLE config DROP COLUMN context');
    }
}
