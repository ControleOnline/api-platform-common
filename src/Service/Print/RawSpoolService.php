<?php

namespace ControleOnline\Service\Print;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Spool;
use ControleOnline\Entity\User;
use ControleOnline\Service\Client\WebsocketClient;
use ControleOnline\Service\FileService;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface as Security;

/**
 * Lifecycle of a raw (ready-made ESC/POS) spool requested now and built later (api-platform-common#196,
 * api-platform-integration#594): pending (no content) -> open (filled by the worker) or error (build failed).
 * The device only prints "open" spools, so pending and error spools are never printed.
 */
class RawSpoolService
{
    public const RAW_MAX_BYTES = 4194304;
    public const SPOOL_PENDING = 'pending';
    public const SPOOL_ERROR = 'error';
    public const SPOOL_OPEN = 'open';
    public const NETWORK_PRINTER_PROTOCOL = 'network-ip-raw';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private FileService $fileService,
        private StatusService $statusService,
        private Security $security,
        private WebsocketClient $websocketClient,
        private PrintDeviceResolver $deviceResolver,
        private PrintEventNotifier $eventNotifier,
    ) {}

    /** Base64 check and size limit for every raw job (one label per job). */
    public function decodeRawContent(string $contentBase64): string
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

    /** The spool exists at once as "pending" with no content; the device is told by Firebase ("print.request"). */
    public function createPendingRawSpool(string $printerDeviceId, People $provider, ?string $type = null): Spool
    {
        [$printer, $printerType] = $this->deviceResolver->resolveRawPrinter($printerDeviceId, $provider, $type);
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

        $this->eventNotifier->queue(
            PrintEventNotifier::PRINT_REQUEST_EVENT,
            $this->deviceResolver->resolveNotificationDevice($printer, $provider, null, $printerType),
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
        $printerType = $this->deviceResolver->resolvePrinterDeviceType($printer, $provider);

        $spool->getFile()->setContent(base64_encode($binary));
        $spool->setStatus($this->statusService->discoveryStatus(self::SPOOL_OPEN, self::SPOOL_OPEN, 'print'));
        $this->entityManager->flush();

        $target = $this->deviceResolver->resolveNotificationDevice($printer, $provider, null, $printerType);
        $this->websocketClient->push($target, (string) json_encode([
            'action' => 'print',
            'store' => 'print',
            'spoolId' => $spool->getId(),
            'spool' => '/spools/' . $spool->getId(),
            'device' => $printer->getDevice(),
            'deviceId' => $printer->getId(),
            'deviceType' => $printerType,
            'printProtocol' => self::NETWORK_PRINTER_PROTOCOL,
            'type' => $printerType,
            'raw' => true,
        ]));
        $this->eventNotifier->queue(PrintEventNotifier::PRINT_SPOOL_EVENT, $target, $spool, $printer);

        return $spool;
    }

    /**
     * The job of a pending spool could not be built: it stays in the queue as "error" (real status pending,
     * like the integration errors). Only the internal worker calls this, with ids the server put in the message.
     */
    public function failSpool(Spool $spool): Spool
    {
        $spool->setStatus($this->statusService->discoveryStatus(self::SPOOL_PENDING, self::SPOOL_ERROR, 'print'));
        $this->entityManager->flush();

        return $spool;
    }
}
