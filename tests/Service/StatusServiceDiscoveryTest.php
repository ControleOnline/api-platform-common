<?php
namespace ControleOnline\Common\Tests\Service;

use ControleOnline\Entity\Status;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\{EntityManagerInterface, EntityRepository};
use PHPUnit\Framework\TestCase;

/** ControleOnline/api-platform-common#159 */
final class StatusServiceDiscoveryTest extends TestCase
{
    /** @param Status[] $rows */
    private function service(array $rows, ?array &$persisted = null, ?array &$criteriaLog = null): StatusService
    {
        $persisted = [];
        $criteriaLog = [];
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturnCallback(function (array $criteria) use (&$rows, &$criteriaLog) {
            $criteriaLog[] = $criteria;
            foreach ($rows as $row) {
                if (isset($criteria['realStatus']) && $row->getRealStatus() !== $criteria['realStatus']) continue;
                if (isset($criteria['status']) && $row->getStatus() !== $criteria['status']) continue;
                if (isset($criteria['context']) && $row->getContext() !== $criteria['context']) continue;
                return $row;
            }
            return null;
        });
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);
        $manager->method('persist')->willReturnCallback(function ($entity) use (&$persisted, &$rows) {
            $persisted[] = $entity;
            $rows[] = $entity;
        });
        return new StatusService($manager);
    }

    public function testExactMatchIsReturned(): void
    {
        $processing = (new Status())->setRealStatus('pending')->setStatus('processing')->setContext('integration');
        $error = (new Status())->setRealStatus('pending')->setStatus('error')->setContext('integration');
        $service = $this->service([$processing, $error]);

        self::assertSame($error, $service->discoveryStatus('pending', 'error', 'integration'));
        self::assertSame($processing, $service->discoveryStatus('pending', 'processing', 'integration'));
    }

    public function testAnotherLabelWithTheSameRealStatusIsNotReused(): void
    {
        $processing = (new Status())->setRealStatus('pending')->setStatus('processing')->setContext('integration');
        $service = $this->service([$processing], $persisted, $criteria);

        $status = $service->discoveryStatus('pending', 'error', 'integration');

        self::assertNotSame($processing, $status);
        self::assertSame('error', $status->getStatus());
        self::assertSame('pending', $status->getRealStatus());
        self::assertSame('integration', $status->getContext());
        self::assertCount(1, $persisted);
        foreach ($criteria as $c) {
            self::assertArrayHasKey('status', $c, 'discoveryStatus must always filter by the requested label');
        }
    }

    public function testSameLabelInAnotherContextIsNotReused(): void
    {
        $orderPaid = (new Status())->setRealStatus('closed')->setStatus('paid')->setContext('order');
        $service = $this->service([$orderPaid], $persisted);

        $status = $service->discoveryStatus('closed', 'paid', 'invoice');

        self::assertNotSame($orderPaid, $status);
        self::assertSame('invoice', $status->getContext());
        self::assertCount(1, $persisted);
    }

    public function testUniqueKeyRowIsReusedInsteadOfViolatingIt(): void
    {
        $paid = (new Status())->setRealStatus('open')->setStatus('paid')->setContext('invoice');
        $service = $this->service([$paid], $persisted);

        self::assertSame($paid, $service->discoveryStatus('closed', 'paid', 'invoice'));
        self::assertCount(0, $persisted);
    }

    public function testCreatedStatusHasDefaults(): void
    {
        $service = $this->service([], $persisted);

        $status = $service->discoveryStatus('closed', 'not implemented', 'integration');

        self::assertCount(1, $persisted);
        self::assertSame('1', $status->getVisibility());
        self::assertSame('', $status->getColor());
    }
}
