<?php

namespace ControleOnline\Command;

use ControleOnline\Service\CronJobService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shows the last run of each cron job per tenant, read from each tenant database (api-platform-common#108, #127).
 * "missing" = an enabled tenant job never recorded for an installed tenant.
 */
#[AsCommand(
    name: 'app:cron:status',
    description: 'Mostra a ultima execucao de cada cron por tenant (e os tenants que nunca rodaram).',
)]
class CronStatusCommand extends Command
{
    public function __construct(
        private CronJobService $cronJobService,
    ) {
        parent::__construct('app:cron:status');
    }

    protected function configure(): void
    {
        $this
            ->addOption('domain', 'd', InputOption::VALUE_REQUIRED, 'So este tenant.')
            ->addOption('job', null, InputOption::VALUE_REQUIRED, 'So este cron_jobs.id.')
            ->addOption('stale', null, InputOption::VALUE_REQUIRED, 'So execucoes sem sucesso ha mais de N minutos (e as que nunca rodaram).')
            ->addOption('summary', null, InputOption::VALUE_NONE, 'So o resumo por job e status.')
            ->addOption('output', null, InputOption::VALUE_NONE, 'Mostra a saida da ultima execucao de cada linha (output_tail).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $domain = trim((string) $input->getOption('domain'));
        $job = trim((string) $input->getOption('job'));
        $stale = $input->getOption('stale');

        $rows = $this->cronJobService->getTenantStatusReport(
            $domain !== '' ? $domain : null,
            ctype_digit($job) ? (int) $job : null
        );

        if (is_numeric($stale)) {
            $limit = (new \DateTimeImmutable())->modify(sprintf('-%d minutes', (int) $stale))->format('Y-m-d H:i:s');
            $rows = array_values(array_filter(
                $rows,
                static fn(array $row): bool => $row['last_success_at'] === null || (string) $row['last_success_at'] < $limit
            ));
        }

        $summary = [];
        $lastExecution = [];
        foreach ($rows as $row) {
            $key = $row['cron_job_id'] . ' ' . $row['command'];
            $summary[$key][$row['last_status']] = ($summary[$key][$row['last_status']] ?? 0) + 1;
            if ($row['finished_at'] !== null && (string) $row['finished_at'] > ($lastExecution[$key] ?? '')) {
                $lastExecution[$key] = (string) $row['finished_at'];
            }
        }
        ksort($summary, SORT_NATURAL);
        foreach ($summary as $key => $statuses) {
            ksort($statuses);
            $output->writeln(sprintf(
                '[app:cron:status] job=%s | last_execution_at=%s | %s',
                $key,
                $lastExecution[$key] ?? '-',
                implode(' | ', array_map(static fn($status, $count) => $status . '=' . $count, array_keys($statuses), $statuses))
            ));
        }
        $output->writeln(sprintf(
            '[app:cron:status] rows=%d | tenants=%d',
            count($rows),
            count(array_unique(array_map(static fn(array $row): string => strtolower((string) $row['domain']), $rows)))
        ));

        if ((bool) $input->getOption('summary') || $rows === []) {
            return Command::SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders(['job', 'command', 'domain', 'server', 'status', 'exit', 'finished_at', 'ms', 'runs', 'fail', 'last_success_at', 'message']);
        foreach ($rows as $row) {
            $table->addRow([
                $row['cron_job_id'],
                $row['command'],
                $row['domain'],
                $row['server_id'],
                $row['last_status'],
                $row['exit_code'],
                $row['finished_at'],
                $row['duration_ms'],
                $row['runs'],
                $row['failures'],
                $row['last_success_at'],
                mb_substr((string) $row['message'], 0, 80),
            ]);
        }
        $table->render();

        if ((bool) $input->getOption('output')) {
            foreach ($rows as $row) {
                $output->writeln(sprintf('--- job=%s %s | %s | %s', $row['cron_job_id'], $row['command'], $row['domain'], $row['finished_at'] ?? '-'));
                $output->writeln(rtrim((string) ($row['output_tail'] ?? '')) ?: '(sem saida registrada)');
            }
        }

        return Command::SUCCESS;
    }
}
