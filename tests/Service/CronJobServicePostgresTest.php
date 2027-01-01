<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Entity\CronJob;
use ControleOnline\Registry\PgCronJobStore;
use ControleOnline\Registry\PgTenancyRegistry;
use ControleOnline\Service\CronJobService;
use ControleOnline\Service\DatabaseSwitchService;
use Doctrine\DBAL\Connection;
use PDO;
use PHPUnit\Framework\TestCase;

/** With TENANCY_REGISTRY=pgsql cron_jobs and tenancies come from Postgres and MySQL is never queried. */
final class CronJobServicePostgresTest extends TestCase
{
    private ?string $previousFlag = null;
    private PDO $pdo;

    protected function setUp(): void
    {
        if (!class_exists(PgCronJobStore::class) || !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Needs a multi-tenancy version with PgCronJobStore (#61) and pdo_sqlite.');
        }
        $this->previousFlag = $_ENV['TENANCY_REGISTRY'] ?? null;
        $_ENV['TENANCY_REGISTRY'] = 'pgsql';
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->exec("ATTACH DATABASE ':memory:' AS public");
        $this->pdo->exec('CREATE TABLE public.cron_jobs (id INTEGER PRIMARY KEY, scope TEXT, title TEXT, description TEXT, enabled INT, cron_expression TEXT, command TEXT, arguments TEXT, last_execution_at TEXT, last_status TEXT, updated_at TEXT)');
        $this->pdo->exec('CREATE TABLE public.tenancies (id INTEGER PRIMARY KEY, server_id INT, app_host TEXT, installation_status TEXT)');
        $this->pdo->exec("INSERT INTO public.tenancies VALUES (1, 3, 'a.example.com', 'installed'), (2, 3, 'alias.example.com', 'installed'), (3, 9, 'b.example.com', 'installed'), (4, 7, 'new.example.com', 'pending')");
    }

    protected function tearDown(): void
    {
        if ($this->previousFlag === null) {
            unset($_ENV['TENANCY_REGISTRY']);
        } else {
            $_ENV['TENANCY_REGISTRY'] = $this->previousFlag;
        }
    }

    public function testSavesReadsAndDeletesJobs(): void
    {
        $service = $this->service();
        $job = $service->saveCronJobEntity($this->job('tenant'));
        self::assertGreaterThan(0, $job->getId());

        $service->saveCronJobEntity($job->setTitle('Outro'));
        $found = $service->findCronJobEntity($job->getId());
        self::assertSame(['Outro', 'tenant:integration:start', ['--limit=3']], [$found->getTitle(), $found->getCommand(), $found->getArguments()]);
        self::assertTrue($found->isEnabled());

        $service->deleteCronJobEntity($job);
        self::assertSame([], $service->getConfiguredJobs());
        self::assertNull($service->findCronJobEntity($job->getId()));
        self::assertSame(0, $service->cleanupExecutionLogs());
    }

    public function testDueJobsRunOncePerInstalledDatabase(): void
    {
        $service = $this->service();
        $service->saveCronJobEntity($this->job('tenant'));
        $service->saveCronJobEntity($this->job('master'));

        self::assertSame(['a.example.com', 'b.example.com', null], array_column($service->getDueJobExecutions(), 'domain'));
        self::assertSame(['b.example.com', null], array_column($service->getDueJobExecutions(null, 'b.example.com'), 'domain'));
        self::assertSame(3, (int) $service->findTenantByDomain('alias.example.com')['server_id']);
        self::assertNull($service->findTenantByDomain('unknown.example.com'));
    }

    private function job(string $scope): CronJob
    {
        return (new CronJob())->setScope($scope)->setTitle('Job')->setDescription('Job')->setEnabled(true)
            ->setCronExpression('* * * * *')->setCommand('tenant:integration:start')->setArguments(['--limit=3']);
    }

    private function service(): CronJobService
    {
        $connection = $this->createMock(Connection::class);
        foreach (['fetchOne', 'fetchAssociative', 'fetchAllAssociative', 'executeQuery', 'executeStatement'] as $method) {
            $connection->expects(self::never())->method($method);
        }
        $service = new CronJobService($connection, $this->createStub(DatabaseSwitchService::class));
        (new \ReflectionProperty($service, 'pgCronJobs'))->setValue($service, new PgCronJobStore([], $this->pdo));
        (new \ReflectionProperty($service, 'pgTenants'))->setValue($service, new PgTenancyRegistry([], $this->pdo));

        return $service;
    }
}
