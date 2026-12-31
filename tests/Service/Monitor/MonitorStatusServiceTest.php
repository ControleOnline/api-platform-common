<?php

namespace ControleOnline\Common\Tests\Service\Monitor;

use ControleOnline\Service\Monitor\MonitorStatusCache;
use ControleOnline\Service\Monitor\MonitorStatusService;
use ControleOnline\Service\Monitor\MonitorStatusSource;
use ControleOnline\Service\Monitor\MonitorStatusView;
use PHPUnit\Framework\TestCase;

class MonitorStatusServiceTest extends TestCase
{
    private const NOW = 1797840000; // 2026-12-21T00:00:00Z

    /** @return array<string, mixed> */
    private static function document(): array
    {
        return [
            'generated_at' => '2026-12-20T23:58:00+00:00',
            'services' => [
                ['id' => 'site', 'name' => 'Site e loja', 'status' => 'ok', 'public' => true, 'days' => array_fill(0, 30, 'ok'), 'host' => '10.0.0.5', 'version' => '1.2.3'],
                ['id' => 'erp', 'name' => 'Banco do cliente Fulano', 'status' => 'fora', 'host' => 'db.internal:5432', 'latency_ms' => 900],
                ['id' => 'pay', 'name' => 'https://pay.internal:8443/health', 'status' => 'degradado', 'visibility' => 'public', 'error' => 'SQLSTATE timeout 10.0.0.9'],
            ],
            'incidents' => [
                ['service_id' => 'site', 'started_at' => '2026-12-19T10:00:00+00:00', 'ended_at' => '2026-12-19T10:12:00+00:00'],
                ['service_id' => 'erp', 'started_at' => '2026-12-20T22:00:00+00:00', 'ended_at' => null],
                ['service_id' => 'site', 'started_at' => '2026-10-01T10:00:00+00:00', 'ended_at' => '2026-10-01T11:00:00+00:00'],
            ],
        ];
    }

    public function testVisitorReceivesOnlyExplicitPublicItemsWithoutSensitiveData(): void
    {
        $body = MonitorStatusView::build(self::document(), false, self::NOW);

        self::assertSame('public', $body['scope']);
        self::assertSame(['Serviço 2', 'Site e loja'], array_column($body['services'], 'name'));
        self::assertSame('degraded', $body['overall'], 'private outage must not change the public summary');
        self::assertCount(1, $body['incidents'], 'private and >30-day incidents are dropped');
        self::assertSame(12 * 60, strtotime($body['incidents'][0]['endedAt']) - strtotime($body['incidents'][0]['startedAt']));

        $json = json_encode($body);
        foreach (['10.0.0', 'internal', '5432', '8443', '1.2.3', 'SQLSTATE', 'Fulano', 'visibility', 'tech', 'host'] as $leak) {
            self::assertStringNotContainsString($leak, $json, "public view leaked: $leak");
        }
    }

    public function testSuperadminReceivesEveryItemWithVisibilityAndTech(): void
    {
        $body = MonitorStatusView::build(self::document(), true, self::NOW);

        self::assertSame('full', $body['scope']);
        self::assertSame('down', $body['overall']);
        self::assertCount(3, $body['services']);
        $erp = $body['services'][0];
        self::assertSame(['down', 'private'], [$erp['status'], $erp['visibility']]);
        self::assertSame(['host' => 'db.internal:5432', 'latency_ms' => 900], $erp['tech']);
        self::assertTrue($body['incidents'][0]['ongoing']);
        self::assertStringNotContainsString('SQLSTATE', json_encode($body), 'error text never leaves the API');
    }

    public function testItemsWithoutMarkAreTreatedAsPrivate(): void
    {
        $body = MonitorStatusView::build(['services' => [['name' => 'A', 'status' => 'ok'], ['name' => 'B', 'status' => 'ok', 'public' => 'yes']]], false, self::NOW);

        self::assertSame([], $body['services']);
        self::assertSame('unknown', $body['overall']);
    }

