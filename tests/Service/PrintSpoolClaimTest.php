<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Doctrine\Extension\SpoolStaleClaimExtension;
use ControleOnline\Entity\Spool;
use ControleOnline\Entity\Status;
use ControleOnline\Service\Client\WebsocketClient;
use ControleOnline\Service\DeviceService;
use ControleOnline\Service\FileService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\PrintService;
use ControleOnline\Service\StatusService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Two devices (tablet and phone) pointing at the same printer ask for the same spool:
 * only one may print it (api-platform-common#200). The fake connection behaves like the
 * conditional UPDATE of MySQL: the row changes only when the WHERE still matches.
 */
class PrintSpoolClaimTest extends TestCase
{
    private const OPEN = 1;
    private const PRINTING = 2;

    /** @var array{status:int, at:?string, by:?string} */
    private array $row;

    protected function setUp(): void
    {
        $this->row = ['status' => self::OPEN, 'at' => null, 'by' => null];
    }

    private function statusWithId(int $id): Status
    {
        $status = $this->createMock(Status::class);
        $status->method('getId')->willReturn($id);
        return $status;
    }

    private function service(): PrintService
    {
        if (!class_exists(WebsocketClient::class)) {
            $this->markTestSkipped('WebsocketClient (websocket-server package) is not installed.');
        }

        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $p): int {
            $row = &$this->row;
            if (str_contains($sql, 'claimed_at < :limit')) { // stale release
                if ($row['status'] === $p['printing'] && ($row['at'] === null || $row['at'] < $p['limit'])) {
                    $row = ['status' => $p['open'], 'at' => null, 'by' => null];
                    return 1;
                }
                return 0;
            }
            if (str_contains($sql, 'SET status_id = :printing')) { // claim
                if ($row['status'] === $p['open']) {
                    $row = ['status' => $p['printing'], 'at' => $p['now'], 'by' => $p['by']];
                    return 1;
                }
                return 0;
            }
            if (str_contains($sql, 'SET claimed_at = :now')) { // same claimer retry
                if ($row['status'] === $p['printing'] && $row['by'] === $p['by']) {
                    $row['at'] = $p['now'];
                    return 1;
                }
                return 0;
            }
            if (str_contains($sql, 'SET status_id = :open')) { // release
                if ($row['status'] === $p['printing'] && $row['by'] === $p['by']) {
                    $row = ['status' => $p['open'], 'at' => null, 'by' => null];
                    return 1;
                }
                return 0;
            }
            return 0;
        });
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);

        $loggerService = $this->createMock(LoggerService::class);
        $loggerService->method('getLogger')->willReturn($this->createMock(LoggerInterface::class));
        $statusService = $this->createMock(StatusService::class);
        $statusService->method('discoveryStatus')->willReturnCallback(
            fn($real) => $this->statusWithId($real === 'printing' ? self::PRINTING : self::OPEN)
        );

        return new PrintService(
            $manager,
            $loggerService,
            $this->createMock(FileService::class),
            $statusService,
            $this->createMock(DeviceService::class),
            $this->createMock(TokenStorageInterface::class),
            $this->createMock(WebsocketClient::class)
        );
    }

    private function spool(): Spool
    {
        $spool = $this->createMock(Spool::class);
        $spool->method('getId')->willReturn(77);
        return $spool;
    }

    public function testOnlyOneOfTwoDevicesWinsTheSameSpool(): void
    {
        $service = $this->service();
        $spool = $this->spool();

        $tablet = $service->claimSpool($spool, '440');
        $phone = $service->claimSpool($spool, '450');

        self::assertTrue($tablet);
        self::assertFalse($phone, 'second device must get 409 and skip the print');
        self::assertSame(self::PRINTING, $this->row['status']);
        self::assertSame('440', $this->row['by']);
    }

    public function testManyClicksAndDevicesStillProduceASingleWinner(): void
    {
        $service = $this->service();
        $spool = $this->spool();
        $winners = 0;
        foreach (['440', '450', '450', '440', '460', '450'] as $device) {
            $winners += $service->claimSpool($spool, $device) ? 1 : 0;
        }
        // 440 may re-claim its own reservation (safe retry); nobody else ever does.
        self::assertSame('440', $this->row['by']);
        self::assertSame(2, $winners);
    }

    public function testSameDeviceRetryKeepsItsReservation(): void
    {
        $service = $this->service();
        $spool = $this->spool();
        self::assertTrue($service->claimSpool($spool, '440'));
        self::assertTrue($service->claimSpool($spool, '440'));
        self::assertFalse($service->claimSpool($spool, '450'));
    }

    public function testReleaseReturnsTheSpoolToTheQueueOnlyForTheOwner(): void
    {
        $service = $this->service();
        $spool = $this->spool();
        $service->claimSpool($spool, '440');

        self::assertFalse($service->releaseSpool($spool, '450'));
        self::assertSame(self::PRINTING, $this->row['status']);
        self::assertTrue($service->releaseSpool($spool, '440'));
        self::assertSame(self::OPEN, $this->row['status']);
        self::assertTrue($service->claimSpool($spool, '450'), 'after an error anyone may print again');
    }

    public function testStaleReservationGoesBackToOpen(): void
    {
        $service = $this->service();
        $spool = $this->spool();
        $service->claimSpool($spool, '440');

        $this->row['at'] = (new \DateTimeImmutable('-4 minutes'))->format('Y-m-d H:i:s');
        self::assertSame(1, $service->releaseStaleClaims());
        self::assertSame(self::OPEN, $this->row['status']);
    }

    public function testFreshReservationIsNotReleased(): void
    {
        $service = $this->service();
        $service->claimSpool($this->spool(), '440');

        self::assertSame(0, $service->releaseStaleClaims());
        self::assertSame(self::PRINTING, $this->row['status']);
    }

    public function testSpoolCollectionReadReleasesStaleClaims(): void
    {
        $printService = $this->createMock(PrintService::class);
        $printService->expects(self::once())->method('releaseStaleClaims');
        $extension = new SpoolStaleClaimExtension($printService);
        $qb = $this->createStub(\Doctrine\ORM\QueryBuilder::class);
        $gen = $this->createStub(\ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface::class);

        $extension->applyToCollection($qb, $gen, Spool::class);
        $extension->applyToCollection($qb, $gen, \ControleOnline\Entity\File::class);
    }
}
