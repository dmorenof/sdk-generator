<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Tests;

use SDKGenerator\Generator\Generation\PhpExecutableEmitter;
use SDKGenerator\Generator\Parsing\PostmanCollection;
use SDKGenerator\Generator\Parsing\SpecificationNormalizer;
use SDKGenerator\Generator\Tests\Support\Cfg;
use SDKGenerator\Runtime\Security\SecurityCredentials;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class PostmanCollectionTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function collection(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/library-postman21.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private static function document(?array $collection = null): array
    {
        $document = (new PostmanCollection())->toOpenApi($collection ?? self::collection());
        return json_decode(json_encode($document, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, string> */
    private static function files(): array
    {
        $source = json_encode((new PostmanCollection())->toOpenApi(self::collection()), JSON_THROW_ON_ERROR);
        return (new PhpExecutableEmitter('Example\\PostmanLibrary', 'example/postman-library'))
            ->emit((new SpecificationNormalizer())->fromJson($source, strict: true));
    }

    public static function setUpBeforeClass(): void
    {
        $files = self::files();
        foreach (['src/Client.php', 'src/Configuration.php', 'src/LibraryAPISDK.php'] as $path) {
            eval(substr($files[$path], strlen('<?php')));
            unset($files[$path]);
        }
        foreach ($files as $path => $source) {
            if (str_ends_with($path, '.php')) {
                eval(substr($source, strlen('<?php')));
            }
        }
    }

    public function testRecognisesOnlyPostmanCollections(): void
    {
        self::assertTrue(PostmanCollection::matches(self::collection()));
        self::assertFalse(PostmanCollection::matches(['openapi' => '3.1.0', 'info' => ['title' => 'x']]));
        self::assertFalse(PostmanCollection::matches('text'));
        $old = self::collection();
        $old['info']['schema'] = 'https://schema.getpostman.com/json/collection/v1.0.0/collection.json';
        $this->expectExceptionMessage('export it as Collection v2.1');
        (new PostmanCollection())->toOpenApi($old);
    }

    public function testTheServerComesFromTheResolvedBaseUrlVariable(): void
    {
        $document = self::document();
        self::assertSame('3.1.0', $document['openapi']);
        self::assertSame('Library API', $document['info']['title']);
        self::assertSame([['url' => 'https://library.example.com/v2']], $document['servers']);
        self::assertSame(['/books', '/books/{bookId}', '/books/{bookId}/cover', '/loans', '/health'], array_keys($document['paths']));
        self::assertSame(['Books', 'Loans'], array_column($document['tags'], 'name'));
    }

    public function testParametersAreTypedFromTheirExamples(): void
    {
        $document = self::document();
        $list = $document['paths']['/books']['get'];
        self::assertSame('listBooks', $list['operationId']);
        $parameters = array_column($list['parameters'], null, 'name');
        self::assertSame(['page', 'limit', 'available', 'tag', 'q', 'Accept-Language'], array_keys($parameters));
        self::assertSame(['type' => 'integer'], $parameters['page']['schema']);
        self::assertSame('Page number, from 1.', $parameters['page']['description']);
        self::assertSame(['type' => 'boolean'], $parameters['available']['schema']);
        self::assertSame(['type' => 'array', 'items' => ['type' => 'string']], $parameters['tag']['schema']);
        self::assertFalse($parameters['tag']['required']);
        self::assertSame('header', $parameters['Accept-Language']['in']);

        // `:bookId` with the example `1` is an integer, and `:id` on the same path takes its name and its type.
        self::assertSame(['name' => 'bookId', 'in' => 'path', 'required' => true, 'description' => 'Identifier of the book.', 'schema' => ['type' => 'integer']],
            $document['paths']['/books/{bookId}']['get']['parameters'][0]);
        self::assertSame(['type' => 'integer'], $document['paths']['/books/{bookId}']['delete']['parameters'][0]['schema']);
        // A `{{bookId}}` with no value in the collection is a path parameter, not a constant.
        self::assertSame('bookId', $document['paths']['/books/{bookId}/cover']['put']['parameters'][0]['name']);
    }

    public function testExampleBodiesBecomeSharedModels(): void
    {
        $document = self::document();
        $schemas = $document['components']['schemas'];
        self::assertSame(['Author', 'Book'], array_keys($schemas));
        self::assertSame(['type' => ['string', 'null']], $schemas['Book']['properties']['isbn']);
        self::assertSame(['type' => 'number'], $schemas['Book']['properties']['price']);
        self::assertSame(['$ref' => '#/components/schemas/Author'], $schemas['Book']['properties']['author']);
        self::assertArrayNotHasKey('required', $schemas['Book']);
        self::assertSame(['$ref' => '#/components/schemas/Book'], $document['paths']['/books/{bookId}']['get']['responses']['200']['content']['application/json']['schema']);
        self::assertSame(['$ref' => '#/components/schemas/Book'],
            $document['paths']['/books']['get']['responses']['200']['content']['application/json']['schema']['properties']['items']['items']);
        self::assertSame([200, 404], array_keys($document['paths']['/books/{bookId}']['get']['responses']));

        // `"price": {{price}}` tells no type; the rest of the body is still read.
        $create = $document['paths']['/books']['post']['requestBody']['content']['application/json']['schema'];
        self::assertSame(['title', 'price', 'authorId', 'tags'], array_keys($create['properties']));
        self::assertSame([], $create['properties']['price']);

        self::assertSame(['cover' => ['type' => 'string', 'format' => 'binary'], 'caption' => ['type' => 'string']],
            $document['paths']['/books/{bookId}/cover']['put']['requestBody']['content']['multipart/form-data']['schema']['properties']);
        self::assertSame(['type' => 'integer'],
            $document['paths']['/loans']['post']['requestBody']['content']['application/x-www-form-urlencoded']['schema']['properties']['days']);
        self::assertSame(['type' => 'string'], $document['paths']['/health']['get']['responses']['200']['content']['text/plain']['schema']);
        self::assertArrayNotHasKey('content', $document['paths']['/books/{bookId}']['delete']['responses']['204']);
    }

    public function testAuthIsInheritedFromCollectionAndFolders(): void
    {
        $document = self::document();
        self::assertSame([
            'apiKeyHeaderXLibraryKey' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Library-Key'],
            'bearerAuth' => ['type' => 'http', 'scheme' => 'bearer'],
        ], $document['components']['securitySchemes']);
        self::assertSame([['bearerAuth' => []]], $document['paths']['/books']['get']['security']);
        self::assertSame([['apiKeyHeaderXLibraryKey' => []]], $document['paths']['/loans']['post']['security']);
        // The header the API key fills is not also a parameter.
        self::assertArrayNotHasKey('parameters', $document['paths']['/loans']['post']);
        self::assertSame([], $document['paths']['/health']['get']['security']);
    }

    public function testInferencesAreReported(): void
    {
        $converter = new PostmanCollection();
        $converter->toOpenApi(self::collection());
        self::assertSame([
            'Books / Create book: its pre-request and test scripts are ignored.',
            'Books / Upload cover: no saved example response; the answer is declared without a body.',
        ], $converter->notes());

        $collection = self::collection();
        $collection['variable'] = [];
        $converter->toOpenApi($collection);
        self::assertStringContainsString('pass --server=https://host', $converter->notes()[0]);
        self::assertArrayNotHasKey('servers', self::document($collection));
    }

    public function testRawUrlsAndDuplicatesAreHandled(): void
    {
        $collection = ['info' => ['name' => 'Raw', 'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json'], 'item' => [
            ['name' => 'One', 'request' => 'http://api.example.test:8080/base/things/:id?expand=true'],
            ['name' => 'Again', 'request' => ['method' => 'GET', 'url' => 'http://api.example.test:8080/base/things/:thingId']],
            ['name' => 'Other host', 'request' => ['method' => 'POST', 'url' => 'https://upload.example.test/files', 'body' => ['mode' => 'file', 'file' => []]]],
            ['name' => 'Other host too', 'request' => ['method' => 'GET', 'url' => 'https://upload.example.test/files']],
            ['name' => 'Same host', 'request' => ['method' => 'GET', 'url' => 'http://api.example.test:8080/base/things']],
        ]];
        $converter = new PostmanCollection();
        $document = json_decode(json_encode($converter->toOpenApi($collection), JSON_THROW_ON_ERROR), true);
        // Without a variable there is no telling a base path from the path: only the origin is the server.
        self::assertSame([['url' => 'http://api.example.test:8080']], $document['servers']);
        self::assertSame(['/base/things/{id}', '/files', '/base/things'], array_keys($document['paths']));
        self::assertSame([['url' => 'https://upload.example.test']], $document['paths']['/files']['post']['servers']);
        self::assertSame(['type' => 'boolean'], $document['paths']['/base/things/{id}']['get']['parameters'][1]['schema']);
        self::assertSame(['type' => 'string', 'format' => 'binary'], $document['paths']['/files']['post']['requestBody']['content']['application/octet-stream']['schema']);
        self::assertStringContainsString('GET /base/things/{id} is already described by an earlier request', implode("\n", $converter->notes()));
    }

    public function testTheGeneratedSdkSendsAndReadsWhatTheCollectionShows(): void
    {
        $http = new class implements ClientInterface {
            /** @var list<RequestInterface> */
            public array $calls = [];
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->calls[] = $request;
                return new Response(200, ['Content-Type' => 'application/json'],
                    '{"id": 1, "title": "Dune", "price": 9.5, "isbn": null, "author": {"id": 7, "name": "Frank Herbert"}, "tags": ["novel"]}');
            }
        };
        $client = \Example\PostmanLibrary\Client::connect(Cfg::make('https://library.example.com/v2', $http, [],
            new SecurityCredentials(['bearerAuth' => 'secret-token'])));
        $book = $client->resource(\Example\PostmanLibrary\Resources\Books::class)->getByBookId(1);

        self::assertInstanceOf(\Example\PostmanLibrary\DTOs\Book::class, $book);
        self::assertSame('Frank Herbert', $book->author->name);
        self::assertNull($book->isbn);
        self::assertSame('https://library.example.com/v2/books/1', (string) $http->calls[0]->getUri());
        self::assertSame('Bearer secret-token', $http->calls[0]->getHeaderLine('Authorization'));
    }
}
