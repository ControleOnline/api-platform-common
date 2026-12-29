<?php

namespace ControleOnline\Service\Print;

use ControleOnline\Entity\Spool;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Atomic reservation of an open spool by one printing device (api-platform-common#200), so two devices
 * never print the same job.
 */
class SpoolClaimService
{
    public const SPOOL_OPEN = 'open';
    /** Reserved by one device that is printing it; never matches the realStatus=open filter. */
    public const SPOOL_PRINTING = 'printing';
    /** A device that reserved a spool and never confirmed (app died) loses the reservation after this. */
    public const SPOOL_CLAIM_TTL_SECONDS = 180;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private StatusService $statusService,
    ) {}

    /**
     * UPDATE ... WHERE status = open: only one caller wins; the others get false (HTTP 409). The same claimer
     * asking again keeps the reservation (retry safe). It expires after SPOOL_CLAIM_TTL_SECONDS.
     */
    public function claimSpool(Spool $spool, string $claimer): bool
    {
        $claimer = substr(trim($claimer), 0, 64);
        $connection = $this->entityManager->getConnection();
        [$open, $printing] = $this->statusIds();
        $now = (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s');

        $this->releaseStaleClaims();

        $won = $connection->executeStatement(
            'UPDATE spool SET status_id = :printing, claimed_at = :now, claimed_by = :by WHERE id = :id AND status_id = :open',
            ['printing' => $printing, 'now' => $now, 'by' => $claimer, 'id' => $spool->getId(), 'open' => $open]
        );
        if ($won > 0) {
            return true;
        }

        // Same device retrying (lost response): still its reservation.
        return (int) $connection->executeStatement(
            'UPDATE spool SET claimed_at = :now WHERE id = :id AND status_id = :printing AND claimed_by = :by',
            ['now' => $now, 'id' => $spool->getId(), 'printing' => $printing, 'by' => $claimer]
        ) > 0;
    }

    /** The device could not print (error): the spool goes back to the queue right away. */
    public function releaseSpool(Spool $spool, string $claimer): bool
    {
        [$open, $printing] = $this->statusIds();

        return (int) $this->entityManager->getConnection()->executeStatement(
            'UPDATE spool SET status_id = :open, claimed_at = NULL, claimed_by = NULL WHERE id = :id AND status_id = :printing AND claimed_by = :by',
            ['open' => $open, 'id' => $spool->getId(), 'printing' => $printing, 'by' => substr(trim($claimer), 0, 64)]
        ) > 0;
    }

    /** Reservations nobody confirmed within the TTL go back to open (light UPDATE, run before reads/claims). */
    public function releaseStaleClaims(): int
    {
        [$open, $printing] = $this->statusIds();
        $limit = (new \DateTimeImmutable('now'))->modify('-' . self::SPOOL_CLAIM_TTL_SECONDS . ' seconds')->format('Y-m-d H:i:s');

        return (int) $this->entityManager->getConnection()->executeStatement(
            'UPDATE spool SET status_id = :open, claimed_at = NULL, claimed_by = NULL WHERE status_id = :printing AND (claimed_at IS NULL OR claimed_at < :limit)',
            ['open' => $open, 'printing' => $printing, 'limit' => $limit]
        );
    }

    /** @return array{0: mixed, 1: mixed} ids of the open and printing statuses */
    private function statusIds(): array
    {
        return [
            $this->statusService->discoveryStatus(self::SPOOL_OPEN, self::SPOOL_OPEN, 'print')->getId(),
            $this->statusService->discoveryStatus(self::SPOOL_PRINTING, self::SPOOL_PRINTING, 'print')->getId(),
        ];
    }
}
