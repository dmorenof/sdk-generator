<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Tests;

use SDKGenerator\Generator\Diagnostics\DocumentInspector;
use SDKGenerator\Generator\Generation\PhpExecutableEmitter;
use SDKGenerator\Generator\Parsing\MediaRanges;
use SDKGenerator\Generator\Parsing\SpecificationNormalizer;
use SDKGenerator\Generator\Tests\Support\Cfg;
use PHPUnit\Framework\TestCase;

/** `*\/*`, `application/*` and `text/*` content keys (what Spring writes) are served by one concrete media type. */
final class MediaRangesGenerationTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function document(): array
    {
        $pet = ['$ref' => '#/components/schemas/Pet'];
        return [
            'openapi' => '3.0.3', 'info' => ['title' => 'Ranges', 'version' => '1'], 'servers' => [['url' => 'https://ranges.example.test']],
            'paths' => [
                '/pets' => [
                    'get' => ['operationId' => 'listPets', 'responses' => ['200' => ['description' => 'ok', 'content' => ['*/*' => ['schema' => ['type' => 'array', 'items' => $pet]]]]]],
                    'post' => ['operationId' => 'createPet', 'requestBody' => ['required' => true, 'content' => ['application/*' => ['schema' => $pet]]],
                        'responses' => ['201' => ['$ref' => '#/components/responses/PetCreated']]],
                ],
                '/pets/{id}/photo' => ['get' => ['operationId' => 'photo',
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'responses' => ['200' => ['description' => 'bytes', 'content' => ['*/*' => ['schema' => ['type' => 'string', 'format' => 'binary']]]]]]],
                '/notes' => ['put' => ['operationId' => 'putNote', 'requestBody' => ['content' => ['text/*' => ['schema' => ['type' => 'string']]]],
                    'responses' => ['204' => ['description' => 'saved']]]],
            ],
            'components' => [
                'schemas' => ['Pet' => ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string']]]],
                'responses' => ['PetCreated' => ['description' => 'created', 'content' => ['*/*;q=0.8' => ['schema' => $pet]]]],
            ],
        ];
    }

    /** @return array<string, string> */
    private static function files(array $document, string $namespace): array
    {
        return (new PhpExecutableEmitter($namespace, 'example/ranges'))
            ->emit((new SpecificationNormalizer())->fromJson(json_encode($document, JSON_THROW_ON_ERROR), strict: true));
    }

    public static function setUpBeforeClass(): void
    {
        $files = self::files(self::document(), 'Example\\RangesSdk');
        foreach (['src/Client.php', 'src/Configuration.php', 'src/RangesSDK.php'] as $path) {
            eval(substr($files[$path], 5));
            unset($files[$path]);
        }
        foreach ($files as $path => $source) {
            if (str_ends_with($path, '.php')) {
                eval(substr($source, 5));
            }
        }
    }

    public function testRangesAreReadAsTheConcreteMediaTheyCover(): void
    {
        $resolved = MediaRanges::resolve(self::document());
        self::assertSame(['application/json'], array_keys($resolved['paths']['/pets']['get']['responses']['200']['content']));
        self::assertSame(['application/json'], array_keys($resolved['paths']['/pets']['post']['requestBody']['content']));
        self::assertSame(['application/octet-stream'], array_keys($resolved['paths']['/pets/{id}/photo']['get']['responses']['200']['content']));
        self::assertSame(['text/plain'], array_keys($resolved['paths']['/notes']['put']['requestBody']['content']));
        self::assertSame(['application/json'], array_keys($resolved['components']['responses']['PetCreated']['content']));

        // A concrete media type beside a range is what the SDK speaks; a range it cannot serve is left alone.
        $document = self::document();
        $document['paths']['/pets']['get']['responses']['200']['content']['application/xml'] = ['schema' => ['type' => 'string']];
        $document['paths']['/notes']['put']['requestBody']['content'] = ['image/*' => ['schema' => ['type' => 'object']]];
        $resolved = MediaRanges::resolve($document);
        self::assertSame(['*/*', 'application/xml'], array_keys($resolved['paths']['/pets']['get']['responses']['200']['content']));
        self::assertSame(['image/*'], array_keys($resolved['paths']['/notes']['put']['requestBody']['content']));
    }

    public function testInspectionAcceptsRangesStrictly(): void
    {
        $report = (new DocumentInspector())->inspect(json_encode(self::document(), JSON_THROW_ON_ERROR));
        self::assertSame([], $report['diagnostics']);
        self::assertTrue($report['strictlyAccepted']);
    }

    public function testTheSdkSendsAndReadsTheConcreteMedia(): void
    {
        $http = new class implements \Psr\Http\Client\ClientInterface {
            /** @var list<\Psr\Http\Message\RequestInterface> */
            public array $calls = [];
            /** @var list<array{int, string}> */
            public array $replies = [];
            public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                $this->calls[] = $request;
                [$status, $body] = array_shift($this->replies);
                return new \GuzzleHttp\Psr7\Response($status, [], $body);
            }
        };
        $client = \Example\RangesSdk\Client::connect(Cfg::make('https://ranges.example.test', httpClient: $http));
        $http->replies = [[200, '[{"name":"Rex"}]'], [201, '{"name":"Tom"}'], [200, "\0\xffjpeg"], [204, '']];

        $pets = $client->resource(\Example\RangesSdk\Resources\Pets::class);
        self::assertSame('Rex', $pets->get()[0]->name);
        self::assertSame('application/json', $http->calls[0]->getHeaderLine('Accept'));

        $created = $pets->post(new \Example\RangesSdk\DTOs\Pet((object) ['name' => 'Tom']));
        self::assertSame('Tom', $created->name);
        self::assertSame('application/json', $http->calls[1]->getHeaderLine('Content-Type'));
        self::assertSame('{"name":"Tom"}', (string) $http->calls[1]->getBody());

        $photo = $client->resource(\Example\RangesSdk\Resources\Pets\ById\Photo::class)->get(7);
        self::assertSame("\0\xffjpeg", (string) $photo->getBody());
        self::assertSame('application/octet-stream', $http->calls[2]->getHeaderLine('Accept'));

        $client->resource(\Example\RangesSdk\Resources\Notes::class)->put('remember');
        self::assertSame('text/plain', $http->calls[3]->getHeaderLine('Content-Type'));
        self::assertSame('remember', (string) $http->calls[3]->getBody());
    }

    public function testSwaggerProducesAndConsumesRanges(): void
    {
        $document = ['swagger' => '2.0', 'host' => 'ranges.example.test', 'schemes' => ['https'], 'info' => ['title' => 'Ranges', 'version' => '1'],
            'produces' => ['*/*'], 'consumes' => ['application/*'],
            'paths' => [
                '/pets' => ['post' => ['operationId' => 'createPet', 'parameters' => [['name' => 'body', 'in' => 'body', 'required' => true, 'schema' => ['$ref' => '#/definitions/Pet']]],
                    'responses' => ['200' => ['description' => 'ok', 'schema' => ['$ref' => '#/definitions/Pet']]]]],
                '/upload' => ['post' => ['operationId' => 'upload', 'parameters' => [['name' => 'file', 'in' => 'formData', 'type' => 'file'], ['name' => 'note', 'in' => 'formData', 'type' => 'string']],
                    'responses' => ['204' => ['description' => 'stored']]]],
                '/report' => ['get' => ['operationId' => 'report', 'responses' => ['200' => ['description' => 'file', 'schema' => ['type' => 'file']]]]],
            ],
            'definitions' => ['Pet' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]],
        ];
        $resolved = MediaRanges::resolve($document);
        self::assertSame(['application/json'], $resolved['consumes']);
        self::assertSame(['application/json'], $resolved['paths']['/pets']['post']['produces']);
        self::assertSame(['application/octet-stream'], $resolved['paths']['/report']['get']['produces']);
        self::assertSame(['multipart/form-data'], $resolved['paths']['/upload']['post']['consumes']);
        $files = self::files($document, 'Example\\SwaggerRangesSdk');
        self::assertStringContainsString("'responseMediaType' => 'application/octet-stream'", $files['src/Resources/Report.php']);
        self::assertTrue((new DocumentInspector())->inspect(json_encode($document, JSON_THROW_ON_ERROR))['strictlyAccepted']);
    }
}
