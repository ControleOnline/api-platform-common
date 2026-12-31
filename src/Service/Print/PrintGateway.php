<?php

namespace ControleOnline\Service\Print;

/**
 * Gateway model of the printers (api-platform-integration#637): the printer's config names the device that
 * prints for it (`print-gateway-device`, the Device::device id); other devices only send the job to the
 * gateway. It is off per printer until `print-gateway-enforced` is on, so nothing changes by default.
 */
final class PrintGateway
{
    public const DEVICE_KEY = 'print-gateway-device';
    public const ENFORCED_KEY = 'print-gateway-enforced';

    /** The gateway device id of a printer config, or null when none is set or the model is not enforced. */
    public static function gatewayOf(array $configs): ?string
    {
        if (!in_array($configs[self::ENFORCED_KEY] ?? null, [true, 1, '1', 'true'], true)) {
            return null;
        }
        $gateway = trim((string) ($configs[self::DEVICE_KEY] ?? ''));

        return $gateway === '' ? null : $gateway;
    }

    /** Whether `$claimer` may take the printer's spools: always, unless the printer has an enforced gateway. */
    public static function allows(array $configs, string $claimer): bool
    {
        $gateway = self::gatewayOf($configs);

        return $gateway === null || strcasecmp($gateway, trim($claimer)) === 0;
    }
}
