<?php

namespace ControleOnline\Service\Monitor;

/**
 * GET /monitor/status of our API (app-community#2056): screen -> our API -> C3PO.
 *
 * - Fresh cache (< CACHE_SECONDS) answers without calling C3PO, so repeated page loads do not query it each time.
 * - When C3PO fails, the last reading is served with `stale: true` and its original `readAt` (never "all good"),
 *   and that stale answer is cached too, so a C3PO outage does not make every request wait for the timeout.
 * - Without any previous reading the answer is `null` (the controller turns it into 503).
 */
class MonitorStatusService
{
    public const CACHE_SECONDS = 60;
    public const SCOPE_PUBLIC = 'public';
    public const SCOPE_FULL = 'full';

    public function __construct(
        private MonitorStatusSource $source,
        private MonitorStatusCache $cache,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function get(bool $full, ?int $now = null): ?array
    {
        $now ??= time();
        $scope = $full ? self::SCOPE_FULL : self::SCOPE_PUBLIC;

        $cached = $this->cache->read($scope);
        $age = null === $cached ? null : $now - $cached['cachedAt'];
        if (null !== $age && $age >= 0 && $age < self::CACHE_SECONDS) {
            return $cached['body'];
        }

        $document = $this->source->fetch();
        if (null !== $document) {
            $body = MonitorStatusView::build($document, $full, $now);
            $this->cache->write($scope, $body, $now);

            return $body;
        }

        if (null === $cached) {
            return null;
        }

        $body = $cached['body'];
        $body['stale'] = true;
        $this->cache->write($scope, $body, $now);

        return $body;
    }
}
