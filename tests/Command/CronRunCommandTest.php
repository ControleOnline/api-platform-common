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
    public function testDefaultModeRunsTheScheduleOnce(): void
    {
        $service = $this->createMock(CronJobService::class);
        $service->expects(self::once())->method('getDueJobExecutions')->willReturn([]);
        $service->expects(self::never())->method('releaseConnection');

        $tester = new CommandTester($this->command($service));

        self::assertSame(Command::SUCCESS, $tester->execute(['--server' => 'example.test']));
    }

    public function testPersistentModeRunsOncePerIntervalUntilMaxRuntime(): void
    {
        $service = $this->createMock(CronJobService::class);
        $service->expects(self::exactly(3))->method('getDueJobExecutions')->willReturn([]);
        $service->expects(self::exactly(3))->method('releaseConnection');

        $tester = new CommandTester($this->command($service));
        $exitCode = $tester->execute([
            '--server' => 'example.test',
            '--persistent' => true,
            '--interval' => '60',
            '--max-runtime' => '120',
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('max runtime reached', $tester->getDisplay());
    }

    public function testPersistentModeKeepsRunningAfterAFailedTick(): void
    {
        $service = $this->createMock(CronJobService::class);
        $service->expects(self::exactly(2))
            ->method('getDueJobExecutions')
            ->willReturnOnConsecutiveCalls(self::throwException(new \RuntimeException('database gone')), []);

        $tester = new CommandTester($this->command($service));
        $exitCode = $tester->execute([
            '--server' => 'example.test',
            '--persistent' => true,
            '--interval' => '60',
            '--max-runtime' => '60',
        ]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('tick failed | database gone', $tester->getDisplay());
    }

    private function command(CronJobService $service): CronRunCommand
    {
        $runner = $this->createMock(CronJobRunnerService::class);
        $lockFactory = new LockFactory(new InMemoryStore());

        return new class($service, $runner, $lockFactory) extends CronRunCommand {
            private int $clock = 0;

            protected function now(): int
            {
                return $this->clock;
            }

            protected function waitForNextTick(int $interval): void
            {
                $this->clock += $interval - ($this->clock % $interval);
            }
        };
    }
}
