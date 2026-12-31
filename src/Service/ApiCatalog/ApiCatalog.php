<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Endpoints the current user may call through a client that builds itself from the API, such as the MCP
 * (api-community#549, #1144). Served by GET /api-catalog.
 *
 * - REST: every HTTP operation API Platform describes is listed automatically.
 * - Custom controllers: only when declared by the module that owns them (ApiCatalogContributorInterface).
 * - Never listed: operations hidden from the docs (openapi: false) or marked extraProperties: {mcp: false},
 *   internal paths, and operations whose resource security denies the current user.
 * - Mutations: only the declared ones with write: true, unless $writeEnabled opens every REST mutation.
 *
 * The same rules answer allows(): a delegated token reaches nothing that is not listed.
 */
class ApiCatalog
{
    /** Controllers API Platform uses for its own (REST) operations. */
    private const REST_CONTROLLERS = ['api_platform.action.placeholder', 'api_platform.symfony.main_controller'];
    private const NOT_EXPOSED_CONTROLLER = 'api_platform.action.not_exposed';
    private const FILTER_TYPES = ['int' => 'integer', 'integer' => 'integer', 'float' => 'number', 'bool' => 'boolean',
        'boolean' => 'boolean', 'array' => 'array', 'string' => 'string'];

    private const READ_METHODS = ['GET', 'HEAD'];

    /** @var array<string, array<string, mixed>>|null declared endpoints, keyed by "METHOD /path" */
    private ?array $declared = null;

    /**
     * @param iterable<ApiCatalogContributorInterface> $contributors
     * @param list<string> $excludedPaths path prefixes never exposed
     */
    public function __construct(
        private readonly iterable $contributors = [],
        private readonly ?object $resourceNameCollectionFactory = null,
        private readonly ?object $resourceMetadataCollectionFactory = null,
        private readonly ?object $filterLocator = null, // PSR-11 locator of the API Platform filters
        private readonly ?object $resourceAccessChecker = null,
        private readonly ?RequestStack $requestStack = null,
        private readonly array $excludedPaths = [],
        private readonly bool $writeEnabled = false,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function operations(bool $includeWrites = true): array
    {
        $operations = $this->resourceNameCollectionFactory !== null && $this->resourceMetadataCollectionFactory !== null
            ? $this->resourceOperations()
            : [];

        // When API Platform describes the same method and path, that entry (with its security check) wins.
        $seen = [];
        foreach ($operations as $operation) {
            $seen[$operation['method'] . ' ' . $operation['path']] = true;
        }
        foreach ($this->declared() as $key => $config) {
            $entry = $this->customEntry($key, $config);
            if ($entry !== null && !isset($seen[$entry['method'] . ' ' . $entry['path']])) {
                $operations[] = $entry;
            }
        }

        return array_values(array_filter(
            $operations,
            fn (array $operation): bool => $this->isRead($operation) || ($includeWrites && $this->isAllowedWrite($operation))
        ));
    }

    /** Whether the routed request is one of the operations above, for the current user. */
    public function allows(Request $request, bool $mayWrite): bool
    {
        $entry = $this->routedOperation($request);

        return $entry !== null && ($this->isRead($entry) || ($mayWrite && $this->isAllowedWrite($entry)));
    }

    /** @return array<string, mixed>|null */
    private function routedOperation(Request $request): ?array
    {
        $method = $request->getMethod() === 'HEAD' ? 'GET' : $request->getMethod();
        $resourceClass = $request->attributes->get('_api_resource_class');
        if (is_string($resourceClass) && $this->resourceMetadataCollectionFactory !== null) {
            try {
                $operation = $this->resourceMetadataCollectionFactory->create($resourceClass)
                    ->getOperation((string) $request->attributes->get('_api_operation_name'));
            } catch (\Throwable) {
                return null;
            }

            return $this->entry($resourceClass, $operation);
        }

        foreach ($this->declared() as $key => $config) {
            $entry = $this->customEntry($key, $config);
            if ($entry !== null && $entry['method'] === $method
                && preg_match(self::pattern($entry['path']), $request->getPathInfo()) === 1) {
                return $entry;
            }
        }

        return null;
    }

    private static function pattern(string $path): string
    {
        return '#^' . preg_replace('/\\\\\{[^}]+\\\\\}/', '[^/]+', preg_quote($path, '#')) . '$#D';
    }

    /** @param array<string, mixed> $operation */
    private function isRead(array $operation): bool
    {
        return in_array($operation['method'], self::READ_METHODS, true) && ($operation['write'] ?? false) !== true;
    }

    /** @param array<string, mixed> $operation */
    private function isAllowedWrite(array $operation): bool
    {
        return $this->writeEnabled || ($operation['write'] ?? false) === true;
    }

    /** @return array<string, array<string, mixed>> */
    private function declared(): array
    {
        if ($this->declared === null) {
            $this->declared = [];
            foreach ($this->contributors as $contributor) {
                $this->declared += $contributor->endpoints();
            }
        }

        return $this->declared;
    }

    /** @return list<array<string, mixed>> operations API Platform describes (REST automatic, custom declared) */
    private function resourceOperations(): array
    {
        $operations = [];
        foreach ($this->resourceNameCollectionFactory->create() as $resourceClass) {
            try {
                $resources = $this->resourceMetadataCollectionFactory->create($resourceClass);
            } catch (\Throwable $e) {
                // One broken resource must not hide the others.
                $this->logger?->warning('API catalog skipped a resource', ['class' => $resourceClass, 'exception_class' => $e::class]);
                continue;
            }
            foreach ($resources as $resource) {
                foreach ($resource->getOperations() ?? [] as $operation) {
                    $entry = $this->entry((string) $resourceClass, $operation);
                    if ($entry !== null) {
                        $operations[] = $entry;
                    }
                }
            }
        }

        return $operations;
    }

    /** @return array<string, mixed>|null */
    private function entry(string $resourceClass, object $operation): ?array
    {
        if (!method_exists($operation, 'getMethod') || !method_exists($operation, 'getUriTemplate')) {
            return null; // GraphQL and other non-HTTP operations
        }
        $method = strtoupper((string) $operation->getMethod());
        $path = self::path((string) ($operation->getRoutePrefix() ?? '') . (string) ($operation->getUriTemplate() ?? ''));
        $resource = (string) ($operation->getShortName() ?? self::shortName($resourceClass));
        $extra = $operation->getExtraProperties() ?? [];

        if ($path === '' || $method === '' || ($extra['mcp'] ?? null) === false || $operation->getOpenapi() === false
            || $this->excludedPath($path)) {
            return null;
        }

        $controller = $operation->getController();
        if ($controller === self::NOT_EXPOSED_CONTROLLER || str_ends_with($operation::class, '\\NotExposed')) {
            return null;
        }
        $custom = is_string($controller) && $controller !== '' && !in_array($controller, self::REST_CONTROLLERS, true);
        $config = $this->declared()[$method . ' ' . $path] ?? null;
        if ($custom && !is_array($config)) {
            return null; // custom controllers only when declared
        }

        if (!$this->granted($resourceClass, $operation->getSecurity())) {
            return null;
        }

        $collection = str_ends_with($operation::class, '\\GetCollection')
            || (interface_exists('ApiPlatform\\Metadata\\CollectionOperationInterface')
                && is_a($operation, 'ApiPlatform\\Metadata\\CollectionOperationInterface'));

        $entry = [
            'area' => is_string($config['area'] ?? null) ? ApiAreas::known($config['area']) : ApiAreas::ofClass($resourceClass),
            'resource' => $resource,
            'keywords' => ApiAreas::keywords($resource),
            'method' => $method,
            'path' => $path,
            'collection' => $collection,
            'kind' => $custom ? 'custom' : 'rest',
            'description' => (string) ($operation->getDescription() ?? ''),
            'query' => $method === 'GET' && $collection && !$custom
                ? $this->filters($resourceClass, (array) ($operation->getFilters() ?? []))
                : [],
            'body' => in_array($method, ['POST', 'PUT', 'PATCH'], true) && !$custom
                ? ['type' => 'object', 'description' => "Fields of {$resource} as accepted by the API (JSON). Relations are IRIs, e.g. \"/people/1\"."]
                : null,
        ];

        if (is_array($config)) {
            $entry['description'] = (string) ($config['description'] ?? $entry['description']);
            $entry['query'] = is_array($config['query'] ?? null) ? $config['query'] : [];
            $entry['body'] = is_array($config['body'] ?? null) ? $config['body'] : null;
            $entry['required'] = self::stringList($config['required'] ?? null);
            $entry['write'] = ($config['write'] ?? false) === true;
            $entry['params'] = is_array($config['params'] ?? null) ? $config['params'] : [];
        }

        return $entry;
    }

    /**
     * One custom endpoint declared by its module ("METHOD /path"), with no API Platform
     * operation behind it. Invalid declarations and excluded paths/resources are skipped, never listed.
     *
     * @return array<string, mixed>|null
     */
    private function customEntry(string $key, mixed $config): ?array
    {
        if (!is_array($config) || preg_match('#^(GET|HEAD|POST|PUT|PATCH|DELETE) (/\S*)$#', trim($key), $matches) !== 1) {
            return null;
        }
        [, $method, $path] = $matches;
        $path = self::path($path);
        $resource = is_string($config['resource'] ?? null) && $config['resource'] !== '' ? $config['resource'] : 'Custom';
        if ($path === '' || $this->excludedPath($path)) {
            return null;
        }

        $entry = [
            'area' => ApiAreas::known((string) ($config['area'] ?? '')),
            'resource' => $resource,
            'keywords' => trim(ApiAreas::keywords($resource) . ' ' . (string) ($config['keywords'] ?? '')),
            'method' => $method,
            'path' => $path,
            'collection' => ($config['collection'] ?? false) === true,
            'kind' => 'custom',
            'description' => (string) ($config['description'] ?? ''),
            'query' => is_array($config['query'] ?? null) ? $config['query'] : [],
            'body' => is_array($config['body'] ?? null) ? $config['body'] : null,
            'required' => self::stringList($config['required'] ?? null),
            'write' => ($config['write'] ?? false) === true,
            'params' => is_array($config['params'] ?? null) ? $config['params'] : [],
        ];

        return $entry;
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        return is_array($value)
            ? array_values(array_filter($value, static fn (mixed $item): bool => is_string($item) && $item !== ''))
            : [];
    }

    /**
     * Query parameters of the collection filters, as API Platform describes them.
     *
     * @param list<string> $filterIds
     * @return array<string, array<string, mixed>>
     */
    private function filters(string $resourceClass, array $filterIds): array
    {
        $query = [];
        foreach ($filterIds as $filterId) {
            if ($this->filterLocator === null || !is_string($filterId) || !$this->filterLocator->has($filterId)) {
                continue;
            }
            try {
                $description = $this->filterLocator->get($filterId)->getDescription($resourceClass);
            } catch (\Throwable) {
                continue;
            }
            foreach ((array) $description as $parameter => $definition) {
                if (!is_string($parameter) || !is_array($definition)) {
                    continue;
                }
                $type = self::FILTER_TYPES[strtolower((string) ($definition['type'] ?? 'string'))] ?? 'string';
                $schema = ['type' => $type];
                if ($type === 'array' || str_ends_with($parameter, '[]')) {
                    $schema = ['type' => 'array', 'items' => ['type' => 'string']];
                }
                if (is_string($definition['description'] ?? null) && $definition['description'] !== '') {
                    $schema['description'] = $definition['description'];
                }
                $query[$parameter] = $schema;
            }
        }

        return $query;
    }

    /** Resource security of the operation, evaluated without an object; expressions that need one are left to the API. */
    private function granted(string $resourceClass, ?string $expression): bool
    {
        if ($expression === null || $expression === '' || $this->resourceAccessChecker === null) {
            return true;
        }
        try {
            return (bool) $this->resourceAccessChecker->isGranted($resourceClass, $expression, [
                'object' => null,
                'previous_object' => null,
                'request' => $this->requestStack?->getCurrentRequest(),
            ]);
        } catch (\Throwable $e) {
            // Listed anyway (expression needs an object, etc.): the API checks it again on the call.
            $this->logger?->info('API catalog could not pre-check an operation security', ['class' => $resourceClass, 'exception_class' => $e::class]);

            return true;
        }
    }

    private function excludedPath(string $path): bool
    {
        foreach ($this->excludedPaths as $prefix) {
            if (is_string($prefix) && $prefix !== '' && str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** "/people/{id}{._format}" -> "/people/{id}" */
    public static function path(string $uriTemplate): string
    {
        $path = str_replace('{._format}', '', $uriTemplate);

        return $path === '' ? '' : '/' . ltrim($path, '/');
    }

    private static function shortName(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }
}
