<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\CronJob;
use ControleOnline\Registry\PgCronJobStore;
use ControleOnline\Registry\PgTenancyRegistry;
use Cron\CronExpression;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;

class CronJobService
{
    public function __construct(
        private Connection $connection,
        private DatabaseSwitchService $databaseSwitchService,
    ) {}

    private ?PgCronJobStore $pgCronJobs = null;
    private ?PgTenancyRegistry $pgTenants = null;

    /**
     * With TENANCY_REGISTRY=pgsql the central tables live in Postgres (api-platform-multi-tenancy#61).
     * Older multi-tenancy versions have no PgCronJobStore and keep reading MySQL.
     */
    private function usesPgRegistry(): bool
    {
        if (!class_exists(PgCronJobStore::class) || !PgTenancyRegistry::enabled()) {
            return false;
        }
        $this->pgCronJobs ??= new PgCronJobStore();
        $this->pgTenants ??= new PgTenancyRegistry();

        return true;
    }

    public function getConfiguredJobs(?string $serverHost = null): array
    {
        try {
            $jobs = $this->fetchConfiguredJobs($serverHost);
        } catch (\Throwable) {
            return [];
        }

        return $this->normalizeConfiguredJobs($jobs);
    }

    public function getConfiguredJob(string $jobIdentifier, ?string $serverHost = null): ?array
    {
        $normalizedIdentifier = $this->normalizeJobIdentifier($jobIdentifier);
        $jobs = $this->getConfiguredJobs($serverHost);

        if ($normalizedIdentifier !== '' && array_key_exists($normalizedIdentifier, $jobs)) {
            return $jobs[$normalizedIdentifier];
        }

        foreach ($jobs as $job) {
            if ($this->normalizeJobIdentifier((string) ($job['command'] ?? '')) === $normalizedIdentifier) {
                return $job;
            }
        }

        return null;
    }

    public function getDueJobExecutions(?\DateTimeInterface $now = null, ?string $serverHost = null): array
    {
        $now ??= new \DateTimeImmutable();
        $jobs = $this->getConfiguredJobs($serverHost);
        $executions = [];

        foreach ($jobs as $job) {
            if (!$this->isRunnableNow($job, $now)) {
                continue;
            }

            if (($job['scope'] ?? 'tenant') === 'master') {
                $executions[] = $job + ['domain' => null];
                continue;
            }

            foreach ($this->getTargetTenants($job, $serverHost) as $tenant) {
                $executions[] = $job + [
                    'databaseId' => (int) $tenant['id'],
                    'serverId' => $this->normalizeNullableInt($tenant['server_id'] ?? null),
                    'domain' => trim((string) $tenant['app_host']),
                ];
            }
        }

        return $executions;
    }

    /** Drops the connection so a long-lived scheduler reconnects instead of using one the server closed. */
    public function releaseConnection(): void
    {
        $this->databaseSwitchService->switchBackToOriginalDatabase();
        $this->connection->close();
        if ($this->usesPgRegistry()) {
            $this->pgCronJobs->close();
        }
    }

    public function recordExecution(
        array $job,
        string $status,
        \DateTimeImmutable $startedAt,
        \DateTimeImmutable $finishedAt,
        ?int $exitCode,
        array $summary = []
    ): void {
        $this->databaseSwitchService->switchBackToOriginalDatabase();

        $status = strtolower(trim($status));
        if (!in_array($status, ['started', 'success', 'failure', 'ignored', 'error'], true)) {
            $status = 'failure';
        }

        $jobId = $this->normalizeNullableInt($job['id'] ?? null);
        $message = trim((string) ($summary['message'] ?? ''));
        $output = trim((string) (($summary['output'] ?? '') . "\n" . ($summary['errorOutput'] ?? '')));
        $durationMs = max(0, ((int) $finishedAt->format('Uv')) - ((int) $startedAt->format('Uv')));

        // Tracking is best-effort: the central connection may be read-only, and a failed write must never
        // abort the scheduler (api-platform-common#115).
        try {
            $this->recordExecutionRows($job, $jobId, $status, $startedAt, $finishedAt, $exitCode, $durationMs, $message, $output, $summary);
        } catch (\Throwable) {
        }
    }

