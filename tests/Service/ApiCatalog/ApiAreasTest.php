<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service\ApiCatalog;

use ControleOnline\Service\ApiCatalog\ApiAreas;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApiAreasTest extends TestCase
{
    #[DataProvider('files')]
    public function testAreaIsTheModuleThatOwnsTheClass(string $area, string $file): void
    {
        self::assertSame($area, ApiAreas::ofFile($file));
    }

    public static function files(): iterable
    {
        yield 'module' => ['orders', '/home/x/sistemas/controleonline/api/vendor/controleonline/orders/src/Entity/Order.php'];
        yield 'health' => ['health', '/app/vendor/controleonline/health/src/Entity/HealthMetric.php'];
        yield 'Windows' => ['financial', 'D:\\ControleOnline\\api\\vendor\\controleonline\\financial\\src\\Entity\\Invoice.php'];
        yield 'module without an area' => ['system', '/app/vendor/controleonline/common/src/Entity/File.php'];
        yield 'application class' => ['system', '/srv/controleonline/api/src/Entity/X.php'];
        yield 'internal class' => ['system', ''];
    }

    public function testKeywordsTranslateEveryWordOfTheResource(): void
    {
        self::assertSame('fatura conta cobrança boleto pedido venda', ApiAreas::keywords('OrderInvoice'));
        self::assertSame('', ApiAreas::keywords('Mediawiki'));
    }
}
