<?php

namespace ControleOnline\Service;

/**
 * Batch scope for realtime (websocket) events (api-platform-common#135).
 *
 * Worker jobs (import:start) and maintenance routines save many orders in a row; each save would queue one
 * websocket event per device. Inside this scope the order refresh events are kept per device and sent once,
 * grouped per store and company, when the scope ends or every FLUSH_SECONDS during a long job. A group with a
 * single event is sent unchanged; a group with more becomes one BATCH_EVENT with the counts. Any other event
 * (print, alert, conversation) is not collapsible and is sent at once by the caller.
 *
 * The screens reload their store on any message of their company, so one grouped event still refreshes them,
 * and devices do not get one notification per imported order.
 *
 * Manager push notifications (api-platform-common#139) are kept per company until the outermost scope ends,
 * never flushed halfway, so a batch sends at most one push per company. A scope marked historical (backfill of
 * old orders) sends none.
 */
final class RealtimeBatch
{
    public const FLUSH_SECONDS = 30;
    public const COLLAPSIBLE_EVENTS = ['order.created', 'order.updated'];
    public const BATCH_EVENT = 'batch.updated';
    private const MAX_IDS = 50;

    private static int $depth = 0;
    private static bool $flushing = false;
    private static ?int $since = null;
    /** @var array<string, array{device: mixed, messages: list<string>}> */
    private static array $pending = [];
    /** @var callable|null */
    private static $flusher = null;
    private static bool $historical = false;
    /** @var array<string, array{target: mixed, messages: list<string>}> */
    private static array $pushes = [];
    /** @var callable|null */
    private static $pushFlusher = null;

    /** Runs $fn inside a batch scope; the kept events are sent when the outermost scope ends. */
    public static function run(callable $fn): mixed
    {
        self::begin();
        try {
            return $fn();
        } finally {
            self::end();
        }
    }

    public static function begin(): void
    {
        self::$depth++;
    }

    public static function end(): void
    {
        if (self::$depth === 0) {
            return;
        }
        self::$depth--;
        if (self::$depth === 0) {
            try {
                self::flush();
            } finally {
                self::flushPushes();
                self::$historical = false;
            }
        }
    }

    /** Marks the open batch as historical (old orders): its manager pushes are dropped. */
    public static function markHistorical(): void
    {
        if (self::$depth > 0) {
            self::$historical = true;
        }
    }

    public static function isHistorical(): bool
    {
        return self::$depth > 0 && self::$historical;
    }

    /**
     * Keeps a manager push $message for $key (company) until the outermost scope ends. Returns false when no batch
     * is open (send it now). $flusher(mixed $target, list<string> $messages) sends the kept pushes of one key.
     */
    public static function deferPush(string $key, mixed $target, string $message, callable $flusher): bool
    {
        if (!self::isActive()) {
            return false;
        }
        if (self::$historical) {
            return true;
        }

        self::$pushes[$key] ??= ['target' => $target, 'messages' => []];
        self::$pushes[$key]['messages'][] = $message;
        self::$pushFlusher = $flusher;

        return true;
    }

    /** Sends the kept manager pushes, one call per key. Returns how many keys were sent. */
    private static function flushPushes(): int
    {
        $pushes = self::$pushes;
        $flusher = self::$pushFlusher;
        self::$pushes = [];
        if ($pushes === [] || !is_callable($flusher)) {
            return 0;
        }

        self::$flushing = true;
        try {
            foreach ($pushes as $entry) {
                $flusher($entry['target'], $entry['messages']);
            }
        } finally {
            self::$flushing = false;
        }

        return count($pushes);
    }

    public static function isActive(): bool
    {
        return self::$depth > 0 && !self::$flushing;
    }

    /**
     * Keeps $message for $device when a batch is open and the message only carries collapsible events.
     * $flusher(mixed $device, string $message) sends a grouped message. Returns false when the caller must send
     * the message itself.
     */
    public static function defer(string $deviceKey, mixed $device, string $message, callable $flusher, ?int $now = null): bool
    {
        if (!self::isActive() || !self::isCollapsible($message)) {
            return false;
        }

        $now ??= time();
        self::$pending[$deviceKey] ??= ['device' => $device, 'messages' => []];
        self::$pending[$deviceKey]['messages'][] = $message;
        self::$flusher = $flusher;
        self::$since ??= $now;

        if ($now - self::$since >= self::FLUSH_SECONDS) {
            self::flush();
        }

        return true;
    }

