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
    private bool $stopRequested = false;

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
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Lista as execucoes devidas sem executar os comandos.')
            ->addOption('persistent', null, InputOption::VALUE_NONE, 'Permanece em execucao e roda a agenda a cada intervalo, em vez de uma unica rodada.')
            ->addOption('interval', null, InputOption::VALUE_REQUIRED, 'Segundos entre rodadas no modo persistente.', '60')
            ->addOption('max-runtime', null, InputOption::VALUE_REQUIRED, 'Encerra o modo persistente apos N segundos (0 = sem limite).', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->input = $input;
        $this->output = $output;

        if (!$this->lock->acquire()) {
            $output->writeln('[app:cron:run] ignored | another centralized cron is running');

            return Command::SUCCESS;
        }

        try {
            if ((bool) $input->getOption('persistent')) {
                return $this->runPersistent();
            }

            return $this->runCommand();
        } finally {
            if ($this->lock->isAcquired()) {
                $this->lock->release();
            }
        }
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

    /**
     * Keeps the scheduler alive, running the due jobs once per interval aligned to the
     * interval boundary. The lock stays held for the whole lifetime, so a cron entry
     * that starts the scheduler again only takes over when this process is gone.
     */
    protected function runPersistent(): int
    {
        $interval = max(1, (int) $this->input->getOption('interval'));
        $maxRuntime = max(0, (int) $this->input->getOption('max-runtime'));
        $startedAt = $this->now();
        $this->stopRequested = false;
        $this->listenForStopSignals();

        $this->output->writeln(sprintf(
            '[app:cron:run] persistent | interval=%ds | max_runtime=%s',
            $interval,
            $maxRuntime > 0 ? $maxRuntime . 's' : 'none'
        ));

        $exitCode = Command::SUCCESS;
        while (!$this->stopRequested) {
            try {
                if ($this->runCommand() !== Command::SUCCESS) {
                    $exitCode = Command::FAILURE;
                }
            } catch (\Throwable $exception) {
                $exitCode = Command::FAILURE;
                $this->output->writeln('[app:cron:run] tick failed | ' . $exception->getMessage());
            }

            $this->cronJobService->releaseConnection();
            gc_collect_cycles();

            if ($maxRuntime > 0 && $this->now() - $startedAt >= $maxRuntime) {
                $this->output->writeln('[app:cron:run] persistent | max runtime reached');
                break;
            }

            $this->waitForNextTick($interval);
        }

        return $exitCode;
    }

    protected function now(): int
    {
        return time();
    }

    protected function waitForNextTick(int $interval): void
    {
        $wait = $interval - ($this->now() % $interval);
        while ($wait-- > 0 && !$this->stopRequested) {
            sleep(1);
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }
        }
    }

    private function listenForStopSignals(): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }

        $stop = function (): void {
            $this->stopRequested = true;
        };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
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
