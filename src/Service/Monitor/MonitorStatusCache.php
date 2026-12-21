<?php

namespace ControleOnline\Service\Monitor;

use Doctrine\DBAL\Connection;

/**
 * Short cache of the /monitor/status document in the system `log` table (type `monitor`), one row per
 * permission scope (`class` = public | full). The public row only ever holds the already filtered public view,
 * so a cache read can never leak a private item. Writing a scope removes its older rows: the table keeps at most
 * one row per scope.
 */
class MonitorStatusCache
{
    public const TYPE = 'monitor';
    public const ACTION = 'status_cache';

    public function __construct(private Connection $connection)
    {
    }

    /** @return array{cachedAt: int, body: array<string, mixed>}|null */
    public function read(string $scope): ?array
    {
        $raw = $this->connection->fetchOne(
            'SELECT object FROM log WHERE type = ? AND action = ? AND class = ? ORDER BY id DESC LIMIT 1',
            [self::TYPE, self::ACTION, $scope]
        );
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !is_int($data['cachedAt'] ?? null) || !is_array($data['body'] ?? null)) {
            return null;
        }

        return ['cachedAt' => $data['cachedAt'], 'body' => $data['body']];
    }

    /** @param array<string, mixed> $body */
    public function write(string $scope, array $body, int $now): void
    {
        $this->connection->insert('log', [
            'type' => self::TYPE,
            'action' => self::ACTION,
            'class' => $scope,
            'object' => json_encode(['cachedAt' => $now, 'body' => $body], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $id = (int) $this->connection->lastInsertId();
        if ($id > 0) {
            $this->connection->executeStatement(
                'DELETE FROM log WHERE type = ? AND action = ? AND class = ? AND id < ?',
                [self::TYPE, self::ACTION, $scope, $id]
            );
        }
    }
}
