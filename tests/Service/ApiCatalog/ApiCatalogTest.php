<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service\ApiCatalog;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\Metadata\Resource\ResourceNameCollection;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use ControleOnline\Service\ApiCatalog\ApiCatalog;
use ControleOnline\Service\ApiCatalog\ApiCatalogContributorInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ApiCatalogTest extends TestCase
{
    public function testListsReadsTheUserMayCallAndDeclaredEndpoints(): void
    {
        self::assertSame(
            ['GET /things', 'GET /shop/items/{id}', 'POST /shop/stock', 'GET /shop/sync'],
            $this->keys($this->catalog()->operations())
        );
    }

    public function testWritesAreLeftOutWithoutTheWriteScope(): void
    {
        self::assertSame(['GET /things', 'GET /shop/items/{id}'], $this->keys($this->catalog()->operations(false)));
    }

    #[DataProvider('requests')]
    public function testAllowsExactlyWhatIsListed(bool $expected, string $method, string $path, bool $mayWrite, ?string $operation): void
    {
        $request = Request::create($path, $method);
        if ($operation !== null) {
            $request->attributes->add(['_api_resource_class' => \stdClass::class, '_api_operation_name' => $operation]);
        }

        self::assertSame($expected, $this->catalog()->allows($request, $mayWrite));
    }

    public static function requests(): iterable
    {
        yield 'listed resource' => [true, 'GET', '/things', false, 'list'];
        yield 'resource denied to the user' => [false, 'GET', '/things/1', true, 'secret'];
        yield 'REST mutation is not open' => [false, 'POST', '/things', true, 'create'];
        yield 'unknown operation' => [false, 'GET', '/things', true, 'missing'];
        yield 'declared read' => [true, 'GET', '/shop/items/10', false, null];
        yield 'declared read, deeper path' => [false, 'GET', '/shop/items/10/secret', true, null];
        yield 'declared write without scope' => [false, 'POST', '/shop/stock', false, null];
        yield 'declared write with scope' => [true, 'POST', '/shop/stock', true, null];
        yield 'write served by GET without scope' => [false, 'GET', '/shop/sync', false, null];
        yield 'method not declared' => [false, 'DELETE', '/shop/stock', true, null];
        yield 'controller nobody declared' => [false, 'GET', '/debug', true, null];
        yield 'internal path, even if declared' => [false, 'GET', '/oauth/authorize', true, null];
    }

    /** @return list<string> */
    private function keys(array $operations): array
    {
        return array_map(static fn (array $operation): string => $operation['method'] . ' ' . $operation['path'], $operations);
    }

    private function catalog(): ApiCatalog
    {
        $names = $this->createStub(ResourceNameCollectionFactoryInterface::class);
        $names->method('create')->willReturn(new ResourceNameCollection([\stdClass::class]));
        $metadata = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $metadata->method('create')->willReturn(new ResourceMetadataCollection(\stdClass::class, [new ApiResource(operations: [
            'list' => new GetCollection(uriTemplate: '/things{._format}', shortName: 'Thing', name: 'list'),
            'secret' => new Get(uriTemplate: '/things/{id}', shortName: 'Thing', security: 'denied', name: 'secret'),
            'create' => new Post(uriTemplate: '/things', shortName: 'Thing', name: 'create'),
        ])]));
        $checker = $this->createStub(ResourceAccessCheckerInterface::class);
        $checker->method('isGranted')->willReturn(false);
        $contributor = new class implements ApiCatalogContributorInterface {
            public function endpoints(): array
            {
                return [
                    'GET /shop/items/{id}' => ['resource' => 'Shop'],
                    'POST /shop/stock' => ['resource' => 'Shop', 'write' => true],
                    'GET /shop/sync' => ['resource' => 'Shop', 'write' => true],
                    'GET /oauth/authorize' => ['resource' => 'Shop'],
                ];
            }
        };

        return new ApiCatalog([$contributor], $names, $metadata, null, $checker, null, ['/oauth']);
    }
}
