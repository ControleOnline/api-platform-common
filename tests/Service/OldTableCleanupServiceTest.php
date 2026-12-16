<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\MaintenanceRoutineService;
use ControleOnline\Service\LogCleanupService;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\OldTableCleanupService;
use ControleOnline\Service\PeopleRoleService;
use PHPUnit\Framework\TestCase;

final class OldTableCleanupServiceTest extends TestCase
{
    public function testDropsOnlyOldTablesPastSevenDaysWithBackup(): void
    {
        $now = new \DateTimeImmutable('2026-12-23 04:47:00');
        $yes = static fn (): bool => true;
        $no = static fn (): bool => false;

        self::assertSame('drop', OldTableCleanupService::decide('integration_old_20261216', $now, $yes));
        self::assertSame('drop', OldTableCleanupService::decide('integration_old_20261216045114', $now, $yes));
        self::assertSame('sem backup', OldTableCleanupService::decide('integration_old_20261216', $now, $no));
        self::assertSame('menos de 7 dias', OldTableCleanupService::decide('integration_old_20261217', $now, $yes));
        self::assertNull(OldTableCleanupService::decide('integration', $now, $yes));
        self::assertNull(OldTableCleanupService::decide('people_old_style', $now, $yes));
        self::assertNull(OldTableCleanupService::decide('integration_old_20261340', $now, $yes));
    }

    public function testBackupLookupUsesTableAndDate(): void
    {
        $seen = [];
        OldTableCleanupService::decide('integration_old_20261216', new \DateTimeImmutable('2027-01-01'), function (string $base, string $date) use (&$seen): bool {
            $seen = [$base, $date];

            return true;
        });
        self::assertSame(['integration', '20261216'], $seen);
    }

    public function testRoutineIsOnByDefault(): void
    {
        $service = new MaintenanceRoutineService(
            $this->createMock(ConfigService::class),
            $this->createMock(PeopleRoleService::class),
            $this->createMock(LogCleanupService::class),
        );

        $routine = $service->normalizeConfiguredRoutines([])[MaintenanceRoutineService::ROUTINE_CLEANUP_OLD_TABLES];
        self::assertTrue($routine['enabled']);
        self::assertSame(MaintenanceRoutineService::DEFAULT_OLD_TABLES_CLEANUP_CRON, $routine['cronExpression']);
        self::assertSame('ignored', $service->runRoutine(MaintenanceRoutineService::ROUTINE_CLEANUP_OLD_TABLES)['status']);
    }
}
