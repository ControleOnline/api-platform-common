<?php

declare(strict_types=1);

namespace DoctrineMigrations\Common;

use ControleOnline\Library\Theme\ScreenThemeKeys;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Removes legacy per-screen color overrides ("screen_*" / "q-screen_*") from theme.colors
 * (app-community#1460). Theme colors are global tokens only; the entity setter also drops these
 * keys on every write, so this migration only has to clean what is already stored.
 * The removed keys are not restorable, so the migration is irreversible.
 */
final class Version20261219120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove legacy per-screen color keys (screen_*, q-screen_*) from theme.colors';
    }

    public function up(Schema $schema): void
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, colors FROM theme WHERE colors LIKE '%\"screen\\_%' OR colors LIKE '%\"q-screen\\_%'"
        );
        foreach ($rows as $row) {
            $colors = json_decode((string) $row['colors'], true);
            if (!is_array($colors)) {
                continue;
            }
            $removed = ScreenThemeKeys::count($colors);
            if ($removed === 0) {
                continue;
            }
            $clean = ScreenThemeKeys::strip($colors);
            $this->write(sprintf(
                'theme #%d: %d keys / %d bytes -> %d keys / %d bytes (%d screen keys removed)',
                (int) $row['id'],
                count($colors),
                strlen((string) $row['colors']),
                count($clean),
                strlen((string) json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
                $removed
            ));
            $this->addSql(
                'UPDATE theme SET colors = :colors WHERE id = :id',
                [
                    'colors' => json_encode((object) $clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'id' => (int) $row['id'],
                ]
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removed per-screen theme colors cannot be restored.');
    }
}
