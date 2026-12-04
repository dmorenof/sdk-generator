<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Tests;

use SDKGenerator\Generator\Diagnostics\DocumentInspector;
use SDKGenerator\Generator\Generation\PhpExecutableEmitter;
use SDKGenerator\Generator\Parsing\ForeignSpecification;
use SDKGenerator\Generator\Parsing\HarArchive;
use SDKGenerator\Generator\Parsing\SpecificationNormalizer;
use SDKGenerator\Generator\Tests\Support\Cfg;
use SDKGenerator\Runtime\Security\SecurityCredentials;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** The fixture is a capture Chromium recorded (Playwright `recordHar`) of a page calling a books API, plus a few entries added by hand. */
final class HarArchiveTest extends TestCase
{
    private const string HAR = __DIR__ . '/fixtures/library.har';

    /** @return array{format: string, code: string, document: array<string, mixed>, notes: list<string>} */
    private static function converted(): array
    {
        $converted = ForeignSpecification::convert((string) file_get_contents(self::HAR), self::HAR);
        self::assertNotNull($converted);
        $converted['document'] = json_decode(json_encode($converted['document'], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        return $converted;
    }

    public static function setUpBeforeClass(): void
    {
        $converted = ForeignSpecification::convert((string) file_get_contents(self::HAR), self::HAR);
        $files = (new PhpExecutableEmitter('Example\\HarLibrary', 'example/har-library'))
            ->emit((new SpecificationNormalizer())->fromJson(json_encode($converted['document'] ?? [], JSON_THROW_ON_ERROR), strict: true));
        // Load each class when it is first needed, so parents come before the classes that use them.
        spl_autoload_register(static function (string $class) use ($files): void {
            $path = 'src/' . str_replace('\\', '/', substr($class, strlen('Example\\HarLibrary\\'))) . '.php';
            if (str_starts_with($class, 'Example\\HarLibrary\\') && isset($files[$path])) {
                eval(substr($files[$path], strlen('<?php')));
            }
        });
    }

    public function testRecognisesOnlyArchives(): void
    {
        self::assertTrue(HarArchive::matches(['log' => ['entries' => []]]));
        self::assertFalse(HarArchive::matches(['openapi' => '3.1.0']));
        self::assertFalse(HarArchive::matches('text'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The HTTP Archive records no API call');
        (new HarArchive())->toPostman(['log' => ['entries' => [['request' => ['method' => 'GET', 'url' => 'https://x.test/'], 'response' => ['status' => 200, 'content' => ['mimeType' => 'text/html']]]]]]);
    }

    public function testOnlyTheApiCallsAreRead(): void
    {
        $converted = self::converted();
        $document = $converted['document'];

        self::assertSame('har_inference', $converted['code']);
        self::assertSame('books.example.com', $document['info']['title']);
        self::assertSame([['url' => 'https://books.example.com/api/v2']], $document['servers'], 'the path every call shares is the base path');
        self::assertSame(['/books', '/books/{bookId}', '/authors/{authorId}', '/session'], array_keys($document['paths']));
        self::assertSame([['url' => 'https://auth.books.example.com']], $document['paths']['/session']['get']['servers'], 'a sibling host is kept with its own server');
        self::assertContains('3 recorded requests are not API calls (pages, scripts, styles, images, fonts, CORS preflights, failed calls) and are left out.', $converted['notes']);
        self::assertContains('Calls to other sites are left out: stats.tracker.example.net. Record only the API, or keep its calls, to read them.', $converted['notes']);
        self::assertContains('Some calls sent cookies: a session cookie is the browser\'s, not a parameter, so it is not part of the SDK.', $converted['notes']);
    }

    public function testCallsBecomeOperations(): void
    {
        $paths = self::converted()['document']['paths'];

        $list = $paths['/books']['get'];
        self::assertSame('getBooks', $list['operationId']);
        $parameters = array_column($list['parameters'], null, 'name');
        self::assertSame(['page', 'tag', 'X-Client-Version'], array_keys($parameters), 'browser headers (Sec-*, Referer, User-Agent...) are not parameters');
        self::assertSame(['type' => 'integer'], $parameters['page']['schema']);
        self::assertSame(['type' => 'array', 'items' => ['type' => 'string']], $parameters['tag']['schema'], 'a repeated key is a list');
        self::assertSame([['bearerAuth' => []]], $list['security'], 'Authorization: Bearer is a bearer token, its value is not kept');

        $one = $paths['/books/{bookId}']['get'];
        self::assertSame('getBooksBookId', $one['operationId']);
        self::assertSame(['name' => 'bookId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']], $one['parameters'][0], '/books/1 and /books/2 are one path with a parameter');
        self::assertContains('fields', array_column($one['parameters'], 'name'), 'the query keys of every call of an operation are united');
        self::assertSame([204], array_keys($paths['/books/{bookId}']['delete']['responses']));
        self::assertSame([200, 404], array_keys($paths['/authors/{authorId}']['get']['responses']), 'each answer of an operation is one of its responses');
    }

    public function testEnvelopesAreNamedAfterTheResource(): void
    {
        $document = self::converted()['document'];
        $schemas = $document['components']['schemas'];

        self::assertSame(['data' => ['$ref' => '#/components/schemas/Book']], $schemas['BookEnvelope']['properties']);
        self::assertSame(['id', 'title', 'price', 'author'], array_keys($schemas['Book']['properties']));
        self::assertSame(['type' => ['number', 'null']], $schemas['Book']['properties']['price'], 'null in one example and a number in another');
        self::assertSame(['$ref' => '#/components/schemas/BookEnvelope'], $document['paths']['/books/{bookId}']['get']['responses']['200']['content']['application/json']['schema']);
        self::assertSame(['$ref' => '#/components/schemas/Book'], $document['paths']['/books']['get']['responses']['200']['content']['application/json']['schema']['properties']['data']['items']);
    }

    public function testTheGeneratedDocumentIsStrictlyAccepted(): void
    {
        $report = (new DocumentInspector())->inspect(json_encode(self::converted()['document'], JSON_THROW_ON_ERROR), 'json', self::HAR);
        self::assertTrue($report['strictlyAccepted'], json_encode($report['diagnostics']));
    }

    public function testTheGeneratedSdkSendsAndReadsWhatTheCaptureShows(): void
    {
        $http = new class implements ClientInterface {
            /** @var list<RequestInterface> */
            public array $calls = [];
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->calls[] = $request;
                return new Response(200, ['Content-Type' => 'application/json'],
                    '{"data": {"id": 3, "title": "Dune", "price": null, "author": {"id": 7, "name": "Herbert"}}}');
            }
        };
        $client = \Example\HarLibrary\Client::connect(Cfg::make('https://books.example.com/api/v2', $http, [],
            new SecurityCredentials(['bearerAuth' => 'secret-token'])));
        $book = $client->resource(\Example\HarLibrary\Resources\Books::class)->getByBookId(3);

        self::assertInstanceOf(\Example\HarLibrary\DTOs\BookEnvelope::class, $book);
        self::assertSame('Herbert', $book->data->author->name);
        self::assertNull($book->data->price);
        self::assertSame('https://books.example.com/api/v2/books/3', (string) $http->calls[0]->getUri());
        self::assertSame('Bearer secret-token', $http->calls[0]->getHeaderLine('Authorization'));
    }
}
