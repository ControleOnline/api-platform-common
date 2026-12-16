<?php

namespace ControleOnline\Tests\Command;

use ControleOnline\Command\CronRunCommand;
use ControleOnline\Service\CronJobRunnerService;
use ControleOnline\Service\CronJobService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

class CronRunCommandTest extends TestCase
{
    private function jobs(): array
    {
        return [
            ['id' => 1, 'scope' => 'master', 'domain' => null, 'command' => 'tenant:install:pending'],
            ['id' => 4, 'scope' => 'tenant', 'domain' => 'a.example.com', 'command' => 'import:start'],
            ['id' => 4, 'scope' => 'tenant', 'domain' => 'b.example.com', 'command' => 'import:start'],
        ];
    }

    public function testWithoutDomainRunsEveryTenantOfEveryServer(): void
    {
        $service = $this->createMock(CronJobService::class);
        $service->expects(self::once())->method('getDueJobExecutions')->willReturn($this->jobs());

        $runner = $this->createMock(CronJobRunnerService::class);
        $runner->method('getProjectDir')->willReturn(sys_get_temp_dir());
        $runner->expects(self::exactly(3))->method('startConfiguredJob')
            ->willReturn(['result' => ['status' => 'success']]);

        $tester = new CommandTester(new CronRunCommand($service, $runner, new LockFactory(new InMemoryStore())));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('started=3', $tester->getDisplay());
    }

    public function testDomainRunsOnlyThatTenant(): void
    {
        $service = $this->createMock(CronJobService::class);
        $service->method('getDueJobExecutions')->willReturn($this->jobs());

        $runner = $this->createMock(CronJobRunnerService::class);
        $runner->method('getProjectDir')->willReturn(sys_get_temp_dir());
        $runner->expects(self::once())->method('startConfiguredJob')
            ->with(self::callback(static fn(array $job): bool => $job['domain'] === 'b.example.com'))
            ->willReturn(['result' => ['status' => 'success']]);

        $tester = new CommandTester(new CronRunCommand($service, $runner, new LockFactory(new InMemoryStore())));
        self::assertSame(Command::SUCCESS, $tester->execute(['--domain' => 'b.example.com']));
    }

    public function testExecutionStillRunningFromAnotherTickIsSkipped(): void
    {
        $service = $this->createMock(CronJobService::class);
        $service->method('getDueJobExecutions')->willReturn($this->jobs());

        $store = new InMemoryStore();
        $factory = new LockFactory($store);
        $held = $factory->createLock('cron-exec-4-a.example.com');
        self::assertTrue($held->acquire());

        $runner = $this->createMock(CronJobRunnerService::class);
        $runner->method('getProjectDir')->willReturn(sys_get_temp_dir());
        $runner->expects(self::exactly(2))->method('startConfiguredJob')
            ->willReturn(['result' => ['status' => 'success']]);

        $tester = new CommandTester(new CronRunCommand($service, $runner, $factory));
        $tester->execute([]);
        self::assertStringContainsString('status=busy | job=4 | scope=tenant | domain=a.example.com', $tester->getDisplay());
    }

    public function testPersistentModeRunsOnePassPerIntervalUntilMaxRuntime(): void
    {
        $service = $this->createMock(CronJobService::class);
        $service->expects(self::exactly(3))->method('getDueJobExecutions')->willReturn([]);
        $service->expects(self::exactly(3))->method('releaseConnection');

        $runner = $this->createMock(CronJobRunnerService::class);
        $runner->method('getProjectDir')->willReturn(sys_get_temp_dir());

        $command = new class($service, $runner, new LockFactory(new InMemoryStore())) extends CronRunCommand {
            public int $clock = 1000;

            protected function now(): int
            {
                return $this->clock;
            }

            protected function waitForNextTick(int $interval): void
            {
                $this->clock += $interval;
            }
        };

        $tester = new CommandTester($command);
        self::assertSame(Command::SUCCESS, $tester->execute(['--persistent' => true, '--interval' => '60', '--max-runtime' => '120']));
        self::assertStringContainsString('max runtime reached', $tester->getDisplay());
    }

    public function testOneShotStepsAsideWhileAPersistentSchedulerRuns(): void
    {
        $factory = new LockFactory(new InMemoryStore());
        $held = $factory->createLock('app:cron:run-persistent-all');
        self::assertTrue($held->acquire());

        $service = $this->createMock(CronJobService::class);
        $service->expects(self::never())->method('getDueJobExecutions');
        $runner = $this->createMock(CronJobRunnerService::class);
        $runner->method('getProjectDir')->willReturn(sys_get_temp_dir());

        $tester = new CommandTester(new CronRunCommand($service, $runner, $factory));
        $tester->execute([]);
        self::assertStringContainsString('a persistent scheduler is running', $tester->getDisplay());
    }
}