    public function testLegacyDocumentDerivesIncidentFromLastIncidentAt(): void
    {
        $body = MonitorStatusView::build(['services' => [
            ['name' => 'API', 'status' => 'fora', 'public' => true, 'last_incident_at' => self::NOW - 600],
            ['name' => 'Site', 'status' => 'ok', 'public' => true, 'last_incident_at' => self::NOW - 7200],
        ]], false, self::NOW);

        self::assertSame([true, false], array_column($body['incidents'], 'ongoing'));
        self::assertNull($body['incidents'][1]['endedAt'], 'unknown end is not invented');
    }

    public function testFreshCacheDoesNotCallC3po(): void
    {
        $cache = $this->cache(['cachedAt' => self::NOW - 30, 'body' => ['scope' => 'public', 'services' => []]]);
        $source = $this->createMock(MonitorStatusSource::class);
        $source->expects(self::never())->method('fetch');
        $cache->expects(self::never())->method('write');

        $body = (new MonitorStatusService($source, $cache))->get(false, self::NOW);

        self::assertSame('public', $body['scope']);
    }

    public function testExpiredCacheRefreshesFromC3poAndStoresPerScope(): void
    {
        $cache = $this->cache(['cachedAt' => self::NOW - 61, 'body' => ['scope' => 'full']], 'full');
        $source = $this->createMock(MonitorStatusSource::class);
        $source->expects(self::once())->method('fetch')->willReturn(self::document());
        $cache->expects(self::once())->method('write')
            ->with('full', self::callback(static fn (array $b) => false === $b['stale'] && 3 === count($b['services'])), self::NOW);

        $body = (new MonitorStatusService($source, $cache))->get(true, self::NOW);

        self::assertFalse($body['stale']);
    }

    public function testC3poDownServesLastReadingMarkedStale(): void
    {
        $last = MonitorStatusView::build(self::document(), false, self::NOW - 3600);
        $cache = $this->cache(['cachedAt' => self::NOW - 3600, 'body' => $last]);
        $source = $this->createStub(MonitorStatusSource::class);
        $source->method('fetch')->willReturn(null);
        $cache->expects(self::once())->method('write')
            ->with('public', self::callback(static fn (array $b) => true === $b['stale']), self::NOW);

        $body = (new MonitorStatusService($source, $cache))->get(false, self::NOW);

        self::assertTrue($body['stale']);
        self::assertSame($last['readAt'], $body['readAt'], 'keeps the time of the real reading');
    }

    public function testC3poDownWithoutAnyReadingReturnsNull(): void
    {
        $source = $this->createStub(MonitorStatusSource::class);
        $source->method('fetch')->willReturn(null);

        self::assertNull((new MonitorStatusService($source, $this->cache(null)))->get(false, self::NOW));
    }

    public function testSourceResolvesAddressOnlyFromServerEnvironment(): void
    {
        self::assertSame('https://c3po.example.com/monitor/status', (new MonitorStatusSource(['HEALTHCHECK_MONITORS' => 'https://c3po.example.com/, https://r2d2.example.com']))->url());
        self::assertSame('https://x.example.com/s', (new MonitorStatusSource(['MONITOR_STATUS_URL' => 'https://x.example.com/s', 'HEALTHCHECK_MONITORS' => 'https://c3po.example.com']))->url());
        self::assertNull((new MonitorStatusSource(['MONITOR_STATUS_URL' => 'file:///etc/passwd']))->url());
        self::assertNull((new MonitorStatusSource([]))->fetch());
    }

    /** @param array<string, mixed>|null $row */
    private function cache(?array $row, string $scope = 'public'): MonitorStatusCache
    {
        $cache = $this->createMock(MonitorStatusCache::class);
        $cache->method('read')->with($scope)->willReturn($row);

        return $cache;
    }
}