    /** Sends the kept events now. Returns how many messages were sent. */
    public static function flush(): int
    {
        $pending = self::$pending;
        $flusher = self::$flusher;
        self::$pending = [];
        self::$since = null;
        if ($pending === [] || !is_callable($flusher)) {
            return 0;
        }

        $sent = 0;
        self::$flushing = true;
        try {
            foreach ($pending as $entry) {
                foreach (self::collapse($entry['messages']) as $message) {
                    $flusher($entry['device'], $message);
                    $sent++;
                }
            }
        } finally {
            self::$flushing = false;
        }

        return $sent;
    }

    /** Pending messages per device, for status and tests. */
    public static function pendingCount(): int
    {
        return array_sum(array_map(static fn (array $entry): int => count($entry['messages']), self::$pending));
    }

    /** Drops the scope and the kept events (tests). */
    public static function reset(): void
    {
        self::$depth = 0;
        self::$flushing = false;
        self::$since = null;
        self::$pending = [];
        self::$flusher = null;
        self::$historical = false;
        self::$pushes = [];
        self::$pushFlusher = null;
    }

    public static function isCollapsible(string $message): bool
    {
        $events = self::decodeEvents($message);
        if ($events === []) {
            return false;
        }

        foreach ($events as $event) {
            if (
                trim((string) ($event['store'] ?? '')) === ''
                || !in_array((string) ($event['event'] ?? ''), self::COLLAPSIBLE_EVENTS, true)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Groups the events of the messages kept for one device into a single message.
     *
     * @param list<string> $messages
     * @return list<string>
     */
    public static function collapse(array $messages): array
    {
        $groups = [];
        foreach ($messages as $message) {
            foreach (self::decodeEvents($message) as $event) {
                $company = (string) ($event['companyId'] ?? $event['company'] ?? '');
                $key = strtolower(trim((string) $event['store'])) . '|' . $company;
                $fingerprint = self::fingerprint($event);
                // The last version of a repeated event wins (same order and status saved twice).
                unset($groups[$key][$fingerprint]);
                $groups[$key][$fingerprint] = $event;
            }
        }

        $events = [];
        foreach ($groups as $group) {
            $group = array_values($group);
            if (count($group) === 1) {
                $events[] = $group[0];
                continue;
            }
            $events[] = self::summarize($group);
        }

        if ($events === []) {
            return [];
        }

        $payload = json_encode($events, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $payload === false ? [] : [$payload];
    }

    private static function summarize(array $group): array
    {
        $first = $group[0];
        $counts = [];
        $ids = [];
        foreach ($group as $event) {
            $name = (string) $event['event'];
            $counts[$name] = ($counts[$name] ?? 0) + 1;
            $id = $event['order'] ?? null;
            if ($id !== null && $id !== '' && count($ids) < self::MAX_IDS) {
                $ids[(string) $id] = $id;
            }
        }

        $summary = [
            'store' => $first['store'],
            'event' => self::BATCH_EVENT,
        ];
        foreach (['company', 'companyId', 'provider'] as $field) {
            if (array_key_exists($field, $first)) {
                $summary[$field] = $first[$field];
            }
        }
        $summary['count'] = count($group);
        $summary['events'] = $counts;
        if ($ids !== []) {
            $summary['orders'] = array_values($ids);
        }
        $summary['sentAt'] = date(DATE_ATOM);

        return $summary;
    }

    private static function fingerprint(array $event): string
    {
        unset($event['sentAt']);
        ksort($event);

        return (string) json_encode($event);
    }

    /** @return list<array<string, mixed>> */
    private static function decodeEvents(string $message): array
    {
        $decoded = json_decode($message, true);
        if (!is_array($decoded) || $decoded === []) {
            return [];
        }
        $events = array_is_list($decoded) ? $decoded : [$decoded];
        foreach ($events as $event) {
            if (!is_array($event) || !isset($event['store'], $event['event'])) {
                return [];
            }
        }

        return $events;
    }
}
