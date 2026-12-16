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
use Symfony\Component\Lock\LockInterface;

/**
 * Central scheduler (api-platform-common#98).
 *
 * - Without --domain it runs every installed tenant listed in the central database, wherever it is hosted.
 * - With --domain it runs only that tenant (master-scope jobs are skipped).
 *
 * Load stays bounded and a slow tenant does not hold the others:
 * - each (job, tenant) execution has its own lock, so a run still going from a previous tick is skipped
 *   instead of blocking everything;
 * - at most CRON_MAX_PARALLEL children (default 4) run at once, counted across overlapping ticks;
 * - at most CRON_MAX_TICKS central runs (default 2) overlap; each stops starting new jobs after
 *   CRON_TICK_DEADLINE seconds (default 600) and every child has the hard CRON_JOB_TIMEOUT.
 */
#[AsCommand(
    name: 'app:cron:run',
    description: 'Executa a agenda central de crons para todos os tenants (ou so o tenant de --domain).',
)]
class CronRunCommand extends DefaultCommand
{
    private const DEFAULT_MAX_PARALLEL = 4;
    private const DEFAULT_MAX_TICKS = 2;
    private const DEFAULT_TICK_DEADLINE = 600;
    private const DEFAULT_LOCK_ALERT_MINUTES = 20;

    /** @var array<int, LockInterface> */
    private array $tickLocks = [];
    private ?int $tickSlot = null;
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
            ->addOption('server', null, InputOption::VALUE_OPTIONAL, 'Obsoleto e ignorado: o cron cobre todos os tenants, onde quer que estejam hospedados.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Lista as execucoes devidas sem executar os comandos.')
            ->addOption('persistent', null, InputOption::VALUE_NONE, 'Fica em execucao e roda a agenda a cada intervalo (para hospedagens cujo crontab so dispara algumas vezes ao dia).')
            ->addOption('interval', null, InputOption::VALUE_REQUIRED, 'Segundos entre rodadas no modo persistente.', '60')
            ->addOption('max-runtime', null, InputOption::VALUE_REQUIRED, 'Encerra o modo persistente apos N segundos (0 = sem limite).', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->input = $input;
        $this->output = $output;

        if (trim((string) $input->getOption('server')) !== '') {
            $output->writeln('[app:cron:run] --server is ignored: every tenant is scheduled');
        }

        if ((bool) $input->getOption('persistent')) {
            return $this->runPersistent();
        }

        // A persistent scheduler already runs the schedule every interval: a one-shot run would double it.
        $persistent = $this->lockFactory->createLock($this->persistentLockName());
        if (!$persistent->acquire(false)) {
            $output->writeln('[app:cron:run] ignored | a persistent scheduler is running');

            return Command::SUCCESS;
        }
        $persistent->release();

        if (!$this->acquireTickSlot()) {
            $output->writeln('[app:cron:run] ignored | another centralized cron is running' . $this->describeTickHolders());

            return Command::SUCCESS;
        }

        try {
            return $this->runCommand();
        } finally {
            $this->releaseTickSlot();
        }
    }

