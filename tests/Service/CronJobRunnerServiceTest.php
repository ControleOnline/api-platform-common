<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\CronJobRunnerService;
use ControleOnline\Service\CronJobService;
use ControleOnline\Service\LoggerService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\KernelInterface;

class CronJobRunnerServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['CRON_JOB_TIMEOUT'], $_ENV['CRON_JOB_TIMEOUT']);
        putenv('CRON_JOB_TIMEOUT');
    }

    public function testChildDoesNotInheritOpenDescriptors(): void
    {
        $service = $this->service();
        $command = $service->withoutInheritedDescriptors(['ls', '/proc/self/fd']);
        if ($command === ['ls', '/proc/self/fd']) {
            self::markTestSkipped('bash or /proc not available');
        }

        $lockFile = tempnam(sys_get_temp_dir(), 'cron-lock');
        $handle = fopen($lockFile, 'r+');
        flock($handle, LOCK_EX);

        $output = shell_exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>/dev/null');

        flock($handle, LOCK_UN);
        fclose($handle);
        unlink($lockFile);

        $descriptors = array_values(array_filter(preg_split('/\s+/', trim((string) $output))));
        // 0, 1, 2 and the descriptor ls itself opens on /proc/self/fd.
        self::assertLessThanOrEqual(4, count($descriptors), 'inherited: ' . implode(',', $descriptors));
    }

    public function testJobTimeoutDefaultsAndCanBeDisabled(): void
    {
        $service = $this->service();
        self::assertSame((float) CronJobRunnerService::DEFAULT_JOB_TIMEOUT, $service->resolveJobTimeout());

        $_SERVER['CRON_JOB_TIMEOUT'] = '120';
        self::assertSame(120.0, $service->resolveJobTimeout());

        $_SERVER['CRON_JOB_TIMEOUT'] = '0';
        self::assertNull($service->resolveJobTimeout());
    }

    private function service(): CronJobRunnerService
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn(sys_get_temp_dir());

        return new CronJobRunnerService(
            $this->createMock(CronJobService::class),
            $kernel,
            $this->createMock(LoggerService::class),
        );
    }
}
