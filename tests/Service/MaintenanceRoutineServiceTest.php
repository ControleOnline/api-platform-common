<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\LogCleanupService;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\MaintenanceRoutineInterface;
use ControleOnline\Service\MaintenanceRoutineService;
use ControleOnline\Service\PeopleRoleService;
use PHPUnit\Framework\TestCase;

class MaintenanceRoutineServiceTest extends TestCase
{
    public function testNormalizesConfiguredRoutinesAndChecksValidity(): void
    {
        $service = new MaintenanceRoutineService(
            $this->createMock(ConfigService::class),
            $this->createMock(PeopleRoleService::class),
            $this->createMock(LogCleanupService::class),
            $this->createMock(IntegrationService::class),
            null,
        );

        $normalized = $service->normalizeConfiguredRoutines([
            MaintenanceRoutineService::ROUTINE_CLEANUP_LOGS => [
                'enabled' => false,
                'cronExpression' => 'invalid cron',
            ],
        ]);

        self::assertFalse(
            $normalized[MaintenanceRoutineService::ROUTINE_CLEANUP_LOGS]['enabled']
        );
        self::assertSame(
            'invalid cron',
            $normalized[MaintenanceRoutineService::ROUTINE_CLEANUP_LOGS]['cronExpression']
        );
        self::assertFalse(
            $normalized[MaintenanceRoutineService::ROUTINE_CLEANUP_LOGS]['isValid']
        );
    }

    public function testReturnsDueRoutineForCurrentMinute(): void
    {
        $mainCompany = $this->createMock(People::class);

        $configService = $this->createMock(ConfigService::class);
        $configService->method('getConfig')->willReturn([
            MaintenanceRoutineService::ROUTINE_CLEANUP_LOGS => [
                'enabled' => true,
                'cronExpression' => '* * * * *',
            ],
            MaintenanceRoutineService::ROUTINE_CLEANUP_EPHEMERAL_INTEGRATIONS => [
                'enabled' => true,
                'cronExpression' => '* * * * *',
            ],
        ]);

        $peopleRoleService = $this->createMock(PeopleRoleService::class);
        $peopleRoleService->method('getMainCompany')->willReturn($mainCompany);

        $service = new MaintenanceRoutineService(
            $configService,
            $peopleRoleService,
            $this->createMock(LogCleanupService::class),
            $this->createMock(IntegrationService::class),
            null,
        );

        $dueRoutines = $service->getDueRoutines(
            new \DateTimeImmutable('2026-04-25 12:00:00')
        );

        self::assertCount(2, $dueRoutines);
        self::assertSame(
            MaintenanceRoutineService::ROUTINE_CLEANUP_LOGS,
            $dueRoutines[0]['key']
        );
        self::assertSame(
            MaintenanceRoutineService::ROUTINE_CLEANUP_EPHEMERAL_INTEGRATIONS,
            $dueRoutines[1]['key']
        );
    }

    public function testRunsCleanupLogsRoutine(): void
    {
        $cleanupService = $this->createMock(LogCleanupService::class);
        $cleanupService->expects(self::once())
            ->method('cleanup')
            ->willReturn(['deletedTotal' => 3]);

        $service = new MaintenanceRoutineService(
            $this->createMock(ConfigService::class),
            $this->createMock(PeopleRoleService::class),
            $cleanupService,
            $this->createMock(IntegrationService::class),
            null,
        );

        $result = $service->runRoutine(
            MaintenanceRoutineService::ROUTINE_CLEANUP_LOGS
        );

        self::assertSame('success', $result['status']);
        self::assertSame(3, $result['summary']['deletedTotal']);
    }

    public function testRunsEphemeralIntegrationCleanupRoutine(): void
    {
        $integrationService = $this->createMock(IntegrationService::class);
        $integrationService
            ->expects(self::once())
            ->method('cleanupExpiredEphemeralIntegrations')
            ->willReturn(['deletedTotal' => 7]);

        $service = new MaintenanceRoutineService(
            $this->createMock(ConfigService::class),
            $this->createMock(PeopleRoleService::class),
            $this->createMock(LogCleanupService::class),
            $integrationService,
            null,
        );

        $result = $service->runRoutine(
            MaintenanceRoutineService::ROUTINE_CLEANUP_EPHEMERAL_INTEGRATIONS
        );

        self::assertSame('success', $result['status']);
        self::assertSame(7, $result['summary']['deletedTotal']);
    }

    public function testRunsOpenOverdueOpportunitiesRoutineWhenServiceAvailable(): void
    {
        $overdueService = $this->createMock(\ControleOnline\Service\OverdueOpportunityMaintenanceService::class);
        $overdueService
            ->expects(self::once())
            ->method('openPendingOpportunities')
            ->willReturn(['updatedTotal' => 4, 'taskIds' => [1, 2, 3, 4]]);

        $service = new MaintenanceRoutineService(
            $this->createMock(ConfigService::class),
            $this->createMock(PeopleRoleService::class),
            $this->createMock(LogCleanupService::class),
            $this->createMock(IntegrationService::class),
            $overdueService,
        );

        $result = $service->runRoutine(
            MaintenanceRoutineService::ROUTINE_OPEN_OVERDUE_OPPORTUNITIES
        );

        self::assertSame('success', $result['status']);
        self::assertSame(4, $result['summary']['updatedTotal']);
    }