    /**
     * Persistent mode (api-platform-common#96, #131): stays alive and runs the schedule once per interval,
     * aligned to the interval boundary, for hosts whose crontab only fires a few times a day. Its own lock
     * lives as long as the process, so the crontab entry that starts it again only takes over when it is
     * gone, and one-shot runs step aside while it runs. Each pass uses the same bounded pool as a one-shot run.
     */
    protected function runPersistent(): int
    {
        $lock = $this->lockFactory->createLock($this->persistentLockName());
        if (!$lock->acquire(false)) {
            $this->output->writeln('[app:cron:run] ignored | a persistent scheduler is already running');

            return Command::SUCCESS;
        }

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
        try {
            while (!$this->stopRequested) {
                try {
                    if ($this->runCommand() !== Command::SUCCESS) {
                        $exitCode = Command::FAILURE;
                    }
                } catch (\Throwable $exception) {
                    $exitCode = Command::FAILURE;
                    $this->output->writeln('[app:cron:run] persistent | pass failed | ' . $exception->getMessage());
                }

                // No "server has gone away" after an idle minute, no memory growth across passes.
                $this->cronJobService->releaseConnection();
                gc_collect_cycles();

                if ($maxRuntime > 0 && $this->now() - $startedAt >= $maxRuntime) {
                    $this->output->writeln('[app:cron:run] persistent | max runtime reached');
                    break;
                }

                $this->waitForNextTick($interval);
            }
        } finally {
            $lock->release();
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

    private function persistentLockName(): string
    {
        $domain = $this->resolveDomainFilter();

        return 'app:cron:run-persistent-' . ($domain !== '' ? $domain : 'all');
    }

    protected function runCommand(): int
    {
        $domain = $this->resolveDomainFilter();
        $jobs = $this->cronJobService->getDueJobExecutions(new \DateTimeImmutable());

        if ($domain !== '') {
            // Jobs run once per tenant database: --domain selects the database of that hostname (an alias
            // shares it with the representative hostname) and runs its jobs under the hostname given.
            $tenant = $this->cronJobService->findTenantByDomain($domain);
            $serverId = isset($tenant['server_id']) && $tenant['server_id'] !== null ? (int) $tenant['server_id'] : null;
            $jobs = array_values(array_filter(
                $jobs,
                static fn(array $job): bool => ($job['scope'] ?? 'tenant') !== 'master' && (
                    ($serverId !== null && isset($job['serverId']) && (int) $job['serverId'] === $serverId)
                    || strcasecmp(trim((string) ($job['domain'] ?? '')), $domain) === 0
                )
            ));
            $jobs = array_map(static function (array $job) use ($domain): array {
                $job['domain'] = $domain;

                return $job;
            }, $jobs);
        }

        if ($jobs === []) {
            $this->output->writeln('[app:cron:run] no due jobs');

            return Command::SUCCESS;
        }

        $this->output->writeln(sprintf(
            '[app:cron:run] due_jobs=%d | tenants=%d%s',
            count($jobs),
            count(array_unique(array_filter(array_map(static fn(array $job): string => (string) ($job['domain'] ?? ''), $jobs)))),
            $domain !== '' ? ' | domain=' . $domain : ''
        ));

        if ((bool) $this->input->getOption('dry-run')) {
            foreach ($jobs as $job) {
                $this->output->writeln($this->formatJobLine($job, 'dry-run'));
            }

            return Command::SUCCESS;
        }

        return $this->runPool($jobs);
    }

    private function runPool(array $pending): int
    {
        $maxParallel = $this->envInt('CRON_MAX_PARALLEL', self::DEFAULT_MAX_PARALLEL, 1);
        $deadline = time() + $this->envInt('CRON_TICK_DEADLINE', self::DEFAULT_TICK_DEADLINE, 30);
        $exitCode = Command::SUCCESS;
        $counts = ['started' => 0, 'busy' => 0, 'deferred' => 0];
        /** @var list<array{handle: array, job: array, execLock: LockInterface, slotLock: LockInterface}> $running */
        $running = [];

        while ($pending !== [] || $running !== []) {
            $startedNow = false;

            while ($pending !== [] && count($running) < $maxParallel && time() < $deadline) {
                $job = $pending[0];

                $execLock = $this->lockFactory->createLock($this->executionLockName($job));
                if (!$execLock->acquire(false)) {
                    array_shift($pending);
                    $counts['busy']++;
                    $this->output->writeln($this->formatJobLine($job, 'busy'));
                    continue;
                }

                $slotLock = $this->acquireJobSlot($maxParallel);
                if ($slotLock === null) {
                    // Every slot is taken (possibly by an overlapping tick): wait for one.
                    $execLock->release();
                    break;
                }

                array_shift($pending);
                $this->output->writeln($this->formatJobLine($job, 'running'));
                $startedNow = true;
                $counts['started']++;

                $started = $this->cronJobRunnerService->startConfiguredJob($job);
                if (isset($started['result'])) {
                    $exitCode = $this->reportResult($job, $started['result'], $exitCode);
                    $slotLock->release();
                    $execLock->release();
                    continue;
                }

                $running[] = [
                    'handle' => $started['handle'],
                    'job' => $job,
                    'execLock' => $execLock,
                    'slotLock' => $slotLock,
                ];
            }

            if ($pending !== [] && time() >= $deadline) {
                $counts['deferred'] += count($pending);
                foreach ($pending as $job) {
                    $this->output->writeln($this->formatJobLine($job, 'deferred'));
                }
                $pending = [];
            }

            foreach ($running as $index => $item) {
                $result = $this->cronJobRunnerService->collectFinishedJob($item['handle']);
                if ($result === null) {
                    continue;
                }

                $exitCode = $this->reportResult($item['job'], $result, $exitCode);
                $item['slotLock']->release();
                $item['execLock']->release();
                unset($running[$index]);
            }
            $running = array_values($running);

            if (!$startedNow && ($pending !== [] || $running !== [])) {
                usleep($running === [] ? 1000000 : 200000);
            }
        }

        $this->output->writeln(sprintf(
            '[app:cron:run] done | started=%d | busy=%d | deferred=%d',
            $counts['started'],
            $counts['busy'],
            $counts['deferred']
        ));

        return $exitCode;
    }

    private function reportResult(array $job, array $result, int $exitCode): int
    {
        $status = (string) ($result['status'] ?? 'unknown');
        $this->output->writeln($this->formatJobLine($job, $status));

        return in_array($status, ['failure', 'error'], true) ? Command::FAILURE : $exitCode;
    }

    private function executionLockName(array $job): string
    {
        // One lock per job and tenant database, so two hostnames of the same database never run together.
        $domain = trim((string) ($job['domain'] ?? ''));
        $target = isset($job['serverId']) && $job['serverId'] !== null
            ? 'db' . (int) $job['serverId']
            : ($domain !== '' ? $domain : 'master');

        return sprintf('cron-exec-%s-%s', (string) ($job['id'] ?? $job['key'] ?? ''), $target);
    }

    private function acquireJobSlot(int $maxParallel): ?LockInterface
    {
        for ($slot = 0; $slot < $maxParallel; $slot++) {
            $lock = $this->lockFactory->createLock('cron-slot-' . $slot);
            if ($lock->acquire(false)) {
                return $lock;
            }
        }

        return null;
    }

    private function acquireTickSlot(): bool
    {
        $maxTicks = $this->envInt('CRON_MAX_TICKS', self::DEFAULT_MAX_TICKS, 1);
        for ($slot = 0; $slot < $maxTicks; $slot++) {
            $lock = $this->lockFactory->createLock($this->tickLockName($slot));
            if ($lock->acquire(false)) {
                $this->tickLocks[$slot] = $lock;
                $this->tickSlot = $slot;
                @file_put_contents($this->heartbeatFile($slot), json_encode([
                    'pid' => getmypid(),
                    'startedAt' => time(),
                ]));

                return true;
            }
        }

        return false;
    }

    private function releaseTickSlot(): void
    {
        if ($this->tickSlot === null) {
            return;
        }

        @unlink($this->heartbeatFile($this->tickSlot));
        $lock = $this->tickLocks[$this->tickSlot] ?? null;
        if ($lock !== null && $lock->isAcquired()) {
            $lock->release();
        }
        $this->tickSlot = null;
    }

    /**
     * Who holds the tick slots and since when, so a skipped run says whether the holders are slow but live
     * crons or locks left behind; alerts in the cron-jobs log after CRON_LOCK_ALERT_MINUTES.
     */
    private function describeTickHolders(): string
    {
        $alertMinutes = $this->envInt('CRON_LOCK_ALERT_MINUTES', self::DEFAULT_LOCK_ALERT_MINUTES, 1);
        $maxTicks = $this->envInt('CRON_MAX_TICKS', self::DEFAULT_MAX_TICKS, 1);
        $parts = [];

        for ($slot = 0; $slot < $maxTicks; $slot++) {
            $raw = @file_get_contents($this->heartbeatFile($slot));
            $data = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($data) || !isset($data['pid'], $data['startedAt'])) {
                continue;
            }

            $pid = (int) $data['pid'];
            $minutes = (int) floor((time() - (int) $data['startedAt']) / 60);
            $alive = $pid > 0 && is_dir('/proc/' . $pid);
            $parts[] = sprintf('slot%d=pid %d %s %d min', $slot, $pid, $alive ? 'alive' : 'gone', $minutes);

            if (!$alive || $minutes >= $alertMinutes) {
                $this->cronJobRunnerService->logLockAlert(sprintf(
                    '[app:cron:run] tick slot %d held for %d min by pid %d (%s): later runs are being skipped',
                    $slot,
                    $minutes,
                    $pid,
                    $alive ? 'still running' : 'gone, the lock file is still open in another process'
                ));
            }
        }

        return $parts === [] ? '' : ' | ' . implode(' | ', $parts);
    }

    private function tickLockName(int $slot): string
    {
        $domain = $this->resolveDomainFilter();

        return sprintf('app:cron:run-tick-%s-%d', $domain !== '' ? $domain : 'all', $slot);
    }

    private function heartbeatFile(int $slot): string
    {
        return sprintf(
            '%s/app-cron-run.%s.%s.json',
            rtrim(sys_get_temp_dir(), '/'),
            substr(sha1($this->cronJobRunnerService->getProjectDir()), 0, 12),
            substr(sha1($this->tickLockName($slot)), 0, 12)
        );
    }

    private function resolveDomainFilter(): string
    {
        return trim((string) ($this->input?->getOption('domain') ?? ''));
    }

    private function envInt(string $name, int $default, int $min): int
    {
        $value = trim((string) ($_SERVER[$name] ?? $_ENV[$name] ?? getenv($name) ?: ''));

        return is_numeric($value) ? max($min, (int) $value) : $default;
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
