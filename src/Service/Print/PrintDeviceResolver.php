<?php

namespace ControleOnline\Service\Print;

use ControleOnline\Entity\Device;
use ControleOnline\Entity\DeviceConfig;
use ControleOnline\Entity\People;
use ControleOnline\Service\DeviceService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Device-type lookups shared by every print path (order prints, raw labels, pending spools):
 * which DeviceConfig type a device has for a company and which device must be told about a spool.
 */
class PrintDeviceResolver
{
    public const PRINT = 'PRINT';
    public const PRINTER = 'PRINTER';
    public const PDV = 'PDV';
    public const DISPLAY = 'DISPLAY';
    private const NETWORK_PRINTER_MANAGER_KEY = 'print-network-manager-device';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private DeviceService $deviceService,
    ) {}

    public function normalizeDeviceType(?string $deviceType): string
    {
        return strtoupper(trim((string) $deviceType));
    }

    public function isPrinterType(?string $deviceType): bool
    {
        return in_array($deviceType, [self::PRINT, self::PRINTER], true);
    }

    public function resolvePrinterDeviceType(Device $device, People $provider): ?string
    {
        foreach ($this->deviceService->findDeviceConfigs($device, $provider) as $deviceConfig) {
            $normalizedType = $this->normalizeDeviceType($deviceConfig?->getType());
            if ($this->isPrinterType($normalizedType)) {
                return $normalizedType;
            }
        }

        return null;
    }

    public function resolveConfiguredDeviceType(Device $device, People $provider, ?string $type = null): string
    {
        $resolvedType = trim((string) $type) !== '' ? $this->normalizeDeviceType($type) : '';
        $deviceConfig = $this->deviceService->findDeviceConfig($device, $provider, $resolvedType);

        return $deviceConfig instanceof DeviceConfig
            ? $this->normalizeDeviceType($deviceConfig->getType())
            : $resolvedType;
    }

    public function isNetworkPrinterDevice(Device $device, People $provider, ?string $type = null): bool
    {
        return $this->isPrinterType($this->resolveConfiguredDeviceType($device, $provider, $type));
    }

    /**
     * A printer of the company, found by its device id. Security boundary: the device must have a
     * PRINT/PRINTER DeviceConfig for this provider, so no spool can reach another company's printer.
     *
     * @return array{0: Device, 1: string}
     */
    public function resolveRawPrinter(string $printerDeviceId, People $provider, ?string $type): array
    {
        $printer = $this->entityManager->getRepository(Device::class)->findOneBy([
            'device' => trim($printerDeviceId),
        ]);
        if (!$printer instanceof Device) {
            throw new \InvalidArgumentException('Printer device not found.');
        }

        $printerType = trim((string) $type) !== ''
            ? $this->normalizeDeviceType($type)
            : $this->resolvePrinterDeviceType($printer, $provider);
        if (
            !$this->isPrinterType($printerType) ||
            !$this->deviceService->findDeviceConfig($printer, $provider, $printerType) instanceof DeviceConfig
        ) {
            throw new \InvalidArgumentException('Device is not a printer of this company.');
        }

        return [$printer, (string) $printerType];
    }

    /** Configs of every PRINT/PRINTER config of the printer device (any company: a spool has no provider). */
    public function printerConfigs(Device $printer): array
    {
        $merged = [];
        foreach ($this->entityManager->getRepository(DeviceConfig::class)->findBy(['device' => $printer], ['id' => 'ASC']) as $deviceConfig) {
            if ($deviceConfig instanceof DeviceConfig && $this->isPrinterType($this->normalizeDeviceType($deviceConfig->getType()))) {
                $configs = $deviceConfig->getConfigs(true);
                $merged = array_merge($merged, is_array($configs) ? $configs : []);
            }
        }

        return $merged;
    }

    /** Whether this device may take the printer's spools (gateway model, api-platform-integration#637). */
    public function gatewayAllows(Device $printer, string $claimer): bool
    {
        return PrintGateway::allows($this->printerConfigs($printer), $claimer);
    }

    /** The device that must receive the push: a DISPLAY gateway, the printer's manager device or the printer itself. */
    public function resolveNotificationDevice(
        Device $printer,
        People $provider,
        ?Device $gatewayDevice = null,
        ?string $printerType = null,
        ?string $gatewayType = null
    ): Device {
        if (
            $gatewayDevice instanceof Device &&
            $gatewayDevice->getId() !== $printer->getId() &&
            $this->isNetworkPrinterDevice($printer, $provider, $printerType) &&
            $this->resolveConfiguredDeviceType($gatewayDevice, $provider, $gatewayType) === self::DISPLAY
        ) {
            return $gatewayDevice;
        }

        $gatewayId = PrintGateway::gatewayOf($this->printerConfigs($printer));
        if ($gatewayId !== null) {
            $gateway = $this->entityManager->getRepository(Device::class)->findOneBy(['device' => $gatewayId]);
            if ($gateway instanceof Device) {
                return $gateway;
            }
        }

        $deviceConfig = $this->deviceService->findDeviceConfig($printer, $provider, $printerType);
        if (!$deviceConfig instanceof DeviceConfig) {
            return $printer;
        }

        $configs = $deviceConfig->getConfigs(true);
        $managerDeviceId = trim((string) ($configs[self::NETWORK_PRINTER_MANAGER_KEY] ?? ''));
        if ($managerDeviceId === '') {
            return $printer;
        }

        $managerDevice = $this->entityManager->getRepository(Device::class)->findOneBy([
            'device' => $managerDeviceId,
        ]);

        return $managerDevice instanceof Device ? $managerDevice : $printer;
    }
}
