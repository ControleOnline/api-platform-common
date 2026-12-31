<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Custom endpoints a module offers to catalog clients (operations of the MCP), declared next to the controller that serves them.
 * Implementations are found by autoconfiguration.
 */
#[AutoconfigureTag('controleonline.api_catalog')]
interface ApiCatalogContributorInterface
{
    /**
     * Keyed by "METHOD /path" (path as routed). The endpoint must check access by itself.
     *
     * - resource, description: grouping and what it does;
     * - query / body / params: JSON Schema of the query parameters, the JSON payload and the path parameters;
     * - required: required query or path parameters;
     * - write: true for anything that changes data, whatever the HTTP method;
     * - area: one of ApiAreas::LABELS; keywords: other words people use for it.
     *
     * @return array<string, array<string, mixed>>
     */
    public function endpoints(): array;
}
