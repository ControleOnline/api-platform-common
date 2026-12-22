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

/** Raw ESC/POS jobs for printers plugged into a tablet (app-community#2164). */
class PrintServiceRawTest extends TestCase
{
    private function buildService(
        array $devices,
        array $printerConfigs,
        ?WebsocketClient $websocket = null,
        ?EntityManagerInterface $manager = null,
        ?FileService $fileService = null
    ): PrintService {
        if (!class_exists(WebsocketClient::class)) {
            $this->markTestSkipped('WebsocketClient (websocket-server package) is not installed.');
        }

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturnCallback(
            static fn(array $criteria) => $devices[$criteria['device']] ?? null
        );
        $manager ??= $this->createMock(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);

        $loggerService = $this->createMock(LoggerService::class);
        $loggerService->method('getLogger')->willReturn($this->createMock(LoggerInterface::class));

        $statusService = $this->createMock(StatusService::class);
        $statusService->method('discoveryStatus')->willReturn($this->createMock(Status::class));

        $fileService ??= $this->createMock(FileService::class);
        $fileService->method('addFile')->willReturn($this->createMock(File::class));

        $deviceService = $this->createMock(DeviceService::class);
        $deviceService->method('findDeviceConfigs')->willReturn(array_values($printerConfigs));
        $deviceService->method('findDeviceConfig')->willReturnCallback(
            static fn(Device $device) => $printerConfigs[spl_object_id($device)] ?? null
        );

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

    private function device(string $identifier, int $id): Device
    {
        $device = $this->createMock(Device::class);
        $device->method('getDevice')->willReturn($identifier);
        $device->method('getId')->willReturn($id);

        return $device;
    }

    private function printerConfig(array $configs): DeviceConfig
    {
        $config = $this->createMock(DeviceConfig::class);
        $config->method('getType')->willReturn('PRINT');
        $config->method('getConfigs')->willReturn($configs);

        return $config;
    }

    public function testRejectsContentThatIsNotBase64(): void
    {
        $service = $this->buildService([], []);

        $this->expectException(\InvalidArgumentException::class);
        $service->addRawToSpool('AA:BB', $this->createMock(People::class), '***not base64***');
    }

    public function testRejectsEmptyContent(): void
    {
        $service = $this->buildService([], []);

        $this->expectException(\InvalidArgumentException::class);
        $service->addRawToSpool('AA:BB', $this->createMock(People::class), '');
    }

    public function testRejectsUnknownPrinter(): void
    {
        $service = $this->buildService([], []);

        $this->expectExceptionMessage('Printer device not found.');
        $service->addRawToSpool('AA:BB', $this->createMock(People::class), base64_encode("\x1b@"));
    }

    public function testRejectsADeviceThatIsNotAPrinterOfTheCompany(): void
    {
        $pdv = $this->device('pdv-1', 5);
        $service = $this->buildService(['pdv-1' => $pdv], []);

        $this->expectExceptionMessage('Device is not a printer of this company.');
        $service->addRawToSpool('pdv-1', $this->createMock(People::class), base64_encode("\x1b@"));
    }

    public function testQueuesTheJobAndPushesItToTheTabletThatManagesThePrinter(): void
    {
        $printer = $this->device('AA:BB:CC:DD:EE:FF', 10);
        $tablet = $this->device('tablet-1', 20);
        $config = $this->printerConfig(['print-network-manager-device' => 'tablet-1']);

        $websocket = $this->createMock(WebsocketClient::class);
        $websocket->expects(self::once())->method('push')->with(
            $tablet,
            self::callback(static function (string $json): bool {
                $data = json_decode($json, true);

                return $data['action'] === 'print'
                    && $data['store'] === 'print'
                    && $data['device'] === 'AA:BB:CC:DD:EE:FF'
                    && $data['raw'] === true;
            })
        );

        $fileService = $this->createMock(FileService::class);
        $fileService->expects(self::once())->method('addFile')->with(
            self::anything(),
            base64_encode("\x1b@label"),
            'print',
            'print',
            'text',
            'txt'
        )->willReturn($this->createMock(File::class));

        $service = $this->buildService(
            ['AA:BB:CC:DD:EE:FF' => $printer, 'tablet-1' => $tablet],
            [spl_object_id($printer) => $config],
            $websocket,
            null,
            $fileService
        );

        $spool = $service->addRawToSpool(
            'AA:BB:CC:DD:EE:FF',
            $this->createMock(People::class),
            chunk_split(base64_encode("\x1b@label"), 8)
        );

        $this->assertInstanceOf(Spool::class, $spool);
    }

    public function testRefusesAJobLargerThanTheLimit(): void
    {
        $service = $this->buildService([], []);

        $this->expectExceptionMessage('too large');
        $service->addRawToSpool(
            'AA:BB',
            $this->createMock(People::class),
            base64_encode(str_repeat('a', PrintService::RAW_MAX_BYTES + 1))
        );
    }
}
