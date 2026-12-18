<?php

namespace ControleOnline\Service;

use Cron\CronExpression;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

class MaintenanceRoutineService
{
    public const ROUTINES_CONFIG_KEY = 'maintenance-routines';
    public const ROUTINE_CLEANUP_LOGS = 'cleanup_logs';
    public const ROUTINE_CLEANUP_EPHEMERAL_INTEGRATIONS = 'cleanup_ephemeral_integrations';
    public const ROUTINE_OPEN_OVERDUE_OPPORTUNITIES = 'open_overdue_opportunities';
    public const DEFAULT_EPHEMERAL_CLEANUP_CRON = '23 * * * *';
    public const ROUTINE_CLEANUP_OLD_TABLES = 'cleanup_old_tables';
    public const DEFAULT_OLD_TABLES_CLEANUP_CRON = '47 4 * * *';
    /** AI resumes human-pending requests (api-platform-mcp#214): checked every minute. */
    public const ROUTINE_TICKET_AI_RESUME = 'ticket_ai_resume';
    public const DEFAULT_TICKET_AI_RESUME_CRON = '* * * * *';

    public function __construct(
        private ConfigService $configService,
        private PeopleRoleService $peopleRoleService,
        private LogCleanupService $logCleanupService,
        private ?IntegrationService $integrationService = null,
        private ?OverdueOpportunityMaintenanceService $overdueOpportunityMaintenanceService = null,
        /** @var iterable<MaintenanceRoutineInterface> routines of other packages (app-community#1818) */
        #[AutowireIterator(MaintenanceRoutineInterface::TAG)]
        private iterable $extraRoutines = [],
        private ?OldTableCleanupService $oldTableCleanupService = null,
    ) {}

    /** @return array<string, MaintenanceRoutineInterface> */
    private function extraRoutines(): array
    {
        $routines = [];
        foreach ($this->extraRoutines as $routine) {
            if ($routine instanceof MaintenanceRoutineInterface && trim($routine->key()) !== '') {
                $routines[$routine->key()] = $routine;
            }
        }

        return $routines;
    }

    public function getRoutineDefinitions(): array
    {
        return [
            self::ROUTINE_CLEANUP_LOGS => [
                'key' => self::ROUTINE_CLEANUP_LOGS,
                'title' => 'Limpeza de logs',
                'description' => 'Remove logs expirados conforme a politica configurada.',
            ],
            self::ROUTINE_CLEANUP_EPHEMERAL_INTEGRATIONS => [
                'key' => self::ROUTINE_CLEANUP_EPHEMERAL_INTEGRATIONS,
                'title' => 'Limpeza de integracoes efemeras',
                'description' => 'Remove Websocket e PushNotification abertos ha mais de 24 horas.',
            ],
            self::ROUTINE_OPEN_OVERDUE_OPPORTUNITIES => [
                'key' => self::ROUTINE_OPEN_OVERDUE_OPPORTUNITIES,
                'title' => 'Oportunidades vencidas para aberto',
                'description' => 'Move oportunidades de CRM de pendente para aberto quando a data de retorno ja passou.',
            ],
            self::ROUTINE_CLEANUP_OLD_TABLES => [
                'key' => self::ROUTINE_CLEANUP_OLD_TABLES,
                'title' => 'Limpeza de tabelas antigas de conversao',
                'description' => 'Apaga tabelas <tabela>_old_<data> com mais de 7 dias que ja tem backup em var/backups.',
            ],
        ] + array_map(
            static fn (MaintenanceRoutineInterface $r): array => ['key' => $r->key(), 'title' => $r->title(), 'description' => $r->description()],
            $this->extraRoutines(),
        );
    }

    public function getConfiguredRoutines(): array
    {
        try {
            $mainCompany = $this->peopleRoleService->getMainCompany();
        } catch (\Throwable) {
            return $this->normalizeConfiguredRoutines([]);
        }

        return $this->normalizeConfiguredRoutines(
            $this->configService->getConfig(
                $mainCompany,
                self::ROUTINES_CONFIG_KEY,
                true
            )
        );
    }