    private function recordExecutionRows(
        array $job,
        ?int $jobId,
        string $status,
        \DateTimeImmutable $startedAt,
        \DateTimeImmutable $finishedAt,
        ?int $exitCode,
        int $durationMs,
        string $message,
        string $output,
        array $summary
    ): void {
        // The central database is read-only for the API: the run is tracked in the tenant database
        // (cron_job_tenant_status), which also replaces cron_jobs.last_execution_at (api-platform-common#127).
        $this->recordTenantStatus($job, $jobId, $status, $startedAt, $finishedAt, $exitCode, $durationMs, $message, $output);
    }

    public function cleanupExecutionLogs(int $retentionDays = 30): int
    {
        $this->databaseSwitchService->switchBackToOriginalDatabase();

        // The Postgres registry has no `log` table.
        if ($this->usesPgRegistry() || !$this->tableExists('log')) {
            return 0;
        }

        $retentionDays = max(1, $retentionDays);
        $cutoff = (new \DateTimeImmutable(sprintf('-%d days', $retentionDays)));

        return $this->connection->executeStatement(
            'DELETE FROM `log` WHERE `type` = "cron" AND `created_at` < :cutoff',
            ['cutoff' => $cutoff],
            ['cutoff' => Types::DATETIME_IMMUTABLE]
        );
    }

    public function findCronJobEntity(int $id): ?CronJob
    {
        $this->databaseSwitchService->switchBackToOriginalDatabase();

        if ($this->usesPgRegistry()) {
            $row = $this->pgCronJobs->get($id);

            return $row ? $this->buildCronJobEntity($this->normalizeConfiguredJob($id, $row) ?? []) : null;
        }

        if (!$this->tableExists('cron_jobs')) {
            return null;
        }

        $row = $this->connection->fetchAssociative(
            'SELECT
                `id`,
                `scope`,
                `title`,
                `description`,
                `enabled`,
                `cron_expression` AS `cronExpression`,
                `command`,
                `arguments`,
                `last_execution_at` AS `lastExecutionAt`,
                `last_status` AS `lastStatus`
             FROM `cron_jobs`
             WHERE `id` = :id
             LIMIT 1',
            ['id' => $id],
            ['id' => ParameterType::INTEGER]
        );

        if (!is_array($row) || $row === []) {
            return null;
        }

        return $this->buildCronJobEntity($this->buildNormalizedJob($row) ?? []);
    }

    /**
     * @return CronJob[]
     */
    public function getConfiguredJobEntities(?string $serverHost = null): array
    {
        return array_values(array_filter(array_map(
            fn(array $job): ?CronJob => $this->buildCronJobEntity($job),
            $this->getConfiguredJobs($serverHost)
        )));
    }

