<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

use Symfony\Component\HttpFoundation\Request;

/**
 * Reads the input of a declared endpoint (ApiCatalogContributorInterface) and enforces its own schema, so what the
 * catalog promises is what the API accepts. Supports the JSON Schema subset the declarations use.
 */
final class EndpointInput
{
    /**
     * @param array<string, mixed> $endpoint declaration of the routed endpoint
     * @return array<string, mixed> typed values; absent optional fields are left out
     * @throws \InvalidArgumentException with a message safe to return to the client
     */
    public static function read(Request $request, array $endpoint): array
    {
        $values = [];
        foreach ($endpoint['params'] ?? [] as $name => $schema) {
            $values[$name] = self::value($name, self::fromText($request->attributes->get($name), $schema), $schema);
        }

        $query = $request->query->all();
        $required = $endpoint['required'] ?? [];
        foreach ((array) ($endpoint['query'] ?? []) as $name => $schema) {
            $raw = $query[$name] ?? null;
            if ($raw === null || $raw === '') {
                if (in_array($name, $required, true)) {
                    throw new \InvalidArgumentException("{$name} is required");
                }
                continue;
            }
            $values[$name] = self::value($name, self::fromText($raw, $schema), $schema);
        }

        return is_array($endpoint['body'] ?? null) ? $values + self::body($request, $endpoint['body']) : $values;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function body(Request $request, array $schema): array
    {
        $payload = json_decode($request->getContent() ?: '{}', true);
        if (!is_array($payload) || ($payload !== [] && array_is_list($payload))) {
            throw new \InvalidArgumentException('A JSON object is expected');
        }

        $properties = $schema['properties'] ?? [];
        $unknown = array_diff(array_keys($payload), array_keys($properties));
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown field: ' . implode(', ', $unknown));
        }

        $values = [];
        foreach ($properties as $name => $definition) {
            if (array_key_exists($name, $payload) && $payload[$name] === null && in_array('null', (array) ($definition['type'] ?? []), true)) {
                $values[$name] = null; // clears the field
                continue;
            }
            if (($payload[$name] ?? null) === null || $payload[$name] === '') {
                if (in_array($name, $schema['required'] ?? [], true)) {
                    throw new \InvalidArgumentException("{$name} is required");
                }
                continue;
            }
            $values[$name] = self::value($name, $payload[$name], $definition);
        }

        return $values;
    }

    /** Query and path values arrive as text; anything that does not match the type is left for value() to refuse. */
    private static function fromText(mixed $raw, array $schema): mixed
    {
        if (($schema['type'] ?? null) === 'array') {
            return array_map(
                static fn (mixed $item): mixed => self::fromText($item, $schema['items'] ?? []),
                is_array($raw) ? array_values($raw) : [$raw]
            );
        }

        return is_string($raw) ? match ($schema['type'] ?? null) {
            'integer' => filter_var($raw, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) ?? $raw,
            'number' => is_numeric($raw) ? (float) $raw : $raw,
            'boolean' => filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $raw,
            default => $raw,
        } : $raw;
    }

    /** @param array<string, mixed> $schema */
    private static function value(string $name, mixed $value, array $schema): mixed
    {
        $type = is_array($schema['type'] ?? null) ? array_values(array_diff($schema['type'], ['null']))[0] ?? null : $schema['type'] ?? null;
        $valid = match ($type) {
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'string' => is_string($value),
            'array' => is_array($value) && array_is_list($value) && count($value) <= ($schema['maxItems'] ?? PHP_INT_MAX),
            default => true,
        };
        if ($valid && ($type === 'integer' || $type === 'number')) {
            $valid = $value >= ($schema['minimum'] ?? -INF) && $value <= ($schema['maximum'] ?? INF)
                && $value > ($schema['exclusiveMinimum'] ?? -INF);
        }
        if ($valid && $type === 'string') {
            $value = trim($value);
            $length = mb_strlen($value);
            $valid = $length >= ($schema['minLength'] ?? 0) && $length <= ($schema['maxLength'] ?? PHP_INT_MAX)
                && (!isset($schema['pattern']) || preg_match('~' . str_replace('~', '\~', $schema['pattern']) . '~uD', $value) === 1);
        }
        if (!$valid || (isset($schema['enum']) && !in_array($value, $schema['enum'], true))) {
            throw new \InvalidArgumentException("{$name} is invalid");
        }

        return $type === 'array'
            ? array_map(static fn (mixed $item): mixed => self::value($name, $item, $schema['items'] ?? []), $value)
            : $value;
    }
}
