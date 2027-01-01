<?php

namespace ControleOnline\Controller;

use ControleOnline\Entity\Spool;
use ControleOnline\Entity\People;
use ControleOnline\Service\FileService;
use ControleOnline\Service\HydratorService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\Security;
use ControleOnline\Service\PrintService;
use Exception;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class PrintController extends AbstractController
{
    public function __construct(
        private PrintService $printService,
        private HydratorService $hydratorService,
        private FileService $fileService
    ) {}
    /** Body: {device, people, content (base64 ESC/POS), type?}. Returns the queued spool. */
    #[Route('/print/raw', name: "print_raw", methods: ["POST"])]
    #[Security("is_granted('ROLE_HUMAN')")]
    public function addRaw(Request $request): JsonResponse
    {
        try {
            $payload = json_decode((string) $request->getContent(), true);
            $payload = is_array($payload) ? $payload : [];

            $provider = $this->fileService->resolvePeopleReference($payload['people'] ?? null);
            if (!$provider instanceof People) {
                return new JsonResponse(['error' => 'people is required.'], Response::HTTP_BAD_REQUEST);
            }

            $spool = $this->printService->addRawToSpool(
                (string) ($payload['device'] ?? ''),
                $provider,
                (string) ($payload['content'] ?? ''),
                isset($payload['type']) ? (string) $payload['type'] : null
            );

            return new JsonResponse(
                $this->hydratorService->item(Spool::class, $spool->getId(), 'spool_item:read'),
                Response::HTTP_OK
            );
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (Exception $e) {
            return new JsonResponse($this->hydratorService->error($e));
        }
    }

    #[Route('/print/{id}/done', name: "print_done", methods: ["PUT"])]
    #[Security("is_granted('ROLE_HUMAN')")]
    public function makePrintDone(Spool $spool): JsonResponse
    {
        try {
            $this->printService->makePrintDone($spool);
            return new JsonResponse([
                'success' => true,
                'message' => 'Print spool removed',
            ], Response::HTTP_OK);
        } catch (Exception $e) {
            return new JsonResponse($this->hydratorService->error($e));
        }
    }

    /** Body: {device}. 200 = this device owns the job and must print it; 409 = someone else has it. */
    #[Route('/spools/{id}/claim', name: "spool_claim", methods: ["POST"], requirements: ['id' => '\d+'])]
    #[Security("is_granted('ROLE_HUMAN')")]
    public function claim(Spool $spool, Request $request): JsonResponse
    {
        $claimer = $this->claimer($request);
        if ($claimer === '') {
            return new JsonResponse(['error' => 'device is required.'], Response::HTTP_BAD_REQUEST);
        }
        try {
            if (!$this->printService->claimAllowed($spool, $claimer)) {
                // The printer names another device as its gateway: this one only sends jobs to it.
                return new JsonResponse(['success' => false, 'claimed' => false, 'error' => 'not_gateway'], Response::HTTP_FORBIDDEN);
            }
            if ($this->printService->claimSpool($spool, $claimer)) {
                return new JsonResponse(['success' => true, 'claimed' => true], Response::HTTP_OK);
            }
            return new JsonResponse(['success' => false, 'claimed' => false], Response::HTTP_CONFLICT);
        } catch (Exception $e) {
            return new JsonResponse($this->hydratorService->error($e));
        }
    }

    /** Body: {device}. Returns the reserved spool to the queue (print failed). */
    #[Route('/spools/{id}/release', name: "spool_release", methods: ["POST"], requirements: ['id' => '\d+'])]
    #[Security("is_granted('ROLE_HUMAN')")]
    public function release(Spool $spool, Request $request): JsonResponse
    {
        $claimer = $this->claimer($request);
        if ($claimer === '') {
            return new JsonResponse(['error' => 'device is required.'], Response::HTTP_BAD_REQUEST);
        }
        try {
            $released = $this->printService->releaseSpool($spool, $claimer);
            return new JsonResponse(['success' => true, 'released' => $released], Response::HTTP_OK);
        } catch (Exception $e) {
            return new JsonResponse($this->hydratorService->error($e));
        }
    }

    private function claimer(Request $request): string
    {
        $payload = json_decode((string) $request->getContent(), true);
        $device = is_array($payload) ? ($payload['device'] ?? '') : '';
        return is_scalar($device) ? trim((string) $device) : '';
    }
}
