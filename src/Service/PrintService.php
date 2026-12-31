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
use ControleOnline\Service\Print\PrintDeviceResolver;
use ControleOnline\Service\Print\PrintEventNotifier;
use ControleOnline\Service\Print\RawSpoolService;
use ControleOnline\Service\Print\SpoolClaimService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface
as Security;

/**
 * Builds order print jobs and queues spools. Device-type lookups, the raw spool lifecycle, the spool
 * reservation and the Firebase wake-up live in ControleOnline\Service\Print (api-platform-common#196);
 * the public methods below stay as the entry points used by controllers and other modules.
 */
class PrintService
{
    private string $printDeviceType = PrintDeviceResolver::PRINT;
    private string $printerDeviceType = PrintDeviceResolver::PRINTER;
    private string $pdvDeviceType = PrintDeviceResolver::PDV;
    private string $networkPrinterProtocol = RawSpoolService::NETWORK_PRINTER_PROTOCOL;
    private string $pdvPrinterProtocol = 'pdv-text';
    public const RAW_MAX_BYTES = RawSpoolService::RAW_MAX_BYTES;
    public const SPOOL_PENDING = RawSpoolService::SPOOL_PENDING;
    public const SPOOL_ERROR = RawSpoolService::SPOOL_ERROR;
    public const SPOOL_OPEN = RawSpoolService::SPOOL_OPEN;
    public const SPOOL_PRINTING = SpoolClaimService::SPOOL_PRINTING;
    public const SPOOL_CLAIM_TTL_SECONDS = SpoolClaimService::SPOOL_CLAIM_TTL_SECONDS;
    public const PRINT_REQUEST_EVENT = PrintEventNotifier::PRINT_REQUEST_EVENT;
    public const PRINT_SPOOL_EVENT = PrintEventNotifier::PRINT_SPOOL_EVENT;
    private string $networkCutMarker = '[__PRINT_CUT__]';
    private string $networkCutCommand = "\x1D\x56\x00";
    private string $networkCutSpacing = "\n\n\n";
    private bool $binaryOutput = false;
    private $initialSpace = 8;
    private $totalChars = 48;
    private $text = '';
    protected static $logger;
    private PrintDeviceResolver $deviceResolver;
    private PrintEventNotifier $eventNotifier;
    private RawSpoolService $rawSpoolService;
    private SpoolClaimService $spoolClaimService;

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
        // Built here from the injected services so the constructor signature (and every caller) stays the same.
        $this->deviceResolver = new PrintDeviceResolver($entityManager, $deviceService);
        $this->eventNotifier = new PrintEventNotifier(self::$logger, $integrationService);
        $this->rawSpoolService = new RawSpoolService(
            $entityManager,
            $fileService,
            $statusService,
            $security,
            $websocketClient,
            $this->deviceResolver,
            $this->eventNotifier
        );
        $this->spoolClaimService = new SpoolClaimService($entityManager, $statusService);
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

    /** Atomic reservation of an open spool; see SpoolClaimService (api-platform-common#200). */
    /** Gateway model (api-platform-integration#637): false when the printer names another device as gateway. */
    public function claimAllowed(Spool $spool, string $claimer): bool
    {
        $printer = $spool->getDevice();

        return !$printer instanceof Device || $this->deviceResolver->gatewayAllows($printer, $claimer);
    }

    public function claimSpool(Spool $spool, string $claimer): bool
    {
        return $this->spoolClaimService->claimSpool($spool, $claimer);
    }

    public function releaseSpool(Spool $spool, string $claimer): bool
    {
        return $this->spoolClaimService->releaseSpool($spool, $claimer);
    }

    public function releaseStaleClaims(): int
    {
        return $this->spoolClaimService->releaseStaleClaims();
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
        $binary = $this->rawSpoolService->decodeRawContent($contentBase64);
        [$printer, $printerType] = $this->deviceResolver->resolveRawPrinter($printerDeviceId, $provider, $type);

        return $this->addToSpool(
            $printer,
            $provider,
            base64_encode($binary),
            ['printProtocol' => $this->networkPrinterProtocol, 'type' => $printerType, 'raw' => true],
            $this->deviceResolver->resolveNotificationDevice($printer, $provider, null, $printerType)
        );
    }

    /** Pending spool answered at once, filled later by the worker; see RawSpoolService (api-platform-common#196). */
    public function createPendingRawSpool(string $printerDeviceId, People $provider, ?string $type = null): Spool
    {
        return $this->rawSpoolService->createPendingRawSpool($printerDeviceId, $provider, $type);
    }

    public function fillRawSpool(Spool $spool, People $provider, string $contentBase64): Spool
    {
        return $this->rawSpoolService->fillRawSpool($spool, $provider, $contentBase64);
    }

    public function failSpool(Spool $spool): Spool
    {
        return $this->rawSpoolService->failSpool($spool);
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
                $this->deviceResolver->resolvePrinterDeviceType($resolvedPrinter, $provider)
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
            $this->deviceResolver->resolveNotificationDevice(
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

        return $candidate !== '' ? $this->deviceResolver->normalizeDeviceType($candidate) : null;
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
            ? $this->deviceResolver->normalizeDeviceType($printerDeviceConfig->getType())
            : null;
    }
    private function resolvePrintProtocol(
        Device $device,
        People $provider,
        ?string $type = null
    ): string
    {
        $deviceType = $this->deviceResolver->resolveConfiguredDeviceType($device, $provider, $type);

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
            $this->deviceResolver->resolvePrinterDeviceType($printer, $provider) ??
            $this->deviceResolver->resolveConfiguredDeviceType($printer, $provider);

        $targetNotificationDevice = $notificationDevice instanceof Device
            ? $notificationDevice
            : $this->deviceResolver->resolveNotificationDevice($printer, $provider);
        $this->websocketClient->push($targetNotificationDevice, json_encode($data));
        $this->eventNotifier->queue(self::PRINT_SPOOL_EVENT, $targetNotificationDevice, $spool, $printer);

        return $spool;
    }
}
