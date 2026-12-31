<?php

declare(strict_types=1);

namespace ControleOnline\Controller;

use ControleOnline\Service\ApiCatalog\ApiAreas;
use ControleOnline\Service\ApiCatalog\ApiCatalog;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Endpoints the authenticated user may call, for clients that build themselves from the API (api-community#1144). */
#[IsGranted('ROLE_HUMAN')]
final class ApiCatalogController
{
    public function __construct(private readonly ApiCatalog $catalog)
    {
    }

    #[Route('/api-catalog', name: 'controleonline_api_catalog', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        // Set by the OAuth layer for delegated tokens; other callers already act with their full access.
        $scopes = $request->attributes->get('oauth_scopes');
        $includeWrites = !is_string($scopes) || in_array('mcp:write', explode(' ', $scopes), true);

        return new JsonResponse(
            ['areas' => ApiAreas::LABELS, 'operations' => $this->catalog->operations($includeWrites)],
            headers: ['Cache-Control' => 'private, no-store']
        );
    }
}