    public function normalizeConfiguredRoutines(mixed $value): array
    {
        $configured = is_array($value) ? $value : [];
        $normalized = [];

        foreach ($this->getRoutineDefinitions() as $routineKey => $definition) {
            $configuredRoutine = is_array($configured[$routineKey] ?? null)
                ? $configured[$routineKey]
                : [];

            $cronExpression = trim((string) ($configuredRoutine['cronExpression'] ?? ''));

            // Ephemeral queues (Websocket, PushNotification) have no other expiry: rows for devices that never
            // reconnect stay open forever. Without any configuration the cleanup runs hourly
            // (api-platform-integration#212); a tenant can still disable it explicitly.
            if ($routineKey === self::ROUTINE_CLEANUP_EPHEMERAL_INTEGRATIONS && $configuredRoutine === []) {
                $configuredRoutine = ['enabled' => true];
                $cronExpression = self::DEFAULT_EPHEMERAL_CLEANUP_CRON;
            }
            // Tables kept by a conversion (integration:table:utf8mb4) must go away on their own (api-platform-common#155).
            // A customer waiting on a person must not wait for someone to enable the sweep
            // (api-platform-mcp#214); a tenant can still disable it explicitly.
            if ($routineKey === self::ROUTINE_TICKET_AI_RESUME && $configuredRoutine === []) {
                $configuredRoutine = ['enabled' => true];
                $cronExpression = self::DEFAULT_TICKET_AI_RESUME_CRON;
            }
            if ($routineKey === self::ROUTINE_CLEANUP_OLD_TABLES && $configuredRoutine === []) {
                $configuredRoutine = ['enabled' => true];
                $cronExpression = self::DEFAULT_OLD_TABLES_CLEANUP_CRON;
            }

            $normalized[$routineKey] = [
                'key' => $routineKey,
                'title' => $definition['title'],
                'description' => $definition['description'],
                'enabled' => array_key_exists('enabled', $configuredRoutine)
                    ? (bool) $configuredRoutine['enabled']
                    : false,
                'cronExpression' => $cronExpression,
                'isValid' => $this->isValidCronExpression($cronExpression),
            ];
        }

        return $normalized;
    }

    public function getDueRoutines(?\DateTimeImmutable $now = null): array
    {
        $referenceTime = $now ?? new \DateTimeImmutable('now');

        return array_values(array_filter(
            $this->getConfiguredRoutines(),
            fn(array $routine): bool => $this->isRoutineDue($routine, $referenceTime)
        ));
    }

    public function runRoutine(string $routineKey): array
    {
        // Order events saved by a routine reach the devices grouped, once per routine (api-platform-common#135).
        return RealtimeBatch::run(fn (): array => $this->runRoutineNow($routineKey));
    }

    private function runRoutineNow(string $routineKey): array
    {
        return match ($routineKey) {
            self::ROUTINE_CLEANUP_LOGS => [
                'key' => $routineKey,
                'status' => 'success',
                'summary' => $this->logCleanupService->cleanup(),
            ],
            self::ROUTINE_CLEANUP_EPHEMERAL_INTEGRATIONS => [
                'key' => $routineKey,
                'status' => $this->integrationService instanceof IntegrationService ? 'success' : 'ignored',
                'summary' => $this->integrationService instanceof IntegrationService
                    ? $this->integrationService->cleanupExpiredEphemeralIntegrations()
                    : ['message' => 'IntegrationService indisponivel.'],
            ],
            self::ROUTINE_OPEN_OVERDUE_OPPORTUNITIES => [
                'key' => $routineKey,
                'status' => $this->overdueOpportunityMaintenanceService instanceof OverdueOpportunityMaintenanceService
                    ? 'success'
                    : 'ignored',
                'summary' => $this->overdueOpportunityMaintenanceService instanceof OverdueOpportunityMaintenanceService
                    ? $this->overdueOpportunityMaintenanceService->openPendingOpportunities()
                    : ['message' => 'OverdueOpportunityMaintenanceService indisponivel.'],
            ],
            self::ROUTINE_CLEANUP_OLD_TABLES => [
                'key' => $routineKey,
                'status' => $this->oldTableCleanupService instanceof OldTableCleanupService ? 'success' : 'ignored',
                'summary' => $this->oldTableCleanupService instanceof OldTableCleanupService
                    ? $this->oldTableCleanupService->cleanup()
                    : ['message' => 'OldTableCleanupService indisponivel.'],
            ],
            default => isset($this->extraRoutines()[$routineKey]) ? $this->runExtra($this->extraRoutines()[$routineKey]) : [
                'key' => $routineKey,
                'status' => 'ignored',
                'summary' => ['message' => 'Rotina sem executor registrado.'],
            ],
        };
    }

    /** A failing routine of another package never stops the maintenance cycle. */
    private function runExtra(MaintenanceRoutineInterface $routine): array
    {
        try {
            return ['key' => $routine->key(), 'status' => 'success', 'summary' => $routine->run()];
        } catch (\Throwable $e) {
            return ['key' => $routine->key(), 'status' => 'error', 'summary' => ['message' => $e->getMessage()]];
        }
    }

    public function isRoutineDue(array $routine, \DateTimeImmutable $now): bool
    {
        if (!($routine['enabled'] ?? false)) {
            return false;
        }

        $cronExpression = trim((string) ($routine['cronExpression'] ?? ''));
        if (!$this->isValidCronExpression($cronExpression)) {
            return false;
        }

        try {
            return CronExpression::factory($cronExpression)->isDue($now);
        } catch (\Throwable) {
            return false;
        }
    }

    public function isValidCronExpression(?string $cronExpression): bool
    {
        $expression = trim((string) $cronExpression);
        if ($expression === '') {
            return false;
        }

        try {
            CronExpression::factory($expression);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
