<?php

namespace ControleOnline\Doctrine\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use ControleOnline\Entity\Spool;
use ControleOnline\Service\PrintService;
use Doctrine\ORM\QueryBuilder;

/** Before a Spool collection is read, reservations nobody confirmed return to "open" (device died mid-print). */
class SpoolStaleClaimExtension implements QueryCollectionExtensionInterface
{
    public function __construct(private readonly PrintService $printService)
    {
    }

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = []
    ): void {
        if ($resourceClass !== Spool::class) {
            return;
        }

        $this->printService->releaseStaleClaims();
    }
}
