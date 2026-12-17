<?php

namespace ControleOnline\Library\Utils;

/**
 * Credentials used only by the server (marketplace OAuth, webhook secrets, certificate password).
 * They are never returned by the API: the reader gets a marker that tells the value is filled, and
 * saving the marker keeps the stored value. Keys the apps need at runtime (payment devices, maps)
 * are not listed here.
 */
final class ServerOnlyConfig
{
    public const MASK = '••••••••';

    private const KEY_PATTERN = '/^(?:'
        . 'OAUTH_\w*(?:SECRET|PARTNER_KEY|TOKEN)'
        . '|IFOOD_WEBHOOK_SECRET'
        . '|GOOGLE_ADS_DEVELOPER_TOKEN'
        . '|(?:mercado[-_]?livre|shopee|amazon-sp|linkedin|whatsapp-cloud)[-_](?:[a-z]+[-_])*(?:token|secret)'
        . '|receita-federal-certificate-password'
        . ')$/i';

    public static function matches(?string $key): bool
    {
        return preg_match(self::KEY_PATTERN, (string) $key) === 1;
    }

    public static function readable(?string $key, string $value): string
    {
        return $value !== '' && self::matches($key) ? self::MASK : $value;
    }
}
