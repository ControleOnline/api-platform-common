<?php

namespace ControleOnline\Tests\Library\Utils;

use ControleOnline\Library\Utils\ConfigContext;
use PHPUnit\Framework\TestCase;

class ConfigContextTest extends TestCase
{
    public function testFromKeyResolvesKnownPrefixes(): void
    {
        self::assertSame('itau-shopline', ConfigContext::fromKey('itau-shopline-merchant'));
        self::assertSame('mautic', ConfigContext::fromKey('mautic-url'));
        self::assertSame('provider', ConfigContext::fromKey('provider-signature'));
    }

    public function testFromKeyIgnoresUnknownOrBareKeys(): void
    {
        self::assertNull(ConfigContext::fromKey('pos-cash-wallet'));
        self::assertNull(ConfigContext::fromKey('mautic'));
        self::assertNull(ConfigContext::fromKey(''));
        self::assertNull(ConfigContext::fromKey(null));
    }

    public function testNormalize(): void
    {
        self::assertSame('clicksign', ConfigContext::normalize('  ClickSign '));
        self::assertNull(ConfigContext::normalize('   '));
        self::assertNull(ConfigContext::normalize(null));
        self::assertSame(ConfigContext::MAX_LENGTH, strlen((string) ConfigContext::normalize(str_repeat('a', 300))));
    }

    public function testLegacyKeyPatternEscapesWildcards(): void
    {
        self::assertSame('mautic-%', ConfigContext::legacyKeyPattern('mautic'));
        self::assertSame('a\_b\%-%', ConfigContext::legacyKeyPattern('a_b%'));
    }
}
