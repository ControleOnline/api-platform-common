<?php

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Lock\LockFactory;

/**
 * Read-only view of a tenant's work queues (imports worker and integration queue), so operations can check
 * that the cron consumes them without ad-hoc scripts (api-platform-common#122). Shows counts, ages and ids
 * only: no payloads or customer data.
 */
#[AsCommand(
    name: 'tenant:queue:status',
    description: 'Mostra as filas do tenant (imports e integration) por status, sem dados de clientes.',
)]
class TenantQueueStatusCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        private EntityManagerInterface $entityManager,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;

        parent::__construct('tenant:queue:status');
    }

    public function addLog(string|iterable $messages, int $options = 0, ?string $logName = 'integration')
    {
        // Read-only command: print, but do not write log rows in the tenant.
        $this->output->writeln($messages, $options);
    }

    protected function runCommand(): int
    {
        $connection = $this->entityManager->getConnection();
        $domain = (string) ($_ENV['APP_DOMAIN'] ?? '');

        if ($this->tableExists('imports')) {
            $rows = $connection->fetchAllAssociative(
                'SELECT i.import_type, COALESCE(s.status, CONCAT("#", i.status_id)) AS status, COUNT(*) AS total,
                        MIN(i.id) AS first_id, MAX(i.id) AS last_id, MAX(i.upload_date) AS last_upload
                 FROM imports i
                 LEFT JOIN status s ON s.id = i.status_id
                 GROUP BY i.import_type, status
                 ORDER BY i.import_type, status'
            );
            $this->output->writeln(sprintf('[tenant:queue:status] domain=%s | imports (import:start)', $domain));
            $this->render(['import_type', 'status', 'total', 'first_id', 'last_id', 'last_upload'], $rows);

            $recent = $connection->fetchAllAssociative(
                'SELECT i.id, i.import_type, COALESCE(s.status, CONCAT("#", i.status_id)) AS status, i.upload_date
                 FROM imports i
                 LEFT JOIN status s ON s.id = i.status_id
                 ORDER BY i.id DESC
                 LIMIT 10'
            );
            $this->output->writeln('[tenant:queue:status] last imports');
            $this->render(['id', 'import_type', 'status', 'upload_date'], $recent);
        }

        if ($this->tableExists('integration')) {
            $rows = $connection->fetchAllAssociative(
                'SELECT q.queue_name, COALESCE(s.real_status, "?") AS real_status, COALESCE(s.status, CONCAT("#", q.queue_status_id)) AS status,
                        COUNT(*) AS total, MIN(q.id) AS first_id, MAX(q.id) AS last_id
                 FROM integration q
                 LEFT JOIN status s ON s.id = q.queue_status_id
                 WHERE q.id > (SELECT COALESCE(MAX(id), 0) - 5000 FROM integration)
                 GROUP BY q.queue_name, real_status, status
                 ORDER BY q.queue_name, real_status, status'
            );
            $this->output->writeln(sprintf('[tenant:queue:status] domain=%s | integration (tenant:integration:start, last 5000 rows)', $domain));
            $this->render(['queue_name', 'real_status', 'status', 'total', 'first_id', 'last_id'], $rows);
        }

        return Command::SUCCESS;
    }

    private function render(array $headers, array $rows): void
    {
        if ($rows === []) {
            $this->output->writeln('  (empty)');

            return;
        }

        $table = new Table($this->output);
        $table->setHeaders($headers);
        foreach ($rows as $row) {
            $table->addRow(array_map(static fn($value) => $value === null ? '' : (string) $value, array_values($row)));
        }
        $table->render();
    }

    private function tableExists(string $table): bool
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table]
        ) > 0;
    }
}