    public function saveCronJobEntity(CronJob $cronJob): CronJob
    {
        $this->databaseSwitchService->switchBackToOriginalDatabase();

        if (!$this->usesPgRegistry() && !$this->tableExists('cron_jobs')) {
            throw new \RuntimeException('Central cron_jobs table is not available.');
        }

        $payload = [
            'scope' => $cronJob->getScope(),
            'title' => $cronJob->getTitle(),
            'description' => $cronJob->getDescription(),
            'enabled' => $cronJob->isEnabled() ? 1 : 0,
            'cron_expression' => $cronJob->getCronExpression(),
            'command' => $cronJob->getCommand(),
            'arguments' => json_encode($cronJob->getArguments(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        if ($this->usesPgRegistry()) {
            $payload['enabled'] = $cronJob->isEnabled();
            if ($cronJob->getId() > 0) {
                $this->pgCronJobs->update($cronJob->getId(), $payload);

                return $cronJob;
            }

            return $cronJob->setId($this->pgCronJobs->create($payload));
        }

        $types = [
            'scope' => ParameterType::STRING,
            'title' => ParameterType::STRING,
            'description' => ParameterType::STRING,
            'enabled' => ParameterType::INTEGER,
            'cron_expression' => ParameterType::STRING,
            'command' => ParameterType::STRING,
            'arguments' => ParameterType::STRING,
        ];

        if ($cronJob->getId() > 0) {
            $this->connection->executeStatement(
                'UPDATE `cron_jobs`
                 SET `scope` = :scope,
                     `title` = :title,
                     `description` = :description,
                     `enabled` = :enabled,
                     `cron_expression` = :cron_expression,
                     `command` = :command,
                     `arguments` = :arguments,
                     `updated_at` = NOW()
                 WHERE `id` = :id',
                $payload + ['id' => $cronJob->getId()],
                $types + ['id' => ParameterType::INTEGER]
            );

            return $cronJob;
        }

        $this->connection->executeStatement(
            'INSERT INTO `cron_jobs` (
                `scope`,
                `title`,
                `description`,
                `enabled`,
                `cron_expression`,
                `command`,
                `arguments`
             ) VALUES (
                :scope,
                :title,
                :description,
                :enabled,
                :cron_expression,
                :command,
                :arguments
             )',
            $payload,
            $types
        );
        $cronJob->setId((int) $this->connection->lastInsertId());

        return $cronJob;
    }

    public function deleteCronJobEntity(CronJob $cronJob): void
    {
        $id = $cronJob->getId();
        if ($id <= 0) {
            return;
        }

        $this->databaseSwitchService->switchBackToOriginalDatabase();
        if ($this->usesPgRegistry()) {
            $this->pgCronJobs->delete($id);

            return;
        }

        $this->connection->executeStatement(
            'DELETE FROM `cron_jobs` WHERE `id` = :id',
            ['id' => $id],
            ['id' => ParameterType::INTEGER]
        );
    }

    public function normalizeConfiguredJobs(mixed $value): array
    {
        if ($value instanceof \Traversable) {
            $value = iterator_to_array($value, true);
        }

        if (!is_array($value)) {
            return [];
        }

        $normalized = [];

        foreach ($value as $jobKey => $definition) {
            $job = $this->normalizeConfiguredJob($jobKey, $definition);
            if ($job === null) {
                continue;
            }

            $normalized[$job['key']] = $job;
        }

        return $normalized;
    }

    private function normalizeConfiguredJob(mixed $jobKey, mixed $definition): ?array
    {
        if ($definition instanceof CronJob) {
            $cronExpression = trim((string) $definition->getCronExpression());
            $jobIdentifier = $this->resolveJobIdentifier(
                $definition->getId(),
                $definition->getCommand(),
                ''
            );

            return $this->buildNormalizedJob([
                'id' => $definition->getId(),
                'key' => $jobIdentifier,
                'scope' => $definition->getScope(),
                'title' => $definition->getTitle(),
                'description' => $definition->getDescription(),
                'enabled' => $definition->isEnabled(),
                'cronExpression' => $cronExpression,
                'command' => $definition->getCommand(),
                'arguments' => $definition->getArguments(),
                'lastExecutionAt' => $definition->getLastExecutionAt(),
                'lastStatus' => $definition->getLastStatus(),
            ]);
        }

        if (!is_array($definition)) {
            return null;
        }

        $normalizedKey = $this->resolveJobIdentifier(
            $definition['id'] ?? null,
            (string) ($definition['command'] ?? ''),
            (string) ($definition['key'] ?? $definition['jobKey'] ?? $jobKey)
        );
        if ($normalizedKey === '') {
            return null;
        }

        return $this->buildNormalizedJob([
            'id' => $definition['id'] ?? null,
            'key' => $normalizedKey,
            'scope' => $definition['scope'] ?? 'tenant',
            'title' => $definition['title'] ?? '',
            'description' => $definition['description'] ?? '',
            'enabled' => $definition['enabled'] ?? false,
            'cronExpression' => $definition['cronExpression'] ?? '',
            'command' => $definition['command'] ?? '',
            'arguments' => $definition['arguments'] ?? [],
            'lastExecutionAt' => $definition['lastExecutionAt'] ?? null,
            'lastStatus' => $definition['lastStatus'] ?? null,
        ]);
    }

    private function buildNormalizedJob(array $definition): ?array
    {
        $normalizedKey = $this->normalizeJobIdentifier((string) ($definition['key'] ?? ''));
        if ($normalizedKey === '') {
            return null;
        }

        $cronExpression = trim((string) ($definition['cronExpression'] ?? ''));

        return [
            'id' => isset($definition['id']) ? (int) $definition['id'] : null,
            'key' => $normalizedKey,
            'scope' => $this->normalizeScope($definition['scope'] ?? 'tenant'),
            'title' => trim((string) ($definition['title'] ?? '')),
            'description' => trim((string) ($definition['description'] ?? '')),
            'enabled' => $this->normalizeBoolean($definition['enabled'] ?? false),
            'cronExpression' => $cronExpression,
            'command' => trim((string) ($definition['command'] ?? '')),
            'arguments' => $this->normalizeArguments($definition['arguments'] ?? []),
            'lastExecutionAt' => $definition['lastExecutionAt'] ?? null,
            'lastStatus' => $this->normalizeNullableText($definition['lastStatus'] ?? null),
            'isValid' => $this->isValidCronExpression($cronExpression),
        ];
    }

    private function fetchConfiguredJobs(?string $serverHost = null): array
    {
        $this->databaseSwitchService->switchBackToOriginalDatabase();

        if ($this->usesPgRegistry()) {
            return $this->pgCronJobs->list();
        }

        if (!$this->tableExists('cron_jobs')) {
            return [];
        }

        return $this->connection->executeQuery(
            'SELECT
                `id`,
                `scope`,
                `title`,
                `description`,
                `enabled`,
                `cron_expression` AS `cronExpression`,
                `command`,
                `arguments`,
                `last_execution_at` AS `lastExecutionAt`,
                `last_status` AS `lastStatus`
             FROM `cron_jobs`
             ORDER BY `id` ASC'
        )->fetchAllAssociative();
    }

    private function getTargetTenants(array $job, ?string $serverHost = null): array
    {
        $this->databaseSwitchService->switchBackToOriginalDatabase();

        if ($this->usesPgRegistry()) {
            return $this->onePerDatabase($this->getInstalledPgTenants(trim((string) $serverHost)));
        }

        if (!$this->tableExists('tenancies')) {
            return [];
        }

        $params = [];
        $types = [];
        $where = ['TRIM(COALESCE(`app_host`, "")) <> ""'];
        $serverHost = trim((string) $serverHost);

        if ($this->columnExists('tenancies', 'installation_status')) {
            $where[] = '`installation_status` = "installed"';
        }

        if ($serverHost !== '') {
            $serverId = $this->connection->fetchOne(
                'SELECT `server_id`
                 FROM `tenancies`
                 WHERE `app_host` = :server_host
                   AND `server_id` IS NOT NULL
                 LIMIT 1',
                ['server_host' => $serverHost],
                ['server_host' => ParameterType::STRING]
            );

            $serverId = $this->normalizeNullableInt($serverId);
            if ($serverId === null) {
                return [];
            }

            $where[] = '`server_id` = :server_id';
            $params['server_id'] = $serverId;
            $types['server_id'] = ParameterType::INTEGER;
        }

        $rows = $this->connection->executeQuery(
            sprintf(
                'SELECT `id`, `server_id`, `app_host`
                 FROM `tenancies`
                 WHERE %s
                 ORDER BY `id` ASC',
                implode(' AND ', $where)
            ),
            $params,
            $types
        )->fetchAllAssociative();

        return $this->onePerDatabase($rows);
    }

    private function getInstalledPgTenants(string $serverHost): array
    {
        if ($serverHost === '') {
            return $this->pgTenants->findInstalledTenants();
        }
        $serverId = $this->normalizeNullableInt($this->pgTenants->findTenantByDomain($serverHost)['server_id'] ?? null);

        return $serverId === null ? [] : $this->pgTenants->findInstalledTenants($serverId);
    }

    private function onePerDatabase(array $rows): array
    {
        // tenancies.server_id is the tenant database: several hostnames (aliases) can share it. A job runs
        // once per database, through its first hostname, or the same queue would be consumed concurrently
        // by every alias (api-platform-common#122).
        $perDatabase = [];
        foreach ($rows as $row) {
            $key = $row['server_id'] !== null && $row['server_id'] !== '' ? 'db' . $row['server_id'] : 'host' . $row['id'];
            $perDatabase[$key] ??= $row;
        }

        return array_values($perDatabase);
    }

    /** The tenancy row of a hostname (id, server_id, app_host), or null. */
    public function findTenantByDomain(string $domain): ?array
    {
        $this->databaseSwitchService->switchBackToOriginalDatabase();

        if ($this->usesPgRegistry()) {
            return $this->pgTenants->findTenantByDomain($domain);
        }

        $row = $this->connection->fetchAssociative(
            'SELECT `id`, `server_id`, `app_host` FROM `tenancies` WHERE `app_host` = :domain LIMIT 1',
            ['domain' => trim($domain)],
            ['domain' => ParameterType::STRING]
        );

        return is_array($row) ? $row : null;
    }

    private function isRunnableNow(array $job, \DateTimeInterface $now): bool
    {
        if (!($job['enabled'] ?? false) || !($job['isValid'] ?? false)) {
            return false;
        }

        try {
            return CronExpression::factory((string) ($job['cronExpression'] ?? ''))->isDue($now);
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

    private function resolveJobIdentifier(mixed $id, string $command = '', string $fallback = ''): string
    {
        $normalizedId = filter_var($id, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => 1,
            ],
        ]);

        if (is_int($normalizedId) && $normalizedId > 0) {
            return (string) $normalizedId;
        }

        $normalizedFallback = trim($fallback);
        if ($normalizedFallback !== '') {
            return $normalizedFallback;
        }

        $normalizedCommand = trim($command);
        if ($normalizedCommand !== '') {
            return $normalizedCommand;
        }

        return '';
    }

    private function normalizeJobIdentifier(string $jobIdentifier): string
    {
        return trim($jobIdentifier);
    }

    private function normalizeBoolean(mixed $value, bool $default = false): bool
    {
        if ($value === null) {
            return $default;
        }

        $normalized = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        return $normalized ?? $default;
    }

    private function normalizeArguments(mixed $arguments): array
    {
        if (is_string($arguments) && str_starts_with(trim($arguments), '[')) {
            try {
                $decodedArguments = json_decode($arguments, true, 512, JSON_THROW_ON_ERROR);
                $arguments = is_array($decodedArguments) ? $decodedArguments : $arguments;
            } catch (\Throwable) {
            }
        }

        if ($arguments instanceof \Traversable) {
            $arguments = iterator_to_array($arguments, false);
        }

        if (!is_array($arguments)) {
            $argument = trim((string) $arguments);
            if ($argument === '') {
                return [];
            }

            return array_values(array_filter(
                array_map(
                    static fn(string $item): string => trim($item),
                    preg_split('/[\r\n,|]+/', $argument) ?: [],
                ),
                static fn(string $item): bool => $item !== ''
            ));
        }

        $normalized = [];

        foreach ($arguments as $argument) {
            $normalizedArgument = trim((string) $argument);
            if ($normalizedArgument === '') {
                continue;
            }

            $normalized[] = $normalizedArgument;
        }

        return $normalized;
    }

    private function normalizeNullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $normalized = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => 1,
            ],
        ]);

        return is_int($normalized) ? $normalized : null;
    }

    private function normalizeScope(mixed $scope): string
    {
        $scope = strtolower(trim((string) $scope));

        return in_array($scope, ['master', 'tenant'], true) ? $scope : 'tenant';
    }

    private function buildCronJobEntity(array $job): ?CronJob
    {
        if ($job === []) {
            return null;
        }

        return (new CronJob())
            ->setId((int) ($job['id'] ?? 0))
            ->setScope((string) ($job['scope'] ?? 'tenant'))
            ->setTitle((string) ($job['title'] ?? ''))
            ->setDescription((string) ($job['description'] ?? ''))
            ->setEnabled((bool) ($job['enabled'] ?? false))
            ->setCronExpression((string) ($job['cronExpression'] ?? ''))
            ->setCommand((string) ($job['command'] ?? ''))
            ->setArguments($job['arguments'] ?? [])
            ->setLastExecutionAt($job['lastExecutionAt'] ?? null)
            ->setLastStatus($job['lastStatus'] ?? null);
    }

    public const TENANT_STATUS_TABLE = 'cron_job_tenant_status';

    /** @var array<string, bool> tracking table checked per tenant database */
    private array $tenantStatusTableReady = [];

    /**
     * Last run of each (job, tenant) kept in the tenant's own database (its user can write there; the central
     * database is read-only): one upserted row per job, so the size stays bounded. Master-scope jobs are kept
     * in the main tenant's database. app:cron:status reads them back (api-platform-common#127).
     */
    private function recordTenantStatus(
        array $job,
        ?int $jobId,
        string $status,
        \DateTimeImmutable $startedAt,
        \DateTimeImmutable $finishedAt,
        ?int $exitCode,
        int $durationMs,
        string $message,
        string $output
    ): void {
        if ($jobId === null) {
            return;
        }

        $domain = trim((string) ($job['domain'] ?? ''));
        $trackingDomain = $domain !== '' ? $domain : $this->resolveMainTenantDomain();
        if ($trackingDomain === null) {
            return;
        }

        try {
            $this->switchToTenant($trackingDomain);
            $this->ensureTenantStatusTable($trackingDomain);
            $failed = in_array($status, ['failure', 'error'], true) ? 1 : 0;
            $succeeded = $status === 'success';
            $this->connection->executeStatement(
                'INSERT INTO `' . self::TENANT_STATUS_TABLE . '`
                    (`cron_job_id`, `command`, `scope`, `domain`, `last_status`, `exit_code`, `started_at`,
                     `finished_at`, `duration_ms`, `runs`, `failures`, `last_success_at`, `message`, `output_tail`, `updated_at`)
                 VALUES
                    (:job, :command, :scope, :domain, :status, :exit_code, :started_at,
                     :finished_at, :duration_ms, 1, :failed, :last_success_at, :message, :output_tail, :finished_at)
                 ON DUPLICATE KEY UPDATE
                    `command` = VALUES(`command`),
                    `scope` = VALUES(`scope`),
                    `domain` = VALUES(`domain`),
                    `last_status` = VALUES(`last_status`),
                    `exit_code` = VALUES(`exit_code`),
                    `started_at` = VALUES(`started_at`),
                    `finished_at` = VALUES(`finished_at`),
                    `duration_ms` = VALUES(`duration_ms`),
                    `runs` = `runs` + 1,
                    `failures` = `failures` + VALUES(`failures`),
                    `last_success_at` = COALESCE(VALUES(`last_success_at`), `last_success_at`),
                    `message` = VALUES(`message`),
                    `output_tail` = VALUES(`output_tail`),
                    `updated_at` = VALUES(`updated_at`)',
                [
                    'job' => $jobId,
                    'command' => mb_substr(trim((string) ($job['command'] ?? '')), 0, 190),
                    'scope' => ($job['scope'] ?? 'tenant') === 'master' ? 'master' : 'tenant',
                    'domain' => $domain,
                    'status' => $status,
                    'exit_code' => $exitCode,
                    'started_at' => $startedAt->format('Y-m-d H:i:s'),
                    'finished_at' => $finishedAt->format('Y-m-d H:i:s'),
                    'duration_ms' => min($durationMs, 2147483647),
                    'failed' => $failed,
                    'last_success_at' => $succeeded ? $finishedAt->format('Y-m-d H:i:s') : null,
                    'message' => $message !== '' ? mb_substr($message, 0, 1000) : null,
                    'output_tail' => $output !== '' ? mb_substr($output, -4000) : null,
                ]
            );
        } catch (\Throwable) {
            // Tracking must never stop the scheduler.
        } finally {
            $this->databaseSwitchService->switchBackToOriginalDatabase();
        }
    }

    private function ensureTenantStatusTable(string $trackingDomain): void
    {
        if ($this->tenantStatusTableReady[$trackingDomain] ?? false) {
            return;
        }

        $this->connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `' . self::TENANT_STATUS_TABLE . '` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `cron_job_id` INT NOT NULL,
                `command` VARCHAR(190) NOT NULL DEFAULT \'\',
                `scope` VARCHAR(10) NOT NULL DEFAULT \'tenant\',
                `domain` VARCHAR(255) NOT NULL DEFAULT \'\',
                `last_status` VARCHAR(20) NOT NULL,
                `exit_code` INT NULL,
                `started_at` DATETIME NOT NULL,
                `finished_at` DATETIME NOT NULL,
                `duration_ms` INT NOT NULL DEFAULT 0,
                `runs` INT NOT NULL DEFAULT 0,
                `failures` INT NOT NULL DEFAULT 0,
                `last_success_at` DATETIME NULL,
                `message` VARCHAR(1000) NULL,
                `output_tail` TEXT NULL,
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_cron_job_scope` (`cron_job_id`, `scope`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $this->tenantStatusTableReady[$trackingDomain] = true;
    }

    private function switchToTenant(string $domain): void
    {
        $multiTenancy = $_ENV['MULTI_TENANCY'] ?? $_SERVER['MULTI_TENANCY'] ?? getenv('MULTI_TENANCY');
        if ($multiTenancy !== false && $multiTenancy !== null && $multiTenancy !== '' && $multiTenancy !== '0' && strtolower((string) $multiTenancy) !== 'false') {
            $this->databaseSwitchService->switchDatabaseByDomain($domain);
        }
    }

    /**
     * Where master-scope jobs are tracked: the tenant of APP_DOMAIN (the API itself) when it is a tenancy,
     * otherwise the first installed tenant.
     */
    private function resolveMainTenantDomain(): ?string
    {
        $this->databaseSwitchService->switchBackToOriginalDatabase();
        $appDomain = trim((string) ($_ENV['APP_DOMAIN'] ?? $_SERVER['APP_DOMAIN'] ?? getenv('APP_DOMAIN') ?: ''));
        if ($appDomain !== '' && $this->findTenantByDomain($appDomain) !== null) {
            return $appDomain;
        }

        $tenants = $this->getTargetTenants(['scope' => 'tenant']);

        return isset($tenants[0]['app_host']) ? trim((string) $tenants[0]['app_host']) : null;
    }

    /**
     * Rows for app:cron:status, read from each tenant database: the last run of each job, plus, as status
     * "missing", every enabled job never recorded there (tenant jobs per tenant, master jobs in the main tenant).
     */
    public function getTenantStatusReport(?string $domain = null, ?int $jobId = null): array
    {
        $this->databaseSwitchService->switchBackToOriginalDatabase();
        $jobs = array_values(array_filter($this->getConfiguredJobs(), static fn(array $job): bool => (bool) ($job['enabled'] ?? false)));
        $tenants = $this->getTargetTenants(['scope' => 'tenant']);
        $mainDomain = $this->resolveMainTenantDomain();

        if ($domain !== null) {
            $tenant = $this->findTenantByDomain($domain);
            $tenants = $tenant === null ? [] : array_values(array_filter(
                $tenants,
                static fn(array $row): bool => (string) $row['server_id'] === (string) $tenant['server_id']
            ));
        }

        $report = [];
        foreach ($tenants as $tenant) {
            $host = trim((string) $tenant['app_host']);
            $isMain = $mainDomain !== null && $this->sameDatabase($host, $mainDomain);
            $recorded = [];
            try {
                $this->switchToTenant($host);
                if ($this->tableExists(self::TENANT_STATUS_TABLE)) {
                    foreach ($this->connection->fetchAllAssociative(
                        'SELECT `cron_job_id`, `command`, `scope`, `domain`, `last_status`, `exit_code`, `finished_at`,
                                `duration_ms`, `runs`, `failures`, `last_success_at`, `message`, `output_tail`
                         FROM `' . self::TENANT_STATUS_TABLE . '`'
                    ) as $row) {
                        $recorded[$row['cron_job_id'] . '|' . $row['scope']] = $row;
                    }
                }
            } catch (\Throwable $exception) {
                $recorded = null;
                $error = $exception->getMessage();
            } finally {
                $this->databaseSwitchService->switchBackToOriginalDatabase();
            }

            foreach ($jobs as $job) {
                $scope = ($job['scope'] ?? 'tenant') === 'master' ? 'master' : 'tenant';
                if ($scope === 'master' && !$isMain) {
                    continue;
                }
                $row = $recorded[$job['id'] . '|' . $scope] ?? null;
                $report[] = [
                    'cron_job_id' => $job['id'],
                    'command' => $job['command'] ?? '',
                    'domain' => $scope === 'master' ? '(master) ' . $host : $host,
                    'server_id' => $tenant['server_id'] ?? null,
                    'last_status' => $recorded === null ? 'unreachable' : ($row['last_status'] ?? 'missing'),
                    'exit_code' => $row['exit_code'] ?? null,
                    'finished_at' => $row['finished_at'] ?? null,
                    'duration_ms' => $row['duration_ms'] ?? null,
                    'runs' => $row['runs'] ?? 0,
                    'failures' => $row['failures'] ?? 0,
                    'last_success_at' => $row['last_success_at'] ?? null,
                    'message' => $recorded === null ? ($error ?? null) : ($row['message'] ?? null),
                    'output_tail' => $row['output_tail'] ?? null,
                ];
            }
        }

        return array_values(array_filter(
            $report,
            static fn(array $row): bool => $jobId === null || (int) $row['cron_job_id'] === $jobId
        ));
    }

    private function sameDatabase(string $hostA, string $hostB): bool
    {
        if (strcasecmp($hostA, $hostB) === 0) {
            return true;
        }
        $a = $this->findTenantByDomain($hostA);
        $b = $this->findTenantByDomain($hostB);

        return $a !== null && $b !== null && $a['server_id'] !== null && (string) $a['server_id'] === (string) $b['server_id'];
    }

    private function tableExists(string $tableName): bool
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*)
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?',
            [$tableName]
        ) > 0;
    }

    private function columnExists(string $tableName, string $columnName): bool
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*)
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND COLUMN_NAME = ?',
            [$tableName, $columnName]
        ) > 0;
    }

    private function normalizeNullableText(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}
