<?php

namespace ControleOnline\Tests\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Common\Version20261219120000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../../migrations/Version20261219120000.php';

class RemoveScreenThemeKeysMigrationTest extends TestCase
{
    public function testUpRewritesOnlyThemesWithScreenKeysAndKeepsGlobalTokens(): void
    {
        $legacy = [
            'cardBackground-light' => '#ffffff',
            'showLeftMenu' => 'false',
            'homeModulesLayout' => 'buttons',
            'screen_4d414e41474552__summaryCardDangerText-light' => '#aa0000',
            'q-screen_abc__cardBackground-dark' => '#000000',
        ];
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->expects(self::once())->method('fetchAllAssociative')->willReturn([
            ['id' => 7, 'colors' => json_encode($legacy)],
            // A LIKE false positive (a value mentioning "screen_") must not be rewritten.
            ['id' => 8, 'colors' => json_encode(['note' => 'x "screen_y'])],
        ]);

        $migration = new Version20261219120000($connection, new NullLogger());
        $migration->up(new Schema());
        $sql = $migration->getSql();

        self::assertCount(1, $sql);
        $params = $sql[0]->getParameters();
        self::assertSame(7, $params['id']);
        self::assertSame(
            ['cardBackground-light' => '#ffffff', 'showLeftMenu' => 'false', 'homeModulesLayout' => 'buttons'],
            json_decode($params['colors'], true)
        );
    }

    public function testDownIsIrreversible(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../migrations/Version20261219120000.php');
        self::assertStringContainsString('throwIrreversibleMigrationException', $source);
    }
}
