<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Status;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

class StatusService
{


    protected $request;
    public function __construct(
        private EntityManagerInterface $manager,
        private ?RequestStack $requestStack = null,

    ) {}



    public function discoveryRealStatus($realStatus, $context, $name): Status
    {
        $status =  $this->manager->getRepository(Status::class)->findOneBy([
            'realStatus' => $realStatus,
            'context' => $context,
        ]);

        if (!$status)
            return $this->discoveryStatus($realStatus, $name, $context);

        return $status;
    }

    /**
     * Returns the status with the requested label in the requested context.
     *
     * Lookup order: (realStatus, status, context) -> (status, context), which is
     * the table's unique key -> create. A row with the same realStatus but a
     * different label is never reused: "pending/error" must not become
     * "pending/processing". Use discoveryRealStatus() to match by realStatus.
     */
    public function discoveryStatus($realStatus, $name, $context): Status
    {
        $request = $this->requestStack?->getCurrentRequest();
        $key = '_status_lookup_' . spl_object_id($this->manager) . '_' . hash('sha256', serialize([$realStatus, $name, $context]));
        $cached = $request?->attributes->get($key);
        if ($cached instanceof Status && $this->matches($cached, $name, $context)) {
            return $cached;
        }

        $repository = $this->manager->getRepository(Status::class);
        $status = $repository->findOneBy([
            'realStatus' => $realStatus,
            'status' => $name,
            'context' => $context,
        ]);

        // Same label in the same context (unique key), even if realStatus differs.
        if (!$status instanceof Status) {
            $status = $repository->findOneBy([
                'status' => $name,
                'context' => $context,
            ]);
        }

        if ($status instanceof Status) {
            $request?->attributes->set($key, $status);
            return $status;
        }

        $status = new Status();
        $status->setRealStatus($realStatus);
        $status->setStatus($name);
        $status->setContext($context);
        $status->setVisibility('1');
        $status->setNotify(1);
        $status->setSystem(0);
        $status->setColor('');

        $this->manager->persist($status);
        $this->manager->flush();

        $request?->attributes->set($key, $status);
        return $status;
    }

    private function matches(Status $status, $name, $context): bool
    {
        return $status->getContext() === $context
            && strcasecmp((string) $status->getStatus(), (string) $name) === 0;
    }
}
