<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Tests;

use SDKGenerator\Generator\Generation\PhpExecutableEmitter;
use SDKGenerator\Generator\Parsing\PostmanCollection;
use SDKGenerator\Generator\Parsing\SpecificationNormalizer;
use PHPUnit\Framework\TestCase;

/** Postman: variables from an exported environment, envelopes named after what they wrap, numeric path segments. */
final class PostmanEnvironmentAndEnvelopesTest extends TestCase
{
    private const string SCHEMA = 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json';

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private static function collection(array $items, array $variables = []): array
    {
        return ['info' => ['name' => 'Envelopes', 'schema' => self::SCHEMA], 'item' => $items, 'variable' => $variables];
    }

    /** @return array<string, mixed> */
    private static function example(string $method, string $url, mixed $body, int $code = 200): array
    {
        return ['name' => "$method $url", 'request' => ['method' => $method, 'url' => $url], 'response' => [[
            'name' => 'ok', 'code' => $code, 'header' => [['key' => 'Content-Type', 'value' => 'application/json']],
            'body' => json_encode($body, JSON_THROW_ON_ERROR),
        ]]];
    }

    /** @return array<string, mixed> */
    private static function document(array $collection, ?array $environment = null): array
    {
        return json_decode(json_encode((new PostmanCollection())->toOpenApi($collection, $environment), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testAnEnvironmentResolvesVariablesTheCollectionLeavesOpen(): void
    {
        $collection = self::collection(
            [['name' => 'List', 'request' => ['method' => 'GET', 'url' => '{{baseUrl}}/things/{{thingId}}']]],
            [['key' => 'baseUrl', 'value' => ''], ['key' => 'region', 'value' => 'eu']],
        );
        self::assertArrayNotHasKey('servers', self::document($collection));

        $environment = ['name' => 'Staging', '_postman_variable_scope' => 'environment', 'values' => [
            ['key' => 'baseUrl', 'value' => 'https://{{region}}.api.example.test/v1', 'enabled' => true],
            ['key' => 'region', 'value' => 'staging', 'enabled' => true],
            ['key' => 'thingId', 'value' => '42', 'enabled' => false],
        ]];
        $document = self::document($collection, $environment);
        // The environment wins over the collection, as when Postman runs the collection with it; a disabled value is unset.
        self::assertSame([['url' => 'https://staging.api.example.test/v1']], $document['servers']);
        self::assertSame(['/things/{thingId}'], array_keys($document['paths']));

        // An empty value in the environment keeps the collection's.
        $collection['variable'][0]['value'] = 'https://api.example.test';
        $environment['values'][0]['value'] = '';
        self::assertSame([['url' => 'https://api.example.test']], self::document($collection, $environment)['servers']);
    }

    public function testAnEnvironmentWithoutValuesIsRefused(): void
    {
        $this->expectExceptionMessage('Not a Postman environment');
        (new PostmanCollection())->toOpenApi(self::collection([]), ['name' => 'nothing']);
    }

    public function testEnvelopesAreNamedAfterWhatTheyWrap(): void
    {
        $book = ['id' => 1, 'title' => 'Dune'];
        $loan = ['id' => 7, 'bookId' => 1, 'days' => 14];
        $meta = ['requestId' => 'abc'];
        $collection = self::collection([
            self::example('GET', 'https://api.example.test/books', ['data' => [$book], 'meta' => $meta]),
            self::example('GET', 'https://api.example.test/books/1', ['data' => $book, 'meta' => $meta]),
            self::example('POST', 'https://api.example.test/books', ['data' => $book, 'meta' => $meta], 201),
            self::example('GET', 'https://api.example.test/loans/7', ['data' => $loan, 'meta' => $meta]),
            self::example('GET', 'https://api.example.test/loans', ['data' => [$loan], 'meta' => $meta]),
        ]);
        $document = self::document($collection);
        $schemas = $document['components']['schemas'];
        // The two answers that wrap one book share `BookEnvelope`; the envelope of a list is another shape.
        self::assertSame(['Book', 'BookEnvelope', 'Loan', 'Meta'], array_keys($schemas));
        self::assertSame(['$ref' => '#/components/schemas/Book'], $schemas['BookEnvelope']['properties']['data']);
        self::assertSame(['id', 'bookId', 'days'], array_keys($schemas['Loan']['properties']));
        $json = static fn (string $path, string $method, int $code = 200): array => $document['paths'][$path][$method]['responses'][$code]['content']['application/json']['schema'];
        self::assertSame(['$ref' => '#/components/schemas/BookEnvelope'], $json('/books/1', 'get'));
        self::assertSame(['$ref' => '#/components/schemas/BookEnvelope'], $json('/books', 'post', 201));
        self::assertSame(['$ref' => '#/components/schemas/Book'], $json('/books', 'get')['properties']['data']['items']);
        // A loan's envelope carries a loan, not a mix of book and loan fields.
        self::assertSame(['$ref' => '#/components/schemas/Loan'], $json('/loans/7', 'get')['properties']['data']);
        self::assertSame(['$ref' => '#/components/schemas/Loan'], $json('/loans', 'get')['properties']['data']['items']);

        // Repeated list envelopes are named after their payload too.
        $collection['item'][] = self::example('GET', 'https://api.example.test/archive/books', ['data' => [$book], 'meta' => $meta]);
        self::assertArrayHasKey('BookListEnvelope', self::document($collection)['components']['schemas']);
    }

    public function testNumericPathSegmentsAndKeysGenerate(): void
    {
        $collection = self::collection([
            self::example('GET', 'https://httpbin.example.test/status/404', ['code' => 404, 'reason' => 'Not Found'], 404),
            self::example('GET', 'https://httpbin.example.test/status/200', ['code' => 200, 'reason' => 'OK']),
            self::example('GET', 'https://httpbin.example.test/years', ['2024' => ['total' => 3], '2025' => ['total' => 4]]),
        ]);
        $document = self::document($collection);
        self::assertSame(['/status/404', '/status/200', '/years'], array_keys($document['paths']));
        $files = (new PhpExecutableEmitter('Example\\Numeric', 'example/numeric'))
            ->emit((new SpecificationNormalizer())->fromJson(json_encode($document, JSON_THROW_ON_ERROR), strict: true));
        self::assertNotSame([], $files);
        foreach ($files as $path => $source) {
            self::assertDoesNotMatchRegularExpression('#/[0-9]#', $path, "Generated path starts a PHP name with a digit: $path");
        }
    }
}
