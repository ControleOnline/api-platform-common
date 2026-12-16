<?php

namespace ControleOnline\Tests\Command;

use ControleOnline\Command\TenantDomainAddCommand;
use PHPUnit\Framework\TestCase;

final class TenantDomainAddCommandTest extends TestCase
{
    public function testHostsAreNormalizedAndValidated(): void
    {
        self::assertSame('www.example.com', TenantDomainAddCommand::normalizeHost(' WWW.Example.com '));
        self::assertSame('example.com.br', TenantDomainAddCommand::normalizeHost('example.com.br'));
        self::assertNull(TenantDomainAddCommand::normalizeHost('http://example.com'));
        self::assertNull(TenantDomainAddCommand::normalizeHost('example'));
        self::assertNull(TenantDomainAddCommand::normalizeHost("example.com'; DROP"));
    }
}
