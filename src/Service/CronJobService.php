<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\CronJob;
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
        try {
            if ($jobId !== null && $this->tableExists('cron_jobs')) {
                $this->connection->executeStatement(
                    'UPDATE `cron_jobs`
                     SET `last_execution_at` = :last_execution_at,
                         `last_status` = :last_status,
                         `updated_at` = :updated_at
                     WHERE `id` = :id',
                    [
                        'last_execution_at' => $finishedAt,
                        'last_status' => $status,
                        'updated_at' => $finishedAt,
                        'id' => $jobId,
                    ],
                    [
                        'last_execution_at' => Types::DATETIME_IMMUTABLE,
                        'last_status' => ParameterType::STRING,
                        'updated_at' => Types::DATETIME_IMMUTABLE,
                        'id' => ParameterType::INTEGER,
                    ]
                );
            }
        } catch (\Throwable) {
            // read-only central user: keep going with the other records
        }

        $this->recordTenantStatus($job, $jobId, $status, $startedAt, $finishedAt, $exitCode, $durationMs, $message, $output);

        // The central database may have no `log` table: cron_jobs and cron_job_tenant_status are enough
        // to follow the runs (app:cron:status); the detailed log row is written only where it exists.
        if (!$this->tableExists('log')) {
            return;
        }

        $payload = [
            'cronJobId' => $jobId,
            'databaseId' => $this->normalizeNullableInt($job['databaseId'] ?? null),
            'serverId' => $this->normalizeNullableInt($job['serverId'] ?? null),
            'domain' => trim((string) ($job['domain'] ?? '')),
            'status' => $status,
            'exitCode' => $exitCode,
            'message' => $message !== '' ? $message : null,
            'output' => $output !== '' ? mb_substr($output, 0, 60000) : null,
            'startedAt' => $startedAt->format(\DateTimeInterface::ATOM),
            'finishedAt' => $finishedAt->format(\DateTimeInterface::ATOM),
            'durationMs' => $durationMs,
            'commandLine' => $summary['commandLine'] ?? null,
        ];

        $this->connection->executeStatement(
            'INSERT INTO `log` (
                `type`,
                `row`,
                `action`,
                `class`,
                `object`
             ) VALUES (
                :type,
                :row,
                :action,
                :class,
                :object
             )',
            [
                'type' => 'cron',
                'row' => $jobId,
                'action' => $status,
                'class' => CronJob::class,
                'object' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
            [
                'type' => ParameterType::STRING,
                'row' => $jobId === null ? ParameterType::NULL : ParameterType::INTEGER,
                'action' => ParameterType::STRING,
                'class' => ParameterType::STRING,
                'object' => ParameterType::STRING,
            ]
        );
    }

    public function cleanupExecutionLogs(int $retentionDays = 30): int
    {
        $this->databaseSwitchService->switchBackToOriginalDatabase();

        if (!$this->tableExists('log')) {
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

        if (!$this->tableExists('cron_jobs')) {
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

    private bool $tenantStatusTableReady = false;

    /**
     * Last run of each (job, tenant) in the central database, one row per pair (upsert), so the size stays
     * bounded and app:cron:status can show that every tenant of every server ran (api-platform-common#108).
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

        try {
            $this->ensureTenantStatusTable();
            $failed = in_array($status, ['failure', 'error'], true) ? 1 : 0;
            $succeeded = $status === 'success';
            $this->connection->executeStatement(
                'INSERT INTO `' . self::TENANT_STATUS_TABLE . '`
                    (`cron_job_id`, `domain`, `database_id`, `server_id`, `last_status`, `exit_code`, `started_at`,
                     `finished_at`, `duration_ms`, `runs`, `failures`, `last_success_at`, `message`, `output_tail`, `updated_at`)
                 VALUES
                    (:job, :domain, :database_id, :server_id, :status, :exit_code, :started_at,
                     :finished_at, :duration_ms, 1, :failed, :last_success_at, :message, :output_tail, :finished_at)
                 ON DUPLICATE KEY UPDATE
                    `database_id` = VALUES(`database_id`),
                    `server_id` = VALUES(`server_id`),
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
                    'domain' => trim((string) ($job['domain'] ?? '')),
                    'database_id' => $this->normalizeNullableInt($job['databaseId'] ?? null),
                    'server_id' => $this->normalizeNullableInt($job['serverId'] ?? null),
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
        }
    }

    private function ensureTenantStatusTable(): void
    {
        if ($this->tenantStatusTableReady) {
            return;
        }

        $this->connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `' . self::TENANT_STATUS_TABLE . '` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `cron_job_id` INT NOT NULL,
                `domain` VARCHAR(255) NOT NULL DEFAULT \'\',
                `database_id` INT NULL,
                `server_id` INT NULL,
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
                UNIQUE KEY `uniq_cron_job_tenant` (`cron_job_id`, `domain`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $this->tenantStatusTableReady = true;
    }

    /**
     * Rows for app:cron:status: the last run of each (job, tenant), plus, as status "missing", every
     * enabled tenant-scope job of an installed tenant that has never been recorded.
     */
    public function isTenantStatusAvailable(): bool
    {
        $this->databaseSwitchService->switchBackToOriginalDatabase();

        return $this->tableExists(self::TENANT_STATUS_TABLE);
    }

    public function getTenantStatusReport(?string $domain = null, ?int $jobId = null): array
    {
        $this->databaseSwitchService->switchBackToOriginalDatabase();

        $rows = [];
        if ($this->tableExists(self::TENANT_STATUS_TABLE)) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT s.`cron_job_id`, j.`command`, s.`domain`, s.`server_id`, s.`last_status`, s.`exit_code`,
                        s.`finished_at`, s.`duration_ms`, s.`runs`, s.`failures`, s.`last_success_at`, s.`message`
                 FROM `' . self::TENANT_STATUS_TABLE . '` s
                 LEFT JOIN `cron_jobs` j ON j.`id` = s.`cron_job_id`
                 ORDER BY s.`domain` ASC, s.`cron_job_id` ASC'
            );
        }

        $seen = [];
        foreach ($rows as $row) {
            $seen[$row['cron_job_id'] . '|' . strtolower((string) $row['domain'])] = true;
        }

        foreach ($this->getConfiguredJobs() as $job) {
            if (!($job['enabled'] ?? false) || ($job['scope'] ?? 'tenant') !== 'tenant') {
                continue;
            }
            foreach ($this->getTargetTenants($job) as $tenant) {
                $key = $job['id'] . '|' . strtolower(trim((string) $tenant['app_host']));
                if (isset($seen[$key])) {
                    continue;
                }
                $rows[] = [
                    'cron_job_id' => $job['id'],
                    'command' => $job['command'] ?? '',
                    'domain' => trim((string) $tenant['app_host']),
                    'server_id' => $tenant['server_id'] ?? null,
                    'last_status' => 'missing',
                    'exit_code' => null,
                    'finished_at' => null,
                    'duration_ms' => null,
                    'runs' => 0,
                    'failures' => 0,
                    'last_success_at' => null,
                    'message' => null,
                ];
            }
        }

        return array_values(array_filter(
            $rows,
            static fn(array $row): bool => ($domain === null || strcasecmp((string) $row['domain'], $domain) === 0)
                && ($jobId === null || (int) $row['cron_job_id'] === $jobId)
        ));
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