    public function testIgnoresOpenOverdueOpportunitiesWhenServiceMissing(): void
    {
        $service = new MaintenanceRoutineService(
            $this->createMock(ConfigService::class),
            $this->createMock(PeopleRoleService::class),
            $this->createMock(LogCleanupService::class),
            $this->createMock(IntegrationService::class),
            null,
        );

        $result = $service->runRoutine(
            MaintenanceRoutineService::ROUTINE_OPEN_OVERDUE_OPPORTUNITIES
        );

        self::assertSame('ignored', $result['status']);
    }

    public function testRoutinesOfOtherPackagesAreListedAndRun(): void
    {
        $routine = new class implements MaintenanceRoutineInterface {
            public function key(): string { return 'ai_handoff_review'; }
            public function title(): string { return 'Revisao semanal da IA'; }
            public function description(): string { return 'Analisa os chamados.'; }
            public function run(): array { return ['issues' => 2]; }
        };
        $failing = new class implements MaintenanceRoutineInterface {
            public function key(): string { return 'broken'; }
            public function title(): string { return 'Quebrada'; }
            public function description(): string { return ''; }
            public function run(): array { throw new \RuntimeException('falhou'); }
        };
        $service = new MaintenanceRoutineService(
            $this->createMock(ConfigService::class),
            $this->createMock(PeopleRoleService::class),
            $this->createMock(LogCleanupService::class),
            null,
            null,
            [$routine, $failing],
        );

        $normalized = $service->normalizeConfiguredRoutines(['ai_handoff_review' => ['enabled' => true, 'cronExpression' => '0 9 * * 1']]);
        self::assertTrue($normalized['ai_handoff_review']['enabled']);
        self::assertSame('Revisao semanal da IA', $normalized['ai_handoff_review']['title']);
        self::assertSame(['key' => 'ai_handoff_review', 'status' => 'success', 'summary' => ['issues' => 2]], $service->runRoutine('ai_handoff_review'));
        self::assertSame('error', $service->runRoutine('broken')['status']);
        self::assertSame('ignored', $service->runRoutine('unknown')['status']);
    }

    public function testEphemeralCleanupIsOnByDefaultButCanBeDisabled(): void
    {
        $service = new MaintenanceRoutineService(
            $this->createMock(ConfigService::class),
            $this->createMock(PeopleRoleService::class),
            $this->createMock(LogCleanupService::class),
            null,
            null,
        );

        $default = $service->normalizeConfiguredRoutines([]);
        self::assertTrue($default[MaintenanceRoutineService::ROUTINE_CLEANUP_EPHEMERAL_INTEGRATIONS]['enabled']);
        self::assertSame(MaintenanceRoutineService::DEFAULT_EPHEMERAL_CLEANUP_CRON, $default[MaintenanceRoutineService::ROUTINE_CLEANUP_EPHEMERAL_INTEGRATIONS]['cronExpression']);
        self::assertFalse($default[MaintenanceRoutineService::ROUTINE_CLEANUP_LOGS]['enabled']);

        $disabled = $service->normalizeConfiguredRoutines([
            MaintenanceRoutineService::ROUTINE_CLEANUP_EPHEMERAL_INTEGRATIONS => ['enabled' => false, 'cronExpression' => '0 3 * * *'],
        ]);
        self::assertFalse($disabled[MaintenanceRoutineService::ROUTINE_CLEANUP_EPHEMERAL_INTEGRATIONS]['enabled']);
    }

    public function testTicketAiResumeIsOnByDefaultEveryMinuteButCanBeDisabled(): void
    {
        $routine = new class implements MaintenanceRoutineInterface {
            public function key(): string { return MaintenanceRoutineService::ROUTINE_TICKET_AI_RESUME; }
            public function title(): string { return 'IA reassume chamado pendente com humano'; }
            public function description(): string { return ''; }
            public function run(): array { return ['resumed' => []]; }
        };
        $service = new MaintenanceRoutineService(
            $this->createMock(ConfigService::class),
            $this->createMock(PeopleRoleService::class),
            $this->createMock(LogCleanupService::class),
            null,
            null,
            [$routine],
        );

        $default = $service->normalizeConfiguredRoutines([]);
        self::assertTrue($default[MaintenanceRoutineService::ROUTINE_TICKET_AI_RESUME]['enabled']);
        self::assertSame('* * * * *', $default[MaintenanceRoutineService::ROUTINE_TICKET_AI_RESUME]['cronExpression']);

        $disabled = $service->normalizeConfiguredRoutines([
            MaintenanceRoutineService::ROUTINE_TICKET_AI_RESUME => ['enabled' => false, 'cronExpression' => '* * * * *'],
        ]);
        self::assertFalse($disabled[MaintenanceRoutineService::ROUTINE_TICKET_AI_RESUME]['enabled']);
    }
}
