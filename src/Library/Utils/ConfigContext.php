<?php

namespace ControleOnline\Library\Utils;

/**
 * Config context: groups related configs of a company (e.g. every Itau Shopline credential)
 * through the config.context column instead of a configKey prefix (app-community#1800).
 *
 * Rows written before the column existed keep context NULL until backfilled, so readers
 * fall back to the legacy "<context>-" key prefix for them (see ConfigRepository).
 */
final class ConfigContext
{
    public const ITAU_SHOPLINE = 'itau-shopline';
    public const MAUTIC = 'mautic';
    public const PROVIDER = 'provider';

    /** Contexts that used to be resolved by key prefix; longest first so the most specific wins. */
    public const KNOWN_CONTEXTS = [
        self::ITAU_SHOPLINE,
        self::MAUTIC,
        self::PROVIDER,
    ];

    public const MAX_LENGTH = 100;

    public static function normalize(?string $context): ?string
    {
        $context = strtolower(trim((string) $context));
        if ($context === '') {
            return null;
        }

        return substr($context, 0, self::MAX_LENGTH);
    }

    /**
     * Context implied by a legacy prefixed key ("mautic-url" => "mautic"), or null when the key
     * does not belong to a known context.
     */
    public static function fromKey(?string $configKey): ?string
    {
        $configKey = strtolower(trim((string) $configKey));
        if ($configKey === '') {
            return null;
        }

        $contexts = self::KNOWN_CONTEXTS;
        usort($contexts, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($contexts as $context) {
            if (str_starts_with($configKey, $context . '-')) {
                return $context;
            }
        }

        return null;
    }

    /** LIKE pattern matching the legacy prefixed keys of a context, with wildcards escaped. */
    public static function legacyKeyPattern(string $context): string
    {
        return addcslashes($context, '\%_') . '-%';
    }
}
