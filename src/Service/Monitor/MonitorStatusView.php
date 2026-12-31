<?php

namespace ControleOnline\Service\Monitor;

/**
 * Pure transformation (no I/O) of the C3PO status document into the /monitor/status contract of our API
 * (app-community#2056).
 *
 * Visibility rule: an item is public only when C3PO marks it explicitly (`public: true` or
 * `visibility: "public"`); anything else is private. The public view is a whitelist: friendly name, state,
 * 30-day history and incident times. Never IP, port, version, host, error text or customer name.
 * Only the full view (superadmin) receives `visibility` and `tech`.
 */
final class MonitorStatusView
{
    public const OK = 'ok';
    public const DEGRADED = 'degraded';
    public const DOWN = 'down';
    public const UNKNOWN = 'unknown';

    public const HISTORY_DAYS = 30;
    private const NAME_MAX = 80;
    private const TECH_KEYS = ['host', 'version', 'latency_ms'];

    private const STATUS_ALIASES = [
        'ok' => self::OK, 'up' => self::OK, 'operational' => self::OK, 'funcionando' => self::OK,
        'degradado' => self::DEGRADED, 'degraded' => self::DEGRADED, 'warning' => self::DEGRADED, 'instavel' => self::DEGRADED,
        'fora' => self::DOWN, 'down' => self::DOWN, 'critical' => self::DOWN, 'offline' => self::DOWN,
    ];

    /**
     * @param array<string, mixed> $source decoded C3PO document
     *
     * @return array<string, mixed>
     */
    public static function build(array $source, bool $full, int $now): array
    {
        $services = [];
        $visibleKeys = [];
        $n = 0;
        foreach (self::listOf($source['services'] ?? null) as $item) {
            ++$n;
            $public = self::isPublic($item);
            if (!$full && !$public) {
                continue;
            }

            // Neutral labels count only visible items, so the public view does not reveal how many are private.
            $name = self::friendlyName($item['name'] ?? null, count($services) + 1);
            $key = self::serviceKey($item, $n);
            $visibleKeys[$key] = ['name' => $name, 'public' => $public];

            $service = [
                'name' => $name,
                'status' => self::status($item['status'] ?? null),
                'days' => self::days($item['days'] ?? null),
                'lastCheckAt' => self::time($item['last_check_at'] ?? $item['lastCheckAt'] ?? null),
            ];
            if ($full) {
                $service['visibility'] = $public ? 'public' : 'private';
                $service['tech'] = self::tech($item);
            }
            $services[] = $service;
        }

        usort($services, static fn (array $a, array $b) => [self::rank($a['status']), $a['name']] <=> [self::rank($b['status']), $b['name']]);

        return [
            'readAt' => self::time($source['generated_at'] ?? $source['read_at'] ?? $source['readAt'] ?? null) ?? date(DATE_ATOM, $now),
            'stale' => false,
            'scope' => $full ? 'full' : 'public',
            'overall' => self::overall(array_column($services, 'status')),
            'services' => $services,
            'incidents' => self::incidents($source, $visibleKeys, $full, $now),
        ];
    }

