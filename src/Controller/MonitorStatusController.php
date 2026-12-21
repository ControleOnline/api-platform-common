<?php

namespace ControleOnline\Controller;

use ControleOnline\Service\Monitor\MonitorStatusService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Public status page data (app-community#2056). Open without login (access_control PUBLIC_ACCESS in the app);
 * the API decides what each caller sees: superadmin (ROLE_SUPER) gets every item, anyone else only the items
 * C3PO marks as public.
 */
class MonitorStatusController
{
    public function __construct(
        private MonitorStatusService $status,
        private AuthorizationCheckerInterface $authorization,
    ) {
    }

    #[Route('/monitor/status', name: 'monitor_status', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        $full = $this->authorization->isGranted('ROLE_SUPER');
        $body = $this->status->get($full);

        $response = null === $body
            ? new JsonResponse(['error' => 'status_unavailable'], 503)
            : new JsonResponse($body);
        // The answer depends on who asks: never let a shared cache hand the full view to a visitor.
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->setVary(['Authorization']);

        return $response;
    }
}
