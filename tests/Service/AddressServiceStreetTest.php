<?php

namespace ControleOnline\Common\Tests\Service;

use ControleOnline\Entity\Cep;
use ControleOnline\Entity\District;
use ControleOnline\Entity\Street;
use ControleOnline\Service\AddressService;
use ControleOnline\Service\PeopleService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/** street_2 allows one street per district: another CEP must reuse it, not insert it again. */
final class AddressServiceStreetTest extends TestCase
{
    public function testStreetOfTheSameDistrictWithAnotherCepIsReused(): void
    {
        $saved = new Street();
        self::assertSame($saved, $this->discover(static fn (array $by): ?Street => isset($by['cep']) ? null : $saved, false));
    }

    public function testExactCepComesFirst(): void
    {
        $exact = new Street();
        self::assertSame($exact, $this->discover(static fn (array $by): Street => isset($by['cep']) ? $exact : new Street(), false));
    }

    public function testUnknownStreetIsCreated(): void
    {
        self::assertSame('Rua Nova', $this->discover(static fn (): ?Street => null, true)->getStreet());
    }

    private function discover(\Closure $find, bool $creates): Street
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturnCallback($find);
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);
        $manager->expects($creates ? self::once() : self::never())->method('persist');

        return (new AddressService($manager, $this->createStub(PeopleService::class), $this->createStub(AuthorizationCheckerInterface::class)))
            ->discoveryStreet(new Cep(), new District(), 'Rua Nova');
    }
}
