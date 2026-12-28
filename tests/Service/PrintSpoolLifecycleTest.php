<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Entity\Device;
use ControleOnline\Entity\DeviceConfig;
use ControleOnline\Entity\File;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Spool;
use ControleOnline\Entity\Status;
use ControleOnline\Service\Client\WebsocketClient;
use ControleOnline\Service\DeviceService;
use ControleOnline\Service\FileService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\PrintService;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/** Print request answered at once: pending spool, filled by the worker, or error (api-platform-common#196). */
class PrintSpoolLifecycleTest extends TestCase
{
    /** @var array<string, Status> */
    private array $statuses = [];

    private function spoolStatus(string $name): Status
    {
        return $this->statuses[$name] ??= $this->createMock(Status::class);
    }

    private function service(Device $printer, ?WebsocketClient $websocket = null, ?FileService $fileService = null): PrintService
    {
        if (!class_exists(WebsocketClient::class)) {
            $this->markTestSkipped('WebsocketClient (websocket-server package) is not installed.');
        }

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturnCallback(
            static fn(array $criteria) => $criteria['device'] === 'AA:BB' ? $printer : null
        );
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);

        $loggerService = $this->createMock(LoggerService::class);
        $loggerService->method('getLogger')->willReturn($this->createMock(LoggerInterface::class));

        $statusService = $this->createMock(StatusService::class);
        $statusService->method('discoveryStatus')->willReturnCallback(
            fn($realStatus, $name, $context) => $this->spoolStatus($context . ':' . $realStatus . ':' . $name)
        );

        $fileService ??= $this->createMock(FileService::class);
        if ($fileService instanceof \PHPUnit\Framework\MockObject\MockObject) {
            $fileService->method('addFile')->willReturn($this->createMock(File::class));
        }

        $config = $this->createMock(DeviceConfig::class);
        $config->method('getType')->willReturn('PRINT');
        $config->method('getConfigs')->willReturn([]);
        $deviceService = $this->createMock(DeviceService::class);
        $deviceService->method('findDeviceConfigs')->willReturn([$config]);
        $deviceService->method('findDeviceConfig')->willReturn($config);

        return new PrintService(
            $manager,
            $loggerService,
            $fileService,
            $statusService,
            $deviceService,
            $this->createMock(TokenStorageInterface::class),
            $websocket ?? $this->createMock(WebsocketClient::class)
        );
    }

    private function printer(): Device
    {
        $device = $this->createMock(Device::class);
        $device->method('getDevice')->willReturn('AA:BB');
        $device->method('getId')->willReturn(10);

        return $device;
    }

    public function testRequestCreatesAPendingSpoolWithNoContentAndPrintsNothingYet(): void
    {
        $websocket = $this->createMock(WebsocketClient::class);
        $websocket->expects(self::never())->method('push');
        $fileService = $this->createMock(FileService::class);
        $fileService->expects(self::once())->method('addFile')
            ->with(self::anything(), '', 'print', 'print', 'text', 'txt')
            ->willReturn($this->createMock(File::class));

        $spool = $this->service($this->printer(), $websocket, $fileService)
            ->createPendingRawSpool('AA:BB', $this->createMock(People::class));

        self::assertSame($this->spoolStatus('print:pending:pending'), $spool->getStatus());
    }

    public function testWorkerFillsThePendingSpoolOpensItAndTellsTheDevice(): void
    {
        $printer = $this->printer();
        $websocket = $this->createMock(WebsocketClient::class);
        $websocket->expects(self::once())->method('push')->with(
            $printer,
            self::callback(static fn(string $json): bool => json_decode($json, true)['raw'] === true)
        );
        $service = $this->service($printer, $websocket);

        $file = $this->createMock(File::class);
        $file->expects(self::once())->method('setContent')->with(base64_encode("\x1b@label"));
        $spool = new Spool();
        $spool->setDevice($printer);
        $spool->setFile($file);
        $spool->setStatus($this->spoolStatus('print:pending:pending'));

        $service->fillRawSpool($spool, $this->createMock(People::class), base64_encode("\x1b@label"));

        self::assertSame($this->spoolStatus('print:open:open'), $spool->getStatus());
    }

    public function testFailedJobStaysInTheQueueAsErrorAndIsNotOpen(): void
    {
        $service = $this->service($this->printer());
        $spool = new Spool();
        $spool->setStatus($this->spoolStatus('print:pending:pending'));

        $service->failSpool($spool);

        self::assertSame($this->spoolStatus('print:pending:error'), $spool->getStatus());
    }

    public function testPendingSpoolRefusesADeviceThatIsNotAPrinter(): void
    {
        $this->expectExceptionMessage('Printer device not found.');
        $this->service($this->printer())->createPendingRawSpool('XX', $this->createMock(People::class));
    }

    public function testEmptyJobNeverOpensTheSpool(): void
    {
        $spool = new Spool();
        $spool->setStatus($this->spoolStatus('print:pending:pending'));

        $this->expectException(\InvalidArgumentException::class);
        try {
            $this->service($this->printer())->fillRawSpool($spool, $this->createMock(People::class), '');
        } finally {
            self::assertSame($this->spoolStatus('print:pending:pending'), $spool->getStatus());
        }
    }
}
