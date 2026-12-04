<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Tests;

use SDKGenerator\Generator\Diagnostics\DocumentInspector;
use SDKGenerator\Generator\Generation\PhpExecutableEmitter;
use SDKGenerator\Generator\Parsing\ForeignSpecification;
use SDKGenerator\Generator\Parsing\RamlDocument;
use SDKGenerator\Generator\Parsing\SpecificationNormalizer;
use SDKGenerator\Generator\Tests\Support\Cfg;
use SDKGenerator\Runtime\Security\SecurityCredentials;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class RamlDocumentTest extends TestCase
{
    private const string API = __DIR__ . '/fixtures/raml-library/api.raml';
    private const string API_08 = __DIR__ . '/fixtures/library-raml08.raml';

    /** @return array<string, mixed> */
    private static function document(string $path = self::API, ?RamlDocument $raml = null): array
    {
        $document = ($raml ?? new RamlDocument())->toOpenApi((string) file_get_contents($path), $path);
        return json_decode(json_encode($document, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function setUpBeforeClass(): void
    {
        $source = json_encode((new RamlDocument())->toOpenApi((string) file_get_contents(self::API), self::API), JSON_THROW_ON_ERROR);
        $files = (new PhpExecutableEmitter('Example\\RamlLibrary', 'example/raml-library'))
            ->emit((new SpecificationNormalizer())->fromJson($source, strict: true));
        // Parents before the classes that extend them.
        foreach (['src/Client.php', 'src/Configuration.php', 'src/LibraryAPISDK.php', 'src/DTOs/Item.php'] as $path) {
            eval(substr($files[$path], strlen('<?php')));
            unset($files[$path]);
        }
        foreach ($files as $path => $source) {
            if (str_ends_with($path, '.php')) {
                eval(substr($source, strlen('<?php')));
            }
        }
    }

    public function testRecognisesRamlByItsFirstLine(): void
    {
        self::assertTrue(RamlDocument::matches("#%RAML 1.0\ntitle: x"));
        self::assertTrue(RamlDocument::matches("#%RAML 0.8\ntitle: x"));
        self::assertTrue(RamlDocument::matches("#%RAML 1.0 Extension\nextends: api.raml"));
        self::assertFalse(RamlDocument::matches("openapi: 3.1.0\ninfo: {}"));
        self::assertFalse(RamlDocument::matches("title: x\n#%RAML 1.0"));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A RAML Library fragment is not an API');
        (new RamlDocument())->toOpenApi("#%RAML 1.0 Library\ntypes: {}");
    }

    public function testServerSecurityAndLibraryTypes(): void
    {
        $document = self::document();

        self::assertSame('Library API', $document['info']['title']);
        self::assertSame('v2', $document['info']['version']);
        self::assertSame([['url' => 'https://{region}.library.example.com/v2', 'variables' => ['region' => ['default' => 'eu', 'enum' => ['eu', 'us']]]]], $document['servers']);
        self::assertSame([['oauth' => ['books:read']]], $document['security']);
        self::assertSame('https://auth.library.example.com/token', $document['components']['securitySchemes']['oauth']['flows']['clientCredentials']['tokenUrl']);
        self::assertSame(['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Api-Key'], $document['components']['securitySchemes']['key']);
        self::assertArrayNotHasKey('legacy', $document['components']['securitySchemes']);

        $schemas = $document['components']['schemas'];
        // A library's types keep their names; a subtype with new properties is an allOf over its parent.
        self::assertSame(['$ref' => '#/components/schemas/Item'], $schemas['Author']['allOf'][0]);
        self::assertSame(['name'], $schemas['Author']['allOf'][1]['required']);
        $book = $schemas['Book']['allOf'][1];
        self::assertSame(['title', 'price', 'genre', 'author'], $book['required'], 'a property is required unless its name ends in ?');
        self::assertSame(['type' => ['number', 'null']], $book['properties']['price']);
        self::assertSame(['type' => 'array', 'items' => ['type' => 'string']], $book['properties']['tags']);
        self::assertSame(['type' => 'string', 'enum' => ['novel', 'essay', 'poetry']], $book['properties']['genre']);
        self::assertSame(['$ref' => '#/components/schemas/Isbn'], $book['properties']['isbn']);
        self::assertSame('date', $schemas['Author']['allOf'][1]['properties']['born']['format']);
        // A subtype that redeclares an inherited property (`id?`) is one flat object, where that property is optional.
        self::assertArrayNotHasKey('allOf', $schemas['NewBook']);
        self::assertArrayHasKey('createdAt', $schemas['NewBook']['properties']);
        self::assertNotContains('id', $schemas['NewBook']['required']);
        // An included draft-03 JSON schema: `required: true` moves to the object, `definitions` to the components.
        self::assertSame(['stars'], $schemas['Review']['required']);
        self::assertSame(['$ref' => '#/components/schemas/Reviewer'], $schemas['Review']['properties']['reviewer']);
        self::assertSame(['name'], $schemas['Reviewer']['required']);
    }

    public function testResourceTypesAndTraitsAreApplied(): void
    {
        $paths = self::document()['paths'];

        $list = $paths['/books']['get'];
        self::assertSame(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Book']], $list['responses']['200']['content']['application/json']['schema']);
        $parameters = array_column($list['parameters'], null, 'name');
        self::assertSame(['type' => 'integer', 'maximum' => 100], $parameters['size']['schema'], 'the trait parameter <<maxSize>> is filled in');
        self::assertFalse($parameters['page']['required']);
        self::assertSame('header', $parameters['X-Request-Id']['in'], 'a trait of the resource applies to each of its methods');
        // `post?` in the resource type applies because the resource has a post; its own securedBy wins.
        self::assertSame(['$ref' => '#/components/schemas/NewBook'], $paths['/books']['post']['requestBody']['content']['application/json']['schema']);
        self::assertSame([['oauth' => ['books:write']]], $paths['/books']['post']['security']);
        self::assertArrayNotHasKey('post', $paths['/books/{bookId}'], 'an optional method of a resource type is not added');

        $member = $paths['/books/{bookId}'];
        self::assertSame(['name' => 'bookId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer', 'minimum' => 1]], $member['get']['parameters'][0]);
        self::assertSame(['$ref' => '#/components/schemas/Problem'], $member['get']['responses']['404']['content']['application/json']['schema']);
        self::assertSame(['description' => 'Response 204'], $member['delete']['responses']['204']);

        $reviews = $paths['/books/{bookId}/reviews']['get'];
        self::assertSame([['key' => []], []], $reviews['security'], 'securedBy null is anonymous access');
        self::assertSame(['type' => 'string'], $reviews['responses']['200']['content']['application/xml']['schema']);
        self::assertSame([], $paths['/books/{bookId}/reviews/legacy']['get']['security'], 'OAuth 1.0 has no OpenAPI equivalent');

        self::assertArrayHasKey('/covers/{bookId}', $paths, '{mediaTypeExtension} is dropped');
        $search = array_column($paths['/search']['get']['parameters'], null, 'name');
        self::assertTrue($search['q']['required'], 'a queryString type is one query parameter per property');
        self::assertFalse($search['limit']['required']);
        self::assertFalse($search['Accept-Language']['required']);
    }

    public function testRaml08(): void
    {
        $raml = new RamlDocument();
        $document = self::document(self::API_08, $raml);

        self::assertSame([], $raml->notes());
        self::assertSame('https://library.example.com/v1', $document['servers'][0]['url']);
        self::assertSame(['type' => 'http', 'scheme' => 'basic'], $document['components']['securitySchemes']['basic']);
        self::assertSame(['id', 'title'], $document['components']['schemas']['Book']['required']);
        $get = $document['paths']['/books']['get'];
        $parameters = array_column($get['parameters'], null, 'name');
        self::assertSame(['type' => 'array', 'items' => ['type' => 'string']], $parameters['tag']['schema'], '`repeat: true` is a list');
        self::assertFalse($parameters['tag']['required'], 'RAML 0.8 parameters are optional unless they say otherwise');
        self::assertSame('Search books', $parameters['q']['description']);
        self::assertSame(['$ref' => '#/components/schemas/Book'], $get['responses']['200']['content']['application/json']['schema'], 'a resource type parameter can name a schema');
        $form = $document['paths']['/books']['post']['requestBody']['content']['application/x-www-form-urlencoded']['schema'];
        self::assertSame(['title'], $form['required']);
        self::assertSame(['type' => 'integer'], $form['properties']['pages']);
    }

    public function testIncludesStayInsideTheDocumentFolder(): void
    {
        $directory = sys_get_temp_dir() . '/raml-' . bin2hex(random_bytes(4));
        mkdir($directory . '/api', 0777, true);
        file_put_contents($directory . '/secret.raml', "#%RAML 1.0 DataType\ntype: string");
        file_put_contents($directory . '/api/api.raml', "#%RAML 1.0\ntitle: X\ntypes:\n  T: !include ../secret.raml\n");

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage("`!include ../secret.raml` is outside the document's folder.");
            (new RamlDocument())->toOpenApi((string) file_get_contents($directory . '/api/api.raml'), $directory . '/api/api.raml');
        } finally {
            unlink($directory . '/secret.raml');
            unlink($directory . '/api/api.raml');
            rmdir($directory . '/api');
            rmdir($directory);
        }
    }

    public function testExtensionsAndTypeExpressions(): void
    {
        $directory = sys_get_temp_dir() . '/raml-' . bin2hex(random_bytes(4));
        mkdir($directory);
        file_put_contents($directory . '/api.raml', <<<'RAML'
            #%RAML 1.0
            title: Pets
            baseUri: https://pets.example.com
            types:
              Cat: { properties: { name: string, lives: integer } }
              Dog: { properties: { name: string, good: boolean } }
              Day: date-only
              When: [Day]
            /pets:
              get:
                responses:
                  200:
                    body: (Cat | Dog)[] | nil
            RAML);
        file_put_contents($directory . '/dev.raml', <<<'RAML'
            #%RAML 1.0 Extension
            extends: api.raml
            baseUri: http://localhost:8080
            /pets:
              post:
                body: Cat
                queryParameters:
                  since: string?
            RAML);

        try {
            $document = json_decode(json_encode(ForeignSpecification::convert((string) file_get_contents($directory . '/dev.raml'), $directory . '/dev.raml')['document'], JSON_THROW_ON_ERROR), true);
        } finally {
            unlink($directory . '/api.raml');
            unlink($directory . '/dev.raml');
            rmdir($directory);
        }

        self::assertSame('http://localhost:8080', $document['servers'][0]['url'], 'the extension wins');
        self::assertSame(
            ['type' => ['array', 'null'], 'items' => ['anyOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']]]],
            $document['paths']['/pets']['get']['responses']['200']['content']['application/json']['schema']);
        self::assertSame(['type' => ['string', 'null']], $document['paths']['/pets']['post']['parameters'][0]['schema'], '`string?` is `string | nil`');
        self::assertSame(['type' => 'string', 'format' => 'date'], $document['components']['schemas']['When'], 'a scalar subtype is the scalar');
    }

    public function testTheGeneratedDocumentIsStrictlyAccepted(): void
    {
        foreach ([self::API, self::API_08] as $path) {
            $converted = ForeignSpecification::convert((string) file_get_contents($path), $path);
            self::assertNotNull($converted);
            self::assertSame('raml_conversion', $converted['code']);
            $report = (new DocumentInspector())->inspect(json_encode($converted['document'], JSON_THROW_ON_ERROR), 'json', $path);
            self::assertTrue($report['strictlyAccepted'], $path . ': ' . json_encode($report['diagnostics']));
        }
    }

    public function testTheGeneratedSdkSendsAndReadsWhatTheContractSays(): void
    {
        $http = new class implements ClientInterface {
            /** @var list<RequestInterface> */
            public array $calls = [];
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->calls[] = $request;
                return new Response(200, ['Content-Type' => 'application/json'],
                    '[{"stars": 5, "text": "Great", "reviewer": {"name": "Ana"}}]');
            }
        };
        $client = \Example\RamlLibrary\Client::connect(Cfg::make('https://eu.library.example.com/v2', $http, [],
            new SecurityCredentials(['key' => 'secret-key'])));
        $reviews = $client->resource(\Example\RamlLibrary\Resources\Books\ByBookId\Reviews::class)->get(42);

        self::assertSame('Ana', $reviews[0]->reviewer->name);
        self::assertSame(5, $reviews[0]->stars);
        self::assertSame('https://eu.library.example.com/v2/books/42/reviews', (string) $http->calls[0]->getUri());
        self::assertSame('secret-key', $http->calls[0]->getHeaderLine('X-Api-Key'));
        self::assertTrue(is_subclass_of(\Example\RamlLibrary\DTOs\Book::class, \Example\RamlLibrary\DTOs\Item::class));
    }
}
