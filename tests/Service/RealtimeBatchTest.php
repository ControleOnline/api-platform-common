<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\RealtimeBatch;
use PHPUnit\Framework\TestCase;

class RealtimeBatchTest extends TestCase
{
    private array $sent = [];

    protected function setUp(): void
    {
        RealtimeBatch::reset();
        $this->sent = [];
    }

    protected function tearDown(): void
    {
        RealtimeBatch::reset();
    }

    private function flusher(): callable
    {
        return function (mixed $device, string $message): void {
            $this->sent[] = [$device, json_decode($message, true)];
        };
    }

    private static function orderEvent(string $event, int $order, string $status = 'paid'): string
    {
        return json_encode([[
            'store' => 'orders',
            'event' => $event,
            'company' => 1,
            'order' => $order,
            'realStatus' => 'open',
            'status' => $status,
            'sentAt' => '2026-12-16T03:00:0' . ($order % 10) . '-03:00',
        ]]);
    }

    public function testOutsideBatchNothingIsDeferred(): void
    {
        self::assertFalse(RealtimeBatch::defer('d1', 'device-1', self::orderEvent('order.updated', 10), $this->flusher()));
        self::assertSame([], $this->sent);
    }

    public function testOrderEventsOfABatchBecomeOneMessagePerDevice(): void
    {
        RealtimeBatch::run(function (): void {
            foreach ([10, 11, 12] as $order) {
                self::assertTrue(RealtimeBatch::defer('d1', 'device-1', self::orderEvent('order.created', $order), $this->flusher(), 1000));
                self::assertTrue(RealtimeBatch::defer('d1', 'device-1', self::orderEvent('order.updated', $order), $this->flusher(), 1000));
                // Same order saved again with no change: deduplicated.
                RealtimeBatch::defer('d1', 'device-1', self::orderEvent('order.updated', $order), $this->flusher(), 1000);
            }
            RealtimeBatch::defer('d2', 'device-2', self::orderEvent('order.updated', 10), $this->flusher(), 1000);
            self::assertSame([], $this->sent, 'nothing is sent before the batch ends');
        });

        self::assertCount(2, $this->sent);
        [$device, $events] = $this->sent[0];
        self::assertSame('device-1', $device);
        self::assertCount(1, $events);
        self::assertSame('orders', $events[0]['store']);
        self::assertSame(RealtimeBatch::BATCH_EVENT, $events[0]['event']);
        self::assertSame(1, $events[0]['company']);
        self::assertSame(6, $events[0]['count']);
        self::assertSame(['order.created' => 3, 'order.updated' => 3], $events[0]['events']);
        self::assertSame([10, 11, 12], $events[0]['orders']);

        // A single event is delivered unchanged.
        [$device, $events] = $this->sent[1];
        self::assertSame('device-2', $device);
        self::assertSame('order.updated', $events[0]['event']);
        self::assertSame(10, $events[0]['order']);
    }

    public function testOtherEventsAreNotDeferred(): void
    {
        RealtimeBatch::begin();
        self::assertFalse(RealtimeBatch::defer('d1', 'device-1', json_encode(['action' => 'print', 'store' => 'print']), $this->flusher()));
        self::assertFalse(RealtimeBatch::defer('d1', 'device-1', json_encode([['store' => 'orders', 'event' => 'store.opened']]), $this->flusher()));
        self::assertFalse(RealtimeBatch::defer('d1', 'device-1', 'not json', $this->flusher()));
        RealtimeBatch::end();
        self::assertSame([], $this->sent);
    }

    public function testNestedScopesFlushOnlyAtTheOutermostEnd(): void
    {
        RealtimeBatch::begin();
        RealtimeBatch::run(fn () => RealtimeBatch::defer('d1', 'device-1', self::orderEvent('order.updated', 10), $this->flusher(), 1000));
        self::assertSame([], $this->sent);
        self::assertSame(1, RealtimeBatch::pendingCount());
        RealtimeBatch::end();
        self::assertCount(1, $this->sent);
        self::assertFalse(RealtimeBatch::isActive());
    }

    public function testLongBatchesFlushPeriodically(): void
    {
        RealtimeBatch::begin();
        RealtimeBatch::defer('d1', 'device-1', self::orderEvent('order.updated', 10), $this->flusher(), 1000);
        RealtimeBatch::defer('d1', 'device-1', self::orderEvent('order.updated', 11), $this->flusher(), 1000 + RealtimeBatch::FLUSH_SECONDS);
        self::assertCount(1, $this->sent, 'flushed after FLUSH_SECONDS');
        self::assertSame(0, RealtimeBatch::pendingCount());
        RealtimeBatch::end();
        self::assertCount(1, $this->sent);
    }

    public function testTheFlusherSendsDirectlyEvenInsideAnOpenScope(): void
    {
        $flusher = function (mixed $device, string $message) use (&$flusher): void {
            // The sender calls defer again (as IntegrationService does): it must not be kept a second time.
            self::assertFalse(RealtimeBatch::defer('d1', $device, $message, $flusher));
            $this->sent[] = [$device, json_decode($message, true)];
        };
        RealtimeBatch::run(fn () => RealtimeBatch::defer('d1', 'device-1', self::orderEvent('order.updated', 10), $flusher, 1000));
        self::assertCount(1, $this->sent);
    }

    public function testTheScopeEndsWhenTheJobFails(): void
    {
        try {
            RealtimeBatch::run(function (): void {
                RealtimeBatch::defer('d1', 'device-1', self::orderEvent('order.updated', 10), $this->flusher(), 1000);
                throw new \RuntimeException('job failed');
            });
            self::fail('exception expected');
        } catch (\RuntimeException) {
        }
        self::assertFalse(RealtimeBatch::isActive());
        self::assertCount(1, $this->sent, 'events of the work already done are still delivered');
    }
}
