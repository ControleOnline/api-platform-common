<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Device;
use ControleOnline\Entity\DeviceConfig;
use ControleOnline\Entity\File;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Spool;
use ControleOnline\Entity\User;
use ControleOnline\Service\Client\WebsocketClient;
use ControleOnline\Service\IntegrationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface
as Security;

class PrintService
{
    private string $printDeviceType = 'PRINT';
    private string $printerDeviceType = 'PRINTER';
    private string $pdvDeviceType = 'PDV';
    private string $displayDeviceType = 'DISPLAY';
    private string $networkPrinterProtocol = 'network-ip-raw';
    private string $pdvPrinterProtocol = 'pdv-text';
    public const RAW_MAX_BYTES = 4194304;
    public const SPOOL_PENDING = 'pending';
    public const SPOOL_ERROR = 'error';
    public const SPOOL_OPEN = 'open';
    /** Reserved by one device that is printing it; never matches the realStatus=open filter. */
    public const SPOOL_PRINTING = 'printing';
    /** A device that reserved a spool and never confirmed (app died) loses the reservation after this. */
    public const SPOOL_CLAIM_TTL_SECONDS = 180;
    public const PRINT_REQUEST_EVENT = 'print.request';
    public const PRINT_SPOOL_EVENT = 'print.spool';
    private string $networkCutMarker = '[__PRINT_CUT__]';
    private string $networkCutCommand = "\x1D\x56\x00";
    private string $networkCutSpacing = "\n\n\n";
    private bool $binaryOutput = false;
    private $initialSpace = 8;
    private $totalChars = 48;
    private $text = '';
    private string $networkPrinterManagerDeviceConfigKey = 'print-network-manager-device';
    protected static $logger;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private LoggerService $loggerService,
        private FileService $fileService,
        private StatusService $statusService,
        private DeviceService $deviceService,
        private Security $security,
        private WebsocketClient $websocketClient,
        private ?IntegrationService $integrationService = null,
    ) {
        self::$logger = $loggerService->getLogger('print');
    }

    public function addLine($prefix = '', $suffix = '', $delimiter = ' ')
    {
        $initialSpace = str_repeat(" ", $this->initialSpace);
        $count =   $this->totalChars - $this->initialSpace - strlen($prefix) - strlen($suffix);
        if ($count > 0)
            $delimiter = str_repeat($delimiter, $count);
        $this->text .= $initialSpace . $prefix . $delimiter . $suffix . "\n";
    }

    public function addCutMarker(): void
    {
        if ($this->binaryOutput) {
            $this->text = rtrim($this->text, "\n") . "\n" . $this->networkCutCommand;
            return;
        }

        $this->text = rtrim($this->text, "\n") . "\n" . $this->networkCutMarker . "\n";
    }

    // Queue conference tickets need a machine-readable barcode without changing the plain-text flow.
    public function addCode128Barcode(
        string $value,
        int $width = 2,
        int $height = 80,
        int $hriPosition = 2
    ): void {
        $normalizedValue = trim($value);
        if ($normalizedValue === '') {
            return;
        }

        $this->binaryOutput = true;
        $this->text = rtrim($this->text, "\n") . "\n" . $this->buildCode128BarcodeBytes(
            $normalizedValue,
            $width,
            $height,
            $hriPosition
        ) . "\n";
    }

    public function makePrintDone(Spool $spool): void
    {
        $connection = $this->entityManager->getConnection();
        $fileId = $spool->getFile()->getId();

        $connection->beginTransaction();
        try {
            $this->entityManager->remove($spool);
            $this->entityManager->flush();

            $file = $this->entityManager->find(File::class, $fileId);
            if ($file instanceof File) {
                $this->entityManager->remove($file);
                $this->entityManager->flush();
            }

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }

    /**
     * Atomic reservation of an open spool (UPDATE ... WHERE status = open). Only one caller wins; the
     * others get false (HTTP 409). The same claimer asking again keeps the reservation (retry safe).
     * The reservation expires after SPOOL_CLAIM_TTL_SECONDS and the spool goes back to open.
     */
    public function claimSpool(Spool $spool, string $claimer): bool
    {
        $claimer = substr(trim($claimer), 0, 64);
        $connection = $this->entityManager->getConnection();
        $open = $this->statusService->discoveryStatus(self::SPOOL_OPEN, self::SPOOL_OPEN, 'print');
        $printing = $this->statusService->discoveryStatus(self::SPOOL_PRINTING, self::SPOOL_PRINTING, 'print');
        $now = (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s');

        $this->releaseStaleClaims();

        $won = $connection->executeStatement(
            'UPDATE spool SET status_id = :printing, claimed_at = :now, claimed_by = :by WHERE id = :id AND status_id = :open',
            ['printing' => $printing->getId(), 'now' => $now, 'by' => $claimer, 'id' => $spool->getId(), 'open' => $open->getId()]
        );
        if ($won > 0) {
            return true;
        }

        // Same device retrying (lost response): still its reservation.
        return (int) $connection->executeStatement(
            'UPDATE spool SET claimed_at = :now WHERE id = :id AND status_id = :printing AND claimed_by = :by',
            ['now' => $now, 'id' => $spool->getId(), 'printing' => $printing->getId(), 'by' => $claimer]
        ) > 0;
    }

    /** The device could not print (error): the spool goes back to the queue right away. */
    public function releaseSpool(Spool $spool, string $claimer): bool
    {
        $open = $this->statusService->discoveryStatus(self::SPOOL_OPEN, self::SPOOL_OPEN, 'print');
        $printing = $this->statusService->discoveryStatus(self::SPOOL_PRINTING, self::SPOOL_PRINTING, 'print');

        return (int) $this->entityManager->getConnection()->executeStatement(
            'UPDATE spool SET status_id = :open, claimed_at = NULL, claimed_by = NULL WHERE id = :id AND status_id = :printing AND claimed_by = :by',
            ['open' => $open->getId(), 'id' => $spool->getId(), 'printing' => $printing->getId(), 'by' => substr(trim($claimer), 0, 64)]
        ) > 0;
    }

    /** Reservations nobody confirmed within the TTL go back to open (light UPDATE, run before reads/claims). */
    public function releaseStaleClaims(): int
    {
        $open = $this->statusService->discoveryStatus(self::SPOOL_OPEN, self::SPOOL_OPEN, 'print');
        $printing = $this->statusService->discoveryStatus(self::SPOOL_PRINTING, self::SPOOL_PRINTING, 'print');
        $limit = (new \DateTimeImmutable('now'))->modify('-' . self::SPOOL_CLAIM_TTL_SECONDS . ' seconds')->format('Y-m-d H:i:s');

        return (int) $this->entityManager->getConnection()->executeStatement(
            'UPDATE spool SET status_id = :open, claimed_at = NULL, claimed_by = NULL WHERE status_id = :printing AND (claimed_at IS NULL OR claimed_at < :limit)',
            ['open' => $open->getId(), 'printing' => $printing->getId(), 'limit' => $limit]
        );
    }

    /**
     * Queues ready-made ESC/POS bytes (a rasterized label, for example) for a printer, with the
     * same spool, WebSocket push and ack the order prints use (app-community#2164). The push goes
     * to the device that manages the printer (Bluetooth/USB tablet or IP print manager).
     */
    public function addRawToSpool(
        string $printerDeviceId,
        People $provider,
        string $contentBase64,
        ?string $type = null
    ): Spool {
        $binary = $this->decodeRawContent($contentBase64);
        [$printer, $printerType] = $this->resolveRawPrinter($printerDeviceId, $provider, $type);

        return $this->addToSpool(
            $printer,
            $provider,
            base64_encode($binary),
            ['printProtocol' => $this->networkPrinterProtocol, 'type' => $printerType, 'raw' => true],
            $this->resolveNotificationDevice($printer, $provider, null, $printerType)
        );
    }

    /**
     * A print request answered at once (api-platform-common#196, api-platform-integration#594): the spool exists as
     * "pending" with no content yet, and the printing device is told by Firebase ("print.request") that work is on
     * the way. The background service only prints "open" spools, so a pending one is never printed.
     */
    public function createPendingRawSpool(string $printerDeviceId, People $provider, ?string $type = null): Spool
    {
        [$printer, $printerType] = $this->resolveRawPrinter($printerDeviceId, $provider, $type);
        $user = $this->security->getToken()?->getUser();
        $fileOwner = $user instanceof User ? $user->getPeople() : $provider;

        $spool = new Spool();
        $spool->setDevice($printer);
        $spool->setStatus($this->statusService->discoveryStatus(self::SPOOL_PENDING, self::SPOOL_PENDING, 'print'));
        $spool->setFile($this->fileService->addFile($fileOwner, '', 'print', 'print', 'text', 'txt'));
        if ($user instanceof User) {
            $spool->setUser($user);
        }
        $this->entityManager->persist($spool);
        $this->entityManager->flush();

        $this->queuePrintEvent(
            self::PRINT_REQUEST_EVENT,
            $this->resolveNotificationDevice($printer, $provider, null, $printerType),
            $spool,
            $printer
        );

        return $spool;
    }

    /** The worker built the job of a pending spool: the content goes in, the spool opens and the device is told. */
    public function fillRawSpool(Spool $spool, People $provider, string $contentBase64): Spool
    {
        $binary = $this->decodeRawContent($contentBase64);
        $printer = $spool->getDevice();
        $printerType = $this->resolvePrinterDeviceType($printer, $provider);

        $spool->getFile()->setContent(base64_encode($binary));
        $spool->setStatus($this->statusService->discoveryStatus('open', 'open', 'print'));
        $this->entityManager->flush();

        $target = $this->resolveNotificationDevice($printer, $provider, null, $printerType);
        $this->websocketClient->push($target, (string) json_encode([
            'action' => 'print',
            'store' => 'print',
            'spoolId' => $spool->getId(),
            'spool' => '/spools/' . $spool->getId(),
            'device' => $printer->getDevice(),
            'deviceId' => $printer->getId(),
            'deviceType' => $printerType,
            'printProtocol' => $this->networkPrinterProtocol,
            'type' => $printerType,
            'raw' => true,
        ]));
        $this->queuePrintEvent(self::PRINT_SPOOL_EVENT, $target, $spool, $printer);

        return $spool;
    }

    /** The job of a pending spool could not be built: it stays in the queue as "error" (real status pending, like the
     * integration errors) and is never printed, since the device only prints "open" spools. */
    public function failSpool(Spool $spool): Spool
    {
        $spool->setStatus($this->statusService->discoveryStatus(self::SPOOL_PENDING, self::SPOOL_ERROR, 'print'));
        $this->entityManager->flush();

        return $spool;
    }

    private function decodeRawContent(string $contentBase64): string
    {
        $binary = base64_decode(preg_replace('/\s+/', '', $contentBase64) ?? '', true);
        if ($binary === false || $binary === '') {
            throw new \InvalidArgumentException('Raw print content must be non-empty base64.');
        }
        if (strlen($binary) > self::RAW_MAX_BYTES) {
            throw new \InvalidArgumentException('Raw print content is too large; send one label per job.');
        }

        return $binary;
    }

    /** @return array{0: Device, 1: string} */
    private function resolveRawPrinter(string $printerDeviceId, People $provider, ?string $type): array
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
            !in_array($printerType, [$this->printDeviceType, $this->printerDeviceType], true) ||
            !$this->deviceService->findDeviceConfig($printer, $provider, $printerType) instanceof DeviceConfig
        ) {
            throw new \InvalidArgumentException('Device is not a printer of this company.');
        }

        return [$printer, (string) $printerType];
    }

    public function generatePrintData(Device $device, People $provider, ?array $aditionalData = []): Spool
    {
        $requestedDeviceType = $this->resolveAdditionalDataDeviceType($aditionalData);
        $printer = $this->resolveSpoolTargetDevice(
            $device,
            $provider,
            $requestedDeviceType
        );
        $resolvedPrinter = $printer ?: $device;
        $resolvedPrinterType = $printer instanceof Device
            ? (
                $this->resolveConfiguredPrinterTargetType(
                    $device,
                    $provider,
                    $requestedDeviceType
                ) ??
                $this->resolvePrinterDeviceType($resolvedPrinter, $provider)
            )
            : $requestedDeviceType;
        $binaryOutput = $this->binaryOutput;
        $text = $this->text;
        $this->text = '';
        $this->binaryOutput = false;
        $printProtocol = $this->resolvePrintProtocol(
            $resolvedPrinter,
            $provider,
            $resolvedPrinterType
        );
        $content = $this->buildPrintContent($text, $printProtocol, $binaryOutput);

        return $this->addToSpool(
            $resolvedPrinter,
            $provider,
            $content,
            array_merge($aditionalData ?? [], [
                'printProtocol' => $printProtocol,
                'type' => $resolvedPrinterType ?: $requestedDeviceType,
            ]),
            $this->resolveNotificationDevice(
                $resolvedPrinter,
                $provider,
                $device,
                $resolvedPrinterType,
                $requestedDeviceType
            )
        );
    }

    private function resolveAdditionalDataDeviceType(?array $aditionalData = []): ?string
    {
        $candidate = trim((string) (
            $aditionalData['type'] ??
            $aditionalData['deviceType'] ??
            ''
        ));

        return $candidate !== '' ? $this->normalizeDeviceType($candidate) : null;
    }

    private function resolveSpoolTargetDevice(
        Device $device,
        People $provider,
        ?string $type = null
    ): ?Device
    {
        $deviceConfig = $this->deviceService->findDeviceConfig($device, $provider, $type);
        $configs = $deviceConfig?->getConfigs(true);

        if (!is_array($configs) || !isset($configs['printer'])) {
            return null;
        }

        $configuredPrinter = trim((string) $configs['printer']);
        if ($configuredPrinter === '') {
            return null;
        }

        $printerDeviceConfig = $this->deviceService->findDeviceConfigByReference(
            $configuredPrinter,
            $provider
        );
        if ($printerDeviceConfig instanceof DeviceConfig) {
            return $printerDeviceConfig->getDevice();
        }

        if ($this->deviceService->isDeviceConfigReference($configuredPrinter)) {
            return null;
        }

        return $this->deviceService->discoveryDevice($configuredPrinter);
    }

    private function resolveConfiguredPrinterTargetType(
        Device $device,
        People $provider,
        ?string $type = null
    ): ?string {
        $deviceConfig = $this->deviceService->findDeviceConfig($device, $provider, $type);
        $configs = $deviceConfig?->getConfigs(true);

        if (!is_array($configs) || !isset($configs['printer'])) {
            return null;
        }

        $configuredPrinter = trim((string) $configs['printer']);
        if ($configuredPrinter === '') {
            return null;
        }

        $printerDeviceConfig = $this->deviceService->findDeviceConfigByReference(
            $configuredPrinter,
            $provider
        );

        return $printerDeviceConfig instanceof DeviceConfig
            ? $this->normalizeDeviceType($printerDeviceConfig->getType())
            : null;
    }

    private function normalizeDeviceType(?string $deviceType): string
    {
        return strtoupper(trim((string) $deviceType));
    }

    private function resolvePrinterDeviceType(Device $device, People $provider): ?string
    {
        foreach ($this->deviceService->findDeviceConfigs($device, $provider) as $deviceConfig) {
            $normalizedType = $this->normalizeDeviceType($deviceConfig?->getType());
            if (in_array($normalizedType, [$this->printDeviceType, $this->printerDeviceType], true)) {
                return $normalizedType;
            }
        }

        return null;
    }

    private function resolveConfiguredDeviceType(
        Device $device,
        People $provider,
        ?string $type = null
    ): string
    {
        $resolvedType = trim((string) $type) !== ''
            ? $this->normalizeDeviceType($type)
            : '';
        $deviceConfig = $this->deviceService->findDeviceConfig($device, $provider, $resolvedType);

        return $deviceConfig instanceof DeviceConfig
            ? $this->normalizeDeviceType($deviceConfig->getType())
            : $resolvedType;
    }

    private function isNetworkPrinterDevice(
        Device $device,
        People $provider,
        ?string $type = null
    ): bool
    {
        return in_array(
            $this->resolveConfiguredDeviceType($device, $provider, $type),
            [$this->printDeviceType, $this->printerDeviceType],
            true
        );
    }

    private function resolvePrintProtocol(
        Device $device,
        People $provider,
        ?string $type = null
    ): string
    {
        $deviceType = $this->resolveConfiguredDeviceType($device, $provider, $type);

        if (in_array($deviceType, [$this->printDeviceType, $this->printerDeviceType], true)) {
            return $this->networkPrinterProtocol;
        }

        if ($deviceType === $this->pdvDeviceType) {
            return $this->pdvPrinterProtocol;
        }

        return $this->pdvPrinterProtocol;
    }

    private function buildPrintContent(string $text, string $printProtocol, bool $binaryOutput = false): string
    {
        if ($binaryOutput) {
            return base64_encode($text);
        }

        if ($printProtocol === $this->networkPrinterProtocol) {
            return $this->buildNetworkPrintContent($text);
        }

        return $this->buildPdvPrintContent($text);
    }

    private function buildCode128BarcodeBytes(
        string $value,
        int $width = 2,
        int $height = 80,
        int $hriPosition = 2
    ): string {
        $normalizedWidth = max(2, min(6, $width));
        $normalizedHeight = max(1, min(255, $height));
        $normalizedHriPosition = in_array($hriPosition, [0, 1, 2, 3], true)
            ? $hriPosition
            : 2;

        return pack(
            'C*',
            29, 119, $normalizedWidth,
            29, 104, $normalizedHeight,
            29, 72, $normalizedHriPosition,
            29, 107, 79, strlen($value)
        ) . $value;
    }

    private function buildPdvPrintContent(string $text): string
    {
        $normalizedText = str_replace($this->networkCutMarker, '', $text);
        $content = [
            "operation" => "PRINT_TEXT",
            "styles" => [(object) []],
            "value" => [$normalizedText]
        ];

        return json_encode($content);
    }

    private function buildNetworkPrintContent(string $text): string
    {
        $normalizedText = str_replace(["\r\n", "\r"], "\n", $text);
        $cutMarkerCount = substr_count($normalizedText, $this->networkCutMarker);

        if ($cutMarkerCount === 0) {
            $payload = rtrim($normalizedText, "\n") . $this->networkCutSpacing . $this->networkCutCommand;
            return $payload;
        }

        $segments = explode($this->networkCutMarker, $normalizedText);
        $payload = '';

        foreach ($segments as $index => $segment) {
            $trimmedSegment = rtrim($segment, "\n");
            if ($trimmedSegment !== '') {
                $payload .= $trimmedSegment . "\n";
            }

            if ($index < $cutMarkerCount) {
                $payload .= $this->networkCutSpacing . $this->networkCutCommand;
            }
        }

        return rtrim($payload, "\n");
    }

    private function resolveNotificationDevice(
        Device $printer,
        People $provider,
        ?Device $gatewayDevice = null,
        ?string $printerType = null,
        ?string $gatewayType = null
    ): Device
    {
        if (
            $gatewayDevice instanceof Device &&
            $gatewayDevice->getId() !== $printer->getId() &&
            $this->isNetworkPrinterDevice($printer, $provider, $printerType) &&
            $this->resolveConfiguredDeviceType($gatewayDevice, $provider, $gatewayType) === $this->displayDeviceType
        ) {
            return $gatewayDevice;
        }

        $deviceConfig = $this->deviceService->findDeviceConfig($printer, $provider, $printerType);

        if (!$deviceConfig instanceof DeviceConfig) {
            return $printer;
        }

        $configs = $deviceConfig->getConfigs(true);
        $managerDeviceId = trim((string) (
            $configs[$this->networkPrinterManagerDeviceConfigKey] ?? ''
        ));

        if ($managerDeviceId === '') {
            return $printer;
        }

        $managerDevice = $this->entityManager->getRepository(Device::class)->findOneBy([
            'device' => $managerDeviceId,
        ]);

        return $managerDevice instanceof Device ? $managerDevice : $printer;
    }

    public function addToSpool(
        Device $printer,
        People $provider,
        string  $content,
        ?array $data = [],
        ?Device $notificationDevice = null
    ): Spool
    {
        $user = $this->security->getToken()?->getUser();
        $status = $this->statusService->discoveryStatus('open', 'open', 'print');
        $fileOwner = $user instanceof User ? $user->getPeople() : $provider;
        $file = $this->fileService->addFile($fileOwner, $content, 'print', 'print', 'text', 'txt');
        self::$logger->error($printer->getDevice());
        self::$logger->error($printer->getId());

        $spool = new Spool();
        $spool->setDevice($printer);
        $spool->setStatus($status);
        $spool->setFile($file);
        if ($user instanceof User) {
            $spool->setUser($user);
        }
        $this->entityManager->persist($spool);
        $this->entityManager->flush();

        $data["action"] = "print";
        $data["store"] = "print";
        $data["spoolId"] = $spool->getId();
        $data["spool"] = '/spools/' . $spool->getId();
        $data["device"] = $printer->getDevice();
        $data["deviceId"] = $printer->getId();
        $data["deviceType"] =
            $this->resolveAdditionalDataDeviceType($data) ??
            $this->resolvePrinterDeviceType($printer, $provider) ??
            $this->resolveConfiguredDeviceType($printer, $provider);

        $targetNotificationDevice = $notificationDevice instanceof Device
            ? $notificationDevice
            : $this->resolveNotificationDevice($printer, $provider);
        $this->websocketClient->push($targetNotificationDevice, json_encode($data));
        $this->queuePrintEvent(self::PRINT_SPOOL_EVENT, $targetNotificationDevice, $spool, $printer);

        return $spool;
    }

    /**
     * Also wakes the printing device by Firebase (api-platform-common#192): a "print.spool" PushNotification
     * that the integration worker sends as a data-only FCM message, so the background service prints even with
     * the app closed. The WebSocket push above stays as is; a failure here never blocks the spool.
     */
    private function queuePrintEvent(string $event, Device $targetNotificationDevice, Spool $spool, Device $printer): void
    {
        if (!$this->integrationService instanceof IntegrationService) {
            return;
        }

        try {
            $this->integrationService->addIntegration((string) json_encode([
                'event' => $event,
                'spoolId' => $spool->getId(),
                'device' => $printer->getDevice(),
            ]), 'PushNotification', $targetNotificationDevice);
        } catch (\Throwable $exception) {
            self::$logger->warning('Print wake-up push not queued', [
                'spoolId' => $spool->getId(),
                'class' => $exception::class,
            ]);
        }
    }
}
