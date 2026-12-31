<?php

namespace ControleOnline\Library\Theme;

/**
 * Per-screen color overrides (keys starting with "screen_" or "q-screen_") were removed from the
 * theme model (app-community#1460). Theme colors are global tokens only, so these keys are dropped
 * on every write and by the cleanup migration.
 */
final class ScreenThemeKeys
{
    private const PREFIXES = ['screen_', 'q-screen_'];

    public static function isScreenKey(mixed $key): bool
    {
        if (!is_string($key)) {
            return false;
        }
        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }
        return false;
    }

    public static function strip(array $colors): array
    {
        return array_filter($colors, static fn($key) => !self::isScreenKey($key), ARRAY_FILTER_USE_KEY);
    }

    public static function count(array $colors): int
    {
        return count($colors) - count(self::strip($colors));
    }
}
