<?php

namespace ControleOnline\Command;

use ControleOnline\Service\CronJobRunnerService;
use ControleOnline\Service\CronJobService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(
    name: 'app:cron:run',
    description: 'Executa a agenda central de crons no master, expandindo jobs por tenant quando necessario.',
)]
class CronRunCommand extends DefaultCommand
{
    public function __construct(
        private CronJobService $cronJobService,
        private CronJobRunnerService $cronJobRunnerService,
        LockFactory $lockFactory,
    ) {
        $this->lockFactory = $lockFactory;
        parent::__construct('app:cron:run');
    }

    protected function configure(): void
    {
        $this
            ->addOption('server', null, InputOption::VALUE_OPTIONAL, 'Filtra jobs vinculados ao servidor informado.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Lista as execucoes devidas sem executar os comandos.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->input = $input;
        $this->output = $output;

        if (!$this->lock->acquire()) {
            $output->writeln('[app:cron:run] ignored | another centralized cron is running' . $this->describeLockHolder());

            return Command::SUCCESS;
        }

        $this->writeHeartbeat();

        try {
            return $this->runCommand();
        } finally {
            if ($this->lock->isAcquired()) {
                $this->lock->release();
            }
            @unlink($this->heartbeatFile());
        }
    }

    /**
     * Records who holds the central lock and since when, so a skipped run can say whether the holder is a
     * slow but live cron or a lock left behind (api-platform-common#98).
     */
    private function writeHeartbeat(): void
    {
        @file_put_contents($this->heartbeatFile(), json_encode([
            'pid' => getmypid(),
            'startedAt' => time(),
        ]));
    }

    private function describeLockHolder(): string
    {
        $raw = @file_get_contents($this->heartbeatFile());
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !isset($data['pid'], $data['startedAt'])) {
            return '';
        }

        $pid = (int) $data['pid'];
        $minutes = (int) floor((time() - (int) $data['startedAt']) / 60);
        $alive = $pid > 0 && is_dir('/proc/' . $pid);
        $line = sprintf(' | holder_pid=%d | holder_alive=%s | held_minutes=%d', $pid, $alive ? 'yes' : 'no', $minutes);

        $alertMinutes = (int) ($_SERVER['CRON_LOCK_ALERT_MINUTES'] ?? $_ENV['CRON_LOCK_ALERT_MINUTES'] ?? getenv('CRON_LOCK_ALERT_MINUTES') ?: 15);
        if (!$alive || $minutes >= $alertMinutes) {
            $this->cronJobRunnerService->logLockAlert(sprintf(
                '[app:cron:run] central lock held for %d min by pid %d (%s): later runs are being skipped',
                $minutes,
                $pid,
                $alive ? 'still running' : 'gone, the lock file is still open in another process'
            ));
        }

        return $line;
    }

    private function heartbeatFile(): string
    {
        return rtrim(sys_get_temp_dir(), '/') . '/app-cron-run.' . substr(sha1($this->cronJobRunnerService->getProjectDir()), 0, 12) . '.json';
    }

    protected function runCommand(): int
    {
        $server = $this->resolveServerFilter($this->input);
        $jobs = $this->cronJobService->getDueJobExecutions(
            new \DateTimeImmutable(),
            $server !== '' ? $server : null
        );

        if ($jobs === []) {
            $this->output->writeln('[app:cron:run] no due jobs');

            return Command::SUCCESS;
        }

        $this->output->writeln(sprintf('[app:cron:run] due_jobs=%d', count($jobs)));

        if ((bool) $this->input->getOption('dry-run')) {
            foreach ($jobs as $job) {
                $this->output->writeln($this->formatJobLine($job, 'dry-run'));
            }

            return Command::SUCCESS;
        }

        $exitCode = Command::SUCCESS;
        foreach ($jobs as $job) {
            $this->output->writeln($this->formatJobLine($job, 'running'));
            $result = $this->cronJobRunnerService->runConfiguredJob($job);
            $status = (string) ($result['status'] ?? 'unknown');
            $this->output->writeln($this->formatJobLine($job, $status));

            if (in_array($status, ['failure', 'error'], true)) {
                $exitCode = Command::FAILURE;
            }
        }

        return $exitCode;
    }

    private function resolveServerFilter(InputInterface $input): string
    {
        return trim((string) (
            $input->getOption('server')
            ?: ($_ENV['APP_DOMAIN'] ?? $_SERVER['APP_DOMAIN'] ?? getenv('APP_DOMAIN') ?: '')
        ));
    }

    private function formatJobLine(array $job, string $status): string
    {
        return sprintf(
            '[app:cron:run] status=%s | job=%s | scope=%s | domain=%s | command=%s',
            $status,
            (string) ($job['id'] ?? $job['key'] ?? ''),
            (string) ($job['scope'] ?? ''),
            (string) ($job['domain'] ?? ''),
            (string) ($job['command'] ?? '')
        );
    }
}
