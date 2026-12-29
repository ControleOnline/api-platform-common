<?php

namespace ControleOnline\Service\Print;

use ControleOnline\Entity\Device;
use ControleOnline\Entity\Spool;
use ControleOnline\Service\IntegrationService;
use Psr\Log\LoggerInterface;

/**
 * Wakes the printing device by Firebase (api-platform-common#192): a PushNotification integration that the
 * worker sends as a data-only FCM message, so the background service reacts even with the app closed.
 * Only ids go in the payload (no job content). A failure here never blocks the spool.
 */
class PrintEventNotifier
{
    public const PRINT_REQUEST_EVENT = 'print.request';
    public const PRINT_SPOOL_EVENT = 'print.spool';

    public function __construct(
        private LoggerInterface $logger,
        // Lives in another package; when it is not installed there is simply no Firebase wake-up.
        private ?IntegrationService $integrationService = null,
    ) {}

    public function queue(string $event, Device $target, Spool $spool, Device $printer): void
    {
        if (!$this->integrationService instanceof IntegrationService) {
            return;
        }

        try {
            $this->integrationService->addIntegration((string) json_encode([
                'event' => $event,
                'spoolId' => $spool->getId(),
                'device' => $printer->getDevice(),
            ]), 'PushNotification', $target);
        } catch (\Throwable $exception) {
            $this->logger->warning('Print wake-up push not queued', [
                'spoolId' => $spool->getId(),
                'class' => $exception::class,
            ]);
        }
    }
}
