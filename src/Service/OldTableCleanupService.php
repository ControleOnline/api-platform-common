<?php

namespace ControleOnline\Service;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Drops the tables a conversion keeps as "<table>_old_<Ymd>" (integration:table:utf8mb4) once they are older than
 * 7 days by the date in the name (api-platform-common#155). A table is dropped only when the backup taken by the
 * conversion exists in var/backups ("<table>-<schema>-<Ymd>-*.jsonl.gz" of that day or the day before); without
 * it the table is kept and reported. Runs in the current tenant database.
 */
class OldTableCleanupService
{
    public const KEEP_DAYS = 7;
    private const NAME_PATTERN = '/^([a-z0-9_]+?)_old_(\d{8})(\d{6})?$/';

    public function __construct(
        private Connection $connection,
        private KernelInterface $kernel,
        private LoggerService $loggerService,
    ) {}

    /** @return array{schema: string, dropped: list<string>, kept: array<string, string>} */
    public function cleanup(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now');
        $schema = (string) $this->connection->fetchOne('SELECT DATABASE()');
        $tables = $this->connection->fetchFirstColumn(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '%\\_old\\_%'"
        );

        $dropped = [];
        $kept = [];
        foreach ($tables as $table) {
            $table = (string) $table;
            $decision = self::decide($table, $now, fn (string $base, string $date): bool => $this->hasBackup($base, $schema, $date));
            if ($decision === null) {
                continue;
            }
            if ($decision !== 'drop') {
                $kept[$table] = $decision;
                continue;
            }
            $this->connection->executeStatement(sprintf('DROP TABLE `%s`', $table));
            $dropped[] = $table;
            $this->loggerService->getLogger('maintenance')->info(sprintf('[cleanup_old_tables] db=%s | apagada %s (backup em var/backups)', $schema, $table));
        }
        foreach ($kept as $table => $reason) {
            if ($reason === 'sem backup') {
                $this->loggerService->getLogger('maintenance')->warning(sprintf('[cleanup_old_tables] db=%s | mantida %s: sem backup em var/backups', $schema, $table));
            }
        }

        return ['schema' => $schema, 'dropped' => $dropped, 'kept' => $kept];
    }

    /**
     * 'drop', a reason to keep, or null when the name is not "<table>_old_<Ymd>".
     *
     * @param callable(string, string): bool $hasBackup
     */
    public static function decide(string $table, \DateTimeImmutable $now, callable $hasBackup): ?string
    {
        if (preg_match(self::NAME_PATTERN, $table, $m) !== 1) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Ymd', $m[2]);
        if ($date === false || $date->format('Ymd') !== $m[2]) {
            return null;
        }
        if ($date > $now->setTime(0, 0)->modify(sprintf('-%d days', self::KEEP_DAYS))) {
            return 'menos de ' . self::KEEP_DAYS . ' dias';
        }

        return $hasBackup($m[1], $m[2]) ? 'drop' : 'sem backup';
    }

    private function hasBackup(string $base, string $schema, string $date): bool
    {
        $dir = $this->kernel->getProjectDir() . '/var/backups';
        $day = \DateTimeImmutable::createFromFormat('!Ymd', $date);
        foreach ([$date, $day->modify('-1 day')->format('Ymd')] as $d) {
            foreach (glob(sprintf('%s/%s-%s-%s-*.jsonl.gz', $dir, $base, $schema, $d)) ?: [] as $file) {
                if (is_file($file) && filesize($file) > 0) {
                    return true;
                }
            }
        }

        return false;
    }
}
