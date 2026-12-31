<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service\ApiCatalog;

use ControleOnline\Service\ApiCatalog\EndpointInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class EndpointInputTest extends TestCase
{
    private const READ = [
        'params' => ['id' => ['type' => 'integer', 'minimum' => 1]],
        'query' => [
            'company_id' => ['type' => 'integer', 'minimum' => 1],
            'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            'statuses' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['A', 'B']], 'maxItems' => 2],
        ],
        'required' => ['company_id'],
    ];
    private const WRITE = ['body' => [
        'type' => 'object',
        'properties' => [
            'price' => ['type' => 'number', 'exclusiveMinimum' => 0],
            'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 5],
            'due' => ['type' => ['string', 'null'], 'pattern' => '^\d{4}$'],
        ],
        'required' => ['price'],
        'additionalProperties' => false,
    ]];

    public function testReadsTypedQueryAndPathValues(): void
    {
        self::assertSame(
            ['id' => 7, 'company_id' => 3, 'statuses' => ['A']],
            EndpointInput::read($this->read('?company_id=3&statuses[]=A', '7'), self::READ)
        );
    }

    public function testReadsBody(): void
    {
        self::assertSame(['price' => 9.5, 'sku' => 'ab'], EndpointInput::read($this->write('{"price":9.5,"sku":" ab "}'), self::WRITE));
    }

    public function testNullClearsAFieldThatAcceptsIt(): void
    {
        self::assertSame(['price' => 1, 'due' => null], EndpointInput::read($this->write('{"price":1,"due":null}'), self::WRITE));
        self::assertSame(['price' => 1, 'due' => '2027'], EndpointInput::read($this->write('{"price":1,"due":"2027"}'), self::WRITE));
        self::assertSame(['price' => 1], EndpointInput::read($this->write('{"price":1,"sku":null}'), self::WRITE));
    }

    #[DataProvider('invalidReads')]
    public function testRefusesInvalidReads(string $query, string $id, string $message): void
    {
        $this->expectExceptionMessage($message);
        EndpointInput::read($this->read($query, $id), self::READ);
    }

    public static function invalidReads(): iterable
    {
        yield 'missing' => ['', '1', 'company_id is required'];
        yield 'not a number' => ['?company_id=1abc', '1', 'company_id is invalid'];
        yield 'array instead of number' => ['?company_id[]=1', '1', 'company_id is invalid'];
        yield 'above maximum' => ['?company_id=1&page_size=101', '1', 'page_size is invalid'];
        yield 'outside enum' => ['?company_id=1&statuses[]=C', '1', 'statuses is invalid'];
        yield 'too many' => ['?company_id=1&statuses[]=A&statuses[]=B&statuses[]=A', '1', 'statuses is invalid'];
        yield 'path' => ['?company_id=1', '0', 'id is invalid'];
    }

    #[DataProvider('invalidBodies')]
    public function testRefusesInvalidBodies(string $body, string $message): void
    {
        $this->expectExceptionMessage($message);
        EndpointInput::read($this->write($body), self::WRITE);
    }

    public static function invalidBodies(): iterable
    {
        yield 'malformed' => ['{', 'A JSON object is expected'];
        yield 'list' => ['[1]', 'A JSON object is expected'];
        yield 'missing' => ['{}', 'price is required'];
        yield 'zero price' => ['{"price":0}', 'price is invalid'];
        yield 'text price' => ['{"price":"9"}', 'price is invalid'];
        yield 'too long' => ['{"price":1,"sku":"abcdef"}', 'sku is invalid'];
        yield 'pattern' => ['{"price":1,"due":"2027x"}', 'due is invalid'];
        yield 'unknown field' => ['{"price":1,"admin":true}', 'Unknown field: admin'];
    }

    private function read(string $query, string $id): Request
    {
        $request = Request::create('/shop/items/' . $id . $query);
        $request->attributes->set('id', $id);

        return $request;
    }

    private function write(string $body): Request
    {
        return Request::create('/shop/price', 'POST', content: $body);
    }
}
