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
}
