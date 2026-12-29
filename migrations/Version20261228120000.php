<?php

declare(strict_types=1);

namespace DoctrineMigrations\Common;

use ControleOnline\Migration\TenantAwareMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261228120000 extends TenantAwareMigration
{
    public function getDescription(): string
    {
        return 'Add claimed_at and claimed_by to spool (atomic print reservation, api-platform-common#200).';
    }

    public function up(Schema $schema): void
    {
        if (!$this->columnExists('spool', 'claimed_at')) {
            $this->addSql('ALTER TABLE `spool` ADD `claimed_at` DATETIME DEFAULT NULL');
        }
        if (!$this->columnExists('spool', 'claimed_by')) {
            $this->addSql('ALTER TABLE `spool` ADD `claimed_by` VARCHAR(64) DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Dropping the claim columns is not needed.');
    }

    private function columnExists(string $tableName, string $columnName): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            [$tableName, $columnName]
        );
    }
}
