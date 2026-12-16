<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\CronJob;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class CronJobRunnerService
{
    /** Hard limit (seconds) for a synchronous job when CRON_JOB_TIMEOUT is not set. 0 disables it. */
    public const DEFAULT_JOB_TIMEOUT = 900;

    /**
     * Closes every inherited descriptor above stderr and then execs the real command. The central cron holds
     * its flock (app:cron:run) on an open file; PHP does not open it with O_CLOEXEC, so without this a child,
     * and above all a detached long-lived worker, keeps the lock file open and, if the parent dies before
     * unlocking, every later app:cron:run answers "another centralized cron is running" (api-platform-common#98).
     */
    private const CLOSE_INHERITED_FDS = 'for fd in /proc/$$/fd/*; do n=${fd##*/}; case "$n" in 0|1|2) ;; *) [ -e "$fd" ] && eval "exec $n>&-";; esac; done; exec "$@"';

    public function __construct(
        private CronJobService $cronJobService,
        private KernelInterface $kernel,
        private LoggerService $loggerService,
    ) {}

    public function run(string $jobKey): array
    {
        $job = $this->cronJobService->getConfiguredJob($jobKey);
        if (!is_array($job)) {
            return [
                'key' => $jobKey,
                'status' => 'ignored',
                'summary' => ['message' => 'Cron job not found.'],
            ];
        }

        return $this->runConfiguredJob($job);
    }

    public function runConfiguredJob(array $job): array
    {
        $started = $this->startConfiguredJob($job);
        if (isset($started['result'])) {
            return $started['result'];
        }

        while (null === ($result = $this->collectFinishedJob($started['handle']))) {
            usleep(100000);
        }

        return $result;
    }

    /**
     * Starts a job without waiting for it. Returns ['result' => array] when the job finished at once (ignored,
     * long-lived service launched or already running, start failure) or ['handle' => array] for a running
     * child, to be polled with collectFinishedJob(). The central cron uses it to run several tenants in
     * parallel, each with its own hard timeout (api-platform-common#98).
     */
    public function startConfiguredJob(array $job): array
    {
        $jobKey = (string) ($job['key'] ?? $job['id'] ?? '');

        if (!($job['isValid'] ?? false)) {
            return ['result' => $this->finishIgnoredJob($job, $jobKey, 'Cron expression is invalid.')];
        }

        $command = trim((string) ($job['command'] ?? ''));
        if ($command === '') {
            return ['result' => $this->finishIgnoredJob($job, $jobKey, 'Cron job command is empty.')];
        }

        if (!($job['enabled'] ?? false)) {
            return ['result' => $this->finishIgnoredJob($job, $jobKey, 'Cron job is disabled.')];
        }

        $arguments = $this->buildExecutionArguments($job, $command);
        $startedAt = new \DateTimeImmutable();

        $commandParts = array_merge(
            [PHP_BINARY, $this->kernel->getProjectDir() . '/bin/console', $command],
            $arguments
        );
        $commandLine = implode(' ', array_map(
            static fn(string $part): string => escapeshellarg($part),
            $commandParts
        ));
        $timeout = $this->resolveJobTimeout();

        $process = new Process(
            $this->withoutInheritedDescriptors($commandParts),
            $this->kernel->getProjectDir()
        );
        // A synchronous job that hangs would keep its slot (and its tenant) busy forever: hard limit.
        $process->setTimeout($timeout);

        $handle = [
            'job' => $job,
            'jobKey' => $jobKey,
            'process' => $process,
            'startedAt' => $startedAt,
            'commandLine' => $commandLine,
            'timeout' => $timeout,
        ];

        try {
            // Messenger consumers and websocket servers are long-lived services.
            // The central scheduler must start them without waiting, and must
            // not create a duplicate process on the next one-minute tick.
            if ($this->isLongLivedCommand($command)) {
                if ($this->isProcessAlreadyRunning($command, $arguments)) {
                    $finishedAt = new \DateTimeImmutable();
                    $summary = [
                        'exitCode' => 0,
                        'commandLine' => $commandLine,
                        'message' => 'Long-lived process is already running.',
                    ];
                    $this->cronJobService->recordExecution($job, 'success', $startedAt, $finishedAt, 0, $summary);

                    return ['result' => [
                        'key' => $jobKey,
                        'status' => 'success',
                        'summary' => $summary,
                    ]];
                }

                $detachedCommand = implode(' ', array_map(
                    static fn(string $part): string => escapeshellarg($part),
                    $this->withoutInheritedDescriptors($commandParts)
                ));
                $launcher = Process::fromShellCommandline(
                    'nohup ' . $detachedCommand . ' </dev/null >/dev/null 2>&1 &',
                    $this->kernel->getProjectDir()
                );
                $launcher->setTimeout(30);
                $launcher->run();
                $finishedAt = new \DateTimeImmutable();
                $summary = [
                    'exitCode' => 0,
                    'commandLine' => $commandLine,
                    'message' => 'Long-lived process started by the central scheduler.',
                ];
                $this->cronJobService->recordExecution($job, 'success', $startedAt, $finishedAt, 0, $summary);

                return ['result' => [
                    'key' => $jobKey,
                    'status' => 'success',
                    'summary' => $summary,
                ]];
            }

            $process->start();
        } catch (\Throwable $exception) {
            return ['result' => $this->finishFailedJob($handle, $exception)];
        }

        return ['handle' => $handle];
    }

    /** Null while the child runs; the recorded result once it finished or was killed by its timeout. */
    public function collectFinishedJob(array $handle): ?array
    {
        /** @var Process $process */
        $process = $handle['process'];
        $job = $handle['job'];
        $jobKey = $handle['jobKey'];
        $commandLine = $handle['commandLine'];

        try {
            $process->checkTimeout();
            if ($process->isRunning()) {
                return null;
            }

            $finishedAt = new \DateTimeImmutable();
            $status = $process->isSuccessful() ? 'success' : 'failure';
            $summary = [
                'exitCode' => $process->getExitCode(),
                'commandLine' => $commandLine,
                'output' => $process->getOutput(),
                'errorOutput' => $process->getErrorOutput(),
            ];

            $this->cronJobService->recordExecution(
                $job,
                $status,
                $handle['startedAt'],
                $finishedAt,
                $process->getExitCode(),
                $summary
            );

            $this->logInfo(
                sprintf(
                    '[cron:%s] finished | status=%s | command=%s',
                    (string) ($job['id'] ?? $jobKey),
                    $status,
                    $commandLine
                ),
                $this->buildLogContext($job, [
                    'status' => $status,
                    'exitCode' => $process->getExitCode(),
                    'commandLine' => $commandLine,
                    'durationSeconds' => $finishedAt->getTimestamp() - $handle['startedAt']->getTimestamp(),
                ])
            );

            return [
                'key' => $jobKey,
                'status' => $status,
                'summary' => $summary,
            ];
        } catch (\Throwable $exception) {
            return $this->finishFailedJob($handle, $exception);
        }
    }

    private function finishFailedJob(array $handle, \Throwable $exception): array
    {
        /** @var Process $process */
        $process = $handle['process'];
        $job = $handle['job'];
        $jobKey = $handle['jobKey'];

        if ($process->isRunning()) {
            $process->stop(5);
        }

        $finishedAt = new \DateTimeImmutable();
        $summary = [
            'message' => $exception instanceof ProcessTimedOutException
                ? sprintf('Cron job killed after the %d s limit (CRON_JOB_TIMEOUT).', (int) $handle['timeout'])
                : $exception->getMessage(),
            'commandLine' => $handle['commandLine'],
        ];
        if ($exception instanceof ProcessTimedOutException) {
            $summary['output'] = $process->getOutput();
            $summary['errorOutput'] = $process->getErrorOutput();
        }

        $this->cronJobService->recordExecution(
            $job,
            'error',
            $handle['startedAt'],
            $finishedAt,
            null,
            $summary
        );

        $this->logError(
            sprintf(
                '[cron:%s] failed | domain=%s | %s',
                (string) ($job['id'] ?? $jobKey),
                (string) ($job['domain'] ?? ''),
                $summary['message']
            ),
            $this->buildLogContext($job, [
                'error' => $summary['message'],
            ])
        );

        return [
            'key' => $jobKey,
            'status' => 'error',
            'summary' => [
                'message' => $summary['message'],
            ],
        ];
    }

    /**
     * Wraps the command so it starts without the descriptors this PHP process holds open (the cron lock file
     * among them). Without a usable bash the command runs as before.
     */
    public function withoutInheritedDescriptors(array $commandParts): array
    {
        $shell = $this->resolveBash();
        if ($shell === null) {
            return $commandParts;
        }

        return array_merge([$shell, '-c', self::CLOSE_INHERITED_FDS, 'cron-job'], $commandParts);
    }

    /** Seconds, from CRON_JOB_TIMEOUT (0 or negative = no limit), default DEFAULT_JOB_TIMEOUT. */
    public function resolveJobTimeout(): ?float
    {
        $value = trim((string) ($_SERVER['CRON_JOB_TIMEOUT'] ?? $_ENV['CRON_JOB_TIMEOUT'] ?? getenv('CRON_JOB_TIMEOUT') ?: ''));
        $seconds = is_numeric($value) ? (float) $value : (float) self::DEFAULT_JOB_TIMEOUT;

        return $seconds > 0 ? $seconds : null;
    }

    public function getProjectDir(): string
    {
        return $this->kernel->getProjectDir();
    }

    public function logLockAlert(string $message): void
    {
        $this->logError($message, ['entityClass' => CronJob::class]);
    }

    private function resolveBash(): ?string
    {
        if (!is_dir('/proc/self/fd')) {
            return null;
        }
        foreach (['/bin/bash', '/usr/bin/bash'] as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function finishIgnoredJob(array $job, string $jobKey, string $message): array
    {
        $now = new \DateTimeImmutable();
        $summary = ['message' => $message];

        $this->cronJobService->recordExecution($job, 'ignored', $now, $now, null, $summary);

        return [
            'key' => $jobKey,
            'status' => 'ignored',
            'summary' => $summary,
        ];
    }

    private function buildExecutionArguments(array $job, string $command): array
    {
        $arguments = array_values(array_filter(
            array_map(
                static fn(mixed $argument): string => trim((string) $argument),
                $job['arguments'] ?? []
            ),
            static fn(string $argument): bool => $argument !== ''
        ));

        // Environments sharing a host (dev/staging) need distinct websocket ports: WEBSOCKET_PORT
        // in the environment overrides the job's --port.
        $port = trim((string) ($_SERVER['WEBSOCKET_PORT'] ?? $_ENV['WEBSOCKET_PORT'] ?? getenv('WEBSOCKET_PORT') ?: ''));
        if (strtolower($command) === 'websocket:start' && ctype_digit($port)) {
            $arguments = array_values(array_filter(
                $arguments,
                static fn(string $argument): bool => !str_starts_with($argument, '--port') && !str_starts_with($argument, '-p')
            ));
            $arguments[] = '--port=' . $port;
        }

        $domain = trim((string) ($job['domain'] ?? ''));
        if (strtolower($command) === 'tenant:messenger:consume') {
            // TenantConsumeCommand is the single rotating worker. The cron
            // job is expanded per tenant for reporting, but the process must
            // not receive a tenant domain and must be started only once.
            return $arguments;
        }

        if ($domain === '') {
            return $arguments;
        }

        $arguments = array_values(array_filter(
            $arguments,
            static fn(string $argument): bool => !str_starts_with($argument, '--domain')
        ));
        $arguments[] = '--domain=' . $domain;

        return $arguments;
    }

    private function isLongLivedCommand(string $command): bool
    {
        return in_array(strtolower($command), [
            'tenant:messenger:consume',
            'websocket:start',
        ], true);
    }

    private function isProcessAlreadyRunning(string $command, array $arguments): bool
    {
        $process = new Process(['ps', '-eo', 'pid=,args=']);
        $process->run();
        if (!$process->isSuccessful()) {
            return false;
        }

        $needle = 'bin/console ' . $command;
        $domain = '';
        $port = '';
        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '--domain=')) {
                $domain = substr($argument, strlen('--domain='));
            }
            if (str_starts_with($argument, '--port=')) {
                $port = substr($argument, strlen('--port='));
            }
        }

        foreach (preg_split('/\R/', $process->getOutput()) ?: [] as $line) {
            if (!str_contains($line, $needle) || !preg_match('/^\s*(\d+)\s+(.*)$/', $line, $match)) {
                continue;
            }
            [, $pid, $args] = $match;

            // A websocket already bound to the same port blocks a new one whichever project owns it.
            if ($command === 'websocket:start' && $port !== '' && str_contains($args, '--port=' . $port)) {
                return true;
            }
            // Other environments on the same host (dev/staging) run their own copies: only this
            // project's processes count.
            if (!$this->belongsToThisProject((int) $pid, $args)) {
                continue;
            }
            if ($command === 'websocket:start' || $domain === '' || str_contains($args, '--domain=' . $domain)) {
                return true;
            }
        }

        return false;
    }

    private function belongsToThisProject(int $pid, string $args): bool
    {
        $projectDir = rtrim($this->kernel->getProjectDir(), '/');
        if (str_contains($args, $projectDir . '/bin/console')) {
            return true;
        }
        $cwd = @readlink('/proc/' . $pid . '/cwd');
        if (!is_string($cwd)) {
            return false;
        }
        $real = realpath($projectDir) ?: $projectDir;

        return rtrim($cwd, '/') === $projectDir || rtrim($cwd, '/') === rtrim($real, '/');
    }

    private function buildLogContext(array $job, array $context = []): array
    {
        return [
            'entityClass' => CronJob::class,
            'entityRow' => isset($job['id']) ? (int) $job['id'] : null,
            'cronJobId' => isset($job['id']) ? (int) $job['id'] : null,
            'cronJobTitle' => trim((string) ($job['title'] ?? '')),
            'cronJobCommand' => trim((string) ($job['command'] ?? '')),
            'domain' => trim((string) ($job['domain'] ?? '')),
            ...$context,
        ];
    }

    private function logInfo(string $message, array $context = []): void
    {
        try {
            $this->loggerService->getLogger('cron-jobs')->info($message, $context);
        } catch (\Throwable) {
        }
    }

    private function logError(string $message, array $context = []): void
    {
        try {
            $this->loggerService->getLogger('cron-jobs')->error($message, $context);
        } catch (\Throwable) {
        }
    }
}
