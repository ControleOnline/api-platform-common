<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\HydratorService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Serializer\SerializerInterface;

/** Error payloads must not leak server internals (ControleOnline/ui-crm#98, P0 item 9). */
final class HydratorServiceErrorTest extends TestCase
{
    public function testErrorKeepsTheMessageAndHidesServerPaths(): void
    {
        $service = new HydratorService(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(SerializerInterface::class),
            new RequestStack(),
        );

        $payload = $service->error(new \Exception('Este contrato não tem assinantes', 7));
        $encoded = json_encode($payload);

        self::assertSame('Error', $payload['@type']);
        self::assertSame('Este contrato não tem assinantes', $payload['hydra:description']);
        self::assertSame(7, $payload['code']);
        self::assertArrayNotHasKey('trace', $payload);
        self::assertStringNotContainsString(basename(__FILE__), $encoded);
        self::assertStringNotContainsString('/src/', $encoded);
    }
}