    /**
     * Incidents come from `incidents[]` when C3PO sends it; older C3PO versions only send `last_incident_at`
     * per service, which becomes a single incident (ongoing while the service is down).
     *
     * @param array<string, mixed> $source
     * @param array<string, array{name: string, public: bool}> $visibleKeys
     *
     * @return list<array<string, mixed>>
     */
    private static function incidents(array $source, array $visibleKeys, bool $full, int $now): array
    {
        $raw = [];
        if (is_array($source['incidents'] ?? null)) {
            foreach (self::listOf($source['incidents']) as $item) {
                $raw[] = [
                    'key' => (string) ($item['service_id'] ?? $item['service'] ?? ''),
                    'startedAt' => self::time($item['started_at'] ?? $item['opened_at'] ?? null),
                    'endedAt' => self::time($item['ended_at'] ?? $item['recovered_at'] ?? null),
                ];
            }
        } else {
            $n = 0;
            foreach (self::listOf($source['services'] ?? null) as $item) {
                ++$n;
                $started = self::time($item['last_incident_at'] ?? null);
                if (null === $started) {
                    continue;
                }
                $down = self::DOWN === self::status($item['status'] ?? null);
                $raw[] = [
                    'key' => self::serviceKey($item, $n),
                    'startedAt' => $started,
                    // Resolved but C3PO did not say when: keep the end unknown instead of inventing a duration.
                    'endedAt' => $down ? null : self::time($item['recovered_at'] ?? null),
                    'resolved' => !$down,
                ];
            }
        }

        $since = $now - self::HISTORY_DAYS * 86400;
        $out = [];
        foreach ($raw as $incident) {
            $service = $visibleKeys[$incident['key']] ?? null;
            if (null === $service || null === $incident['startedAt'] || strtotime($incident['startedAt']) < $since) {
                continue;
            }
            $row = [
                'service' => $service['name'],
                'startedAt' => $incident['startedAt'],
                'endedAt' => $incident['endedAt'],
                'ongoing' => null === $incident['endedAt'] && !($incident['resolved'] ?? false),
            ];
            if ($full) {
                $row['visibility'] = $service['public'] ? 'public' : 'private';
            }
            $out[] = $row;
        }
        usort($out, static fn (array $a, array $b) => strcmp($b['startedAt'], $a['startedAt']));

        return $out;
    }

    /** @param array<string, mixed> $item */
    private static function isPublic(array $item): bool
    {
        return true === ($item['public'] ?? null) || 'public' === ($item['visibility'] ?? null);
    }

    /** @param array<string, mixed> $item */
    private static function serviceKey(array $item, int $n): string
    {
        $id = $item['id'] ?? $item['service_id'] ?? $item['name'] ?? null;

        return is_scalar($id) && '' !== trim((string) $id) ? (string) $id : '#' . $n;
    }

    public static function status(mixed $value): string
    {
        $key = strtr(strtolower(trim((string) (is_scalar($value) ? $value : ''))), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);

        return self::STATUS_ALIASES[$key] ?? self::UNKNOWN;
    }

    /** @return list<string> */
    private static function days(mixed $days): array
    {
        if (!is_array($days)) {
            return [];
        }

        return array_map(self::status(...), array_slice(array_values($days), -self::HISTORY_DAYS));
    }

    /**
     * Technical details for superadmin only; scalar whitelisted keys, never nested data.
     *
     * @param array<string, mixed> $item
     *
     * @return array<string, scalar>
     */
    private static function tech(array $item): array
    {
        $source = is_array($item['tech'] ?? null) ? $item['tech'] : $item;
        $tech = [];
        foreach (self::TECH_KEYS as $key) {
            if (isset($source[$key]) && is_scalar($source[$key])) {
                $tech[$key] = $source[$key];
            }
        }

        return $tech;
    }

    /** A name that looks like a URL, address or e-mail may leak infrastructure: use a neutral label. */
    public static function friendlyName(mixed $name, int $n): string
    {
        $name = trim(is_scalar($name) ? (string) $name : '');
        if ('' === $name || preg_match('~://|@|\d{1,3}(\.\d{1,3}){3}|^[\w-]+(\.[\w-]+)+(:\d+)?(/|$)|:\d{2,5}\b~', $name)) {
            return 'Serviço ' . $n;
        }

        return mb_substr($name, 0, self::NAME_MAX);
    }

    /** @param list<string> $states */
    private static function overall(array $states): string
    {
        return match (true) {
            [] === $states => self::UNKNOWN,
            in_array(self::DOWN, $states, true) => self::DOWN,
            in_array(self::DEGRADED, $states, true) => self::DEGRADED,
            in_array(self::OK, $states, true) => self::OK,
            default => self::UNKNOWN,
        };
    }

    private static function rank(string $status): int
    {
        return [self::DOWN => 0, self::DEGRADED => 1, self::UNKNOWN => 2, self::OK => 3][$status] ?? 2;
    }

    private static function time(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            return date(DATE_ATOM, (int) $value);
        }
        if (is_string($value) && '' !== trim($value)) {
            $ts = strtotime($value);

            return false === $ts ? null : date(DATE_ATOM, $ts);
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private static function listOf(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
