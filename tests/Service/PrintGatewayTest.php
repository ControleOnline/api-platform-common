<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\Print\PrintGateway;
use PHPUnit\Framework\TestCase;

final class PrintGatewayTest extends TestCase
{
    public function testOffByDefault(): void
    {
        self::assertNull(PrintGateway::gatewayOf([]));
        self::assertNull(PrintGateway::gatewayOf(['print-gateway-device' => 'tablet-440']));
        self::assertTrue(PrintGateway::allows(['print-gateway-device' => 'tablet-440'], 'celular-450'));
    }

    public function testEnforcedGatewayOnlyPrintsForItself(): void
    {
        $configs = ['print-gateway-device' => 'tablet-440', 'print-gateway-enforced' => '1'];
        self::assertSame('tablet-440', PrintGateway::gatewayOf($configs));
        self::assertTrue(PrintGateway::allows($configs, 'TABLET-440'));
        self::assertFalse(PrintGateway::allows($configs, 'celular-450'));
    }

    public function testEnforcedWithoutGatewayAllowsEveryone(): void
    {
        self::assertTrue(PrintGateway::allows(['print-gateway-enforced' => true], 'any'));
    }
}
