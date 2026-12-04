<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Tests;

use SDKGenerator\Generator\Generation\PhpExecutableEmitter;
use SDKGenerator\Generator\Generation\PhpResourceNameResolver;
use SDKGenerator\Generator\Parsing\AlternativesSupport;
use SDKGenerator\Generator\Parsing\HarArchive;
use SDKGenerator\Generator\Parsing\PostmanCollection;
use SDKGenerator\Generator\Parsing\RamlDocument;
use SDKGenerator\Generator\Parsing\SpecificationNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * What reading real RAML documents (eLife, commercetools), Postman collections (Mollie, Rick and Morty) and HTTP
 * Archives (TheMealDB, Dog CEO) needed, each in a small document of its own.
 */
final class RealApiInputsTest extends TestCase
{
    private const string JOURNAL = __DIR__ . '/fixtures/raml-journal/api.raml';

    /** @return array<string, mixed> */
    private static function journal(): array
    {
        $raml = new RamlDocument();
        $document = json_decode(json_encode($raml->toOpenApi((string) file_get_contents(self::JOURNAL), self::JOURNAL), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $raml->notes());
        return $document;
    }

    public function testJsonSchemaPointersAndDependenciesOfARamlType(): void
    {
        $schemas = self::journal()['components']['schemas'];

        self::assertSame(['$ref' => '#/components/schemas/Person'], $schemas['Collection']['properties']['editors']['items'], 'a titled definition is a component');
        self::assertSame(['name'], $schemas['Person']['required']);
        self::assertSame(['$ref' => '#/components/schemas/Content'], $schemas['Collection']['properties']['content']['items'], 'a schema another pointer reaches is lifted');
        self::assertSame(['$ref' => '#/components/schemas/Content'], $schemas['Collection']['properties']['related']['items'], '`#/properties/content/items` is the same schema');
        self::assertSame(['card' => ['cvc']], $schemas['Collection']['dependentRequired'], 'draft-04 `dependencies` on names is `dependentRequired`');
        self::assertArrayNotHasKey('dependencies', $schemas['Collection']);
        self::assertArrayNotHasKey('definitions', $schemas['Collection']);
    }

    public function testRamlDiscriminatorsMapEveryDescendant(): void
    {
        $schemas = self::journal()['components']['schemas'];

        self::assertSame(['propertyName' => 'kind', 'mapping' => [
            'Dog' => '#/components/schemas/Dog',
            'cat' => '#/components/schemas/Cat',
        ]], $schemas['Animal']['discriminator'], '`discriminatorValue`, else the type name');
        self::assertSame(['$ref' => '#/components/schemas/Animal'], $schemas['Cat']['allOf'][0], 'the subtype keeps its parent');
    }

    public function testTheNewestVersionOfAVendorMediaTypeIsRead(): void
    {
        self::assertSame('2', AlternativesSupport::version('application/vnd.journal.collection+json; version=2'));
        self::assertSame('1.10', AlternativesSupport::version('application/vnd.x+json;version="1.10";charset=utf-8'));
        self::assertNull(AlternativesSupport::version('application/json'));

        $contract = (new SpecificationNormalizer())->fromJson(json_encode(self::journal(), JSON_THROW_ON_ERROR), strict: true);
        $files = (new PhpExecutableEmitter('Example\\Journal', 'example/journal'))->emit($contract);
        self::assertArrayHasKey('src/DTOs/Collection.php', $files);
        self::assertArrayHasKey('src/DTOs/Dog.php', $files);
        $route = implode("\n", array_filter($files, static fn (string $path): bool => str_contains($path, 'Collections'), ARRAY_FILTER_USE_KEY));
        self::assertStringContainsString('version=2', $route);
        self::assertStringNotContainsString('version=1', $route, 'an older version of the same media type is left out');
    }

    public function testRulesBesideObjectsAndUnionsInsideAllOf(): void
    {
        $object = static fn (array $properties, array $required = []): array => ['type' => 'object', 'properties' => $properties] + ($required === [] ? [] : ['required' => $required]);
        $string = ['type' => 'string'];
        $union = ['oneOf' => [['$ref' => '#/components/schemas/Image'], ['$ref' => '#/components/schemas/Table']]];
        $document = ['openapi' => '3.1.0', 'info' => ['title' => 'Shapes', 'version' => '1'], 'servers' => [['url' => 'https://x.test']],
            'paths' => ['/page' => ['get' => ['operationId' => 'getPage', 'responses' => ['200' => ['description' => 'OK',
                'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Page']]]]]]]],
            'components' => ['schemas' => [
                'Image' => $object(['type' => ['const' => 'image'], 'uri' => $string], ['type', 'uri']),
                'Table' => $object(['type' => ['const' => 'table'], 'rows' => ['type' => 'array', 'items' => $string]], ['type', 'rows']),
                // An allOf of one union and an object is the union of each branch with that object.
                'Figure' => ['allOf' => [$union, $object(['label' => $string])]],
                // A rule on which properties are there is the object, with the rule checked on it.
                'Card' => $object(['thumbnail' => $string, 'social' => $string]) + ['anyOf' => [['required' => ['thumbnail']], ['required' => ['social']]]],
                'Section' => $object(['id' => $string, 'title' => $string], ['title']),
                // A schema with more properties required is that schema.
                'Item' => ['allOf' => [['$ref' => '#/components/schemas/Section'], ['required' => ['id']]]],
                'Page' => $object([
                    'figure' => ['$ref' => '#/components/schemas/Figure'],
                    'card' => ['$ref' => '#/components/schemas/Card'],
                    'item' => ['$ref' => '#/components/schemas/Item'],
                    // `uniqueItems` beside a union of objects asserts nothing about an object.
                    'related' => ['type' => 'array', 'items' => $union + ['uniqueItems' => true]],
                ]),
            ]]];

        $files = (new PhpExecutableEmitter('Example\\Shapes', 'example/shapes'))
            ->emit((new SpecificationNormalizer())->fromJson(json_encode($document, JSON_THROW_ON_ERROR), strict: true));

        foreach (['Card', 'Item', 'Section', 'Image', 'Table', 'OneOfFigure', 'FigureVariant1DTO', 'FigureVariant2DTO', 'Page'] as $class) {
            self::assertArrayHasKey("src/DTOs/$class.php", $files);
        }
    }

    /** @return array<string, mixed> */
    private static function postman(array $items): array
    {
        $collection = ['info' => ['name' => 'Shop', 'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json'], 'item' => $items];
        return json_decode(json_encode((new PostmanCollection())->toOpenApi($collection), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param list<array{name?: string, body: string}> $responses */
    private static function request(string $name, string $method, string $url, array $responses = []): array
    {
        return ['name' => $name, 'request' => ['method' => $method, 'url' => $url], 'response' => array_map(static fn (array $response): array => [
            'name' => 'OK', 'code' => 200, 'header' => [['key' => 'Content-Type', 'value' => 'application/json']], 'body' => $response['body'],
        ], $responses)];
    }

    public function testRepeatedPostmanRequestsAndIdentifierLists(): void
    {
        $document = self::postman([
            self::request('All characters', 'GET', 'https://shop.test/api/character', [['body' => '{"info":{"next":"https://shop.test/api/character?page=2"}}']]),
            self::request('Filter characters', 'GET', 'https://shop.test/api/character?name=rick&status=alive', [['body' => '{"info":{"next":null}}']]),
            self::request('One character', 'GET', 'https://shop.test/api/character/2', [['body' => '{"id":2,"name":"Morty"}']]),
            self::request('Several characters', 'GET', 'https://shop.test/api/character/1,183', [['body' => '[{"id":1,"name":"Rick"},{"id":183,"name":"Johnny"}]']]),
            self::request('A status', 'GET', 'https://shop.test/api/status/404'),
        ]);

        self::assertSame(['name', 'status'], array_column($document['paths']['/api/character']['get']['parameters'], 'name'), 'a second request adds its query');
        $page = $document['paths']['/api/character']['get']['responses']['200']['content']['application/json']['schema'];
        $info = $document['components']['schemas'][substr($page['properties']['info']['$ref'] ?? '#/components/schemas/', 21)] ?? $page['properties']['info'];
        self::assertSame(['string', 'null'], $info['properties']['next']['type'], 'the answer of the second request is one more example');
        self::assertArrayHasKey('/api/character/{characterId}', $document['paths']);
        $parameter = $document['paths']['/api/character/{characterId}']['get']['parameters'][0];
        self::assertSame(['type' => 'array', 'items' => ['type' => 'integer']], $parameter['schema'], 'seen with a list, the identifier is a list');
        self::assertFalse($parameter['explode']);
        $schema = $document['paths']['/api/character/{characterId}']['get']['responses']['200']['content']['application/json']['schema'];
        self::assertSame(['$ref' => '#/components/schemas/CharacterOrList'], $schema);
        self::assertCount(2, $document['components']['schemas']['CharacterOrList']['oneOf'], 'one item or a list of them');
        self::assertArrayHasKey('/api/status/404', $document['paths'], 'a number where no list is asked for stays in the path');
    }

    public function testStarPlaceholdersAndPrefixedIdentifiers(): void
    {
        $paths = self::postman([
            self::request('Get payment', 'GET', 'https://shop.test/v2/payments/tr_8bVBhk2qs4'),
            self::request('Get refund', 'GET', 'https://shop.test/v2/payments/*paymentId*/refunds/*id*'),
            self::request('Search', 'GET', 'https://shop.test/api/search.php?s=x'),
        ])['paths'];

        self::assertArrayHasKey('/v2/payments/{paymentId}', $paths, '`tr_8bVBhk2qs4` after `payments` is a payment id');
        self::assertArrayHasKey('/v2/payments/{paymentId}/refunds/{id}', $paths, '`*id*` marks a value to fill in');
        self::assertSame('Search', PhpResourceNameResolver::pascal('search.php'), 'a script extension is not part of the name');
        self::assertSame('Lookup', PhpResourceNameResolver::pascal('lookup.aspx'));
    }

    public function testHalListsAreNamedAfterWhatTheyEmbed(): void
    {
        $page = static fn (string $key, string $item): array => ['body' => json_encode(['count' => 1, '_embedded' => [$key => [json_decode($item)]], '_links' => ['self' => ['href' => 'x']]], JSON_THROW_ON_ERROR)];
        $document = self::postman([
            self::request('List payments', 'GET', 'https://shop.test/v2/payments', [$page('payments', '{"id":"tr_1","amount":"10.00"}')]),
            self::request('List customer payments', 'GET', 'https://shop.test/v2/customers/*customerId*/payments', [$page('payments', '{"id":"tr_2","amount":"5.00"}')]),
            self::request('List refunds', 'GET', 'https://shop.test/v2/refunds', [$page('refunds', '{"id":"re_1","paymentId":"tr_1"}')]),
            self::request('List customer refunds', 'GET', 'https://shop.test/v2/customers/*customerId*/refunds', [$page('refunds', '{"id":"re_2","paymentId":"tr_2"}')]),
        ]);

        $answer = static fn (string $path): array => $document['paths'][$path]['get']['responses']['200']['content']['application/json']['schema'];
        self::assertSame(['$ref' => '#/components/schemas/PaymentList'], $answer('/v2/payments'), 'a HAL list is named after what it embeds');
        self::assertSame(['$ref' => '#/components/schemas/PaymentList'], $answer('/v2/customers/{customerId}/payments'));
        self::assertSame(['$ref' => '#/components/schemas/RefundList'], $answer('/v2/refunds'), 'the list of refunds is not the list of payments');
        self::assertSame(['$ref' => '#/components/schemas/RefundList'], $answer('/v2/customers/{customerId}/refunds'));
    }

    /** @param list<string> $urls */
    private static function har(array $urls): array
    {
        $entries = array_map(static fn (string $url): array => [
            'request' => ['method' => 'GET', 'url' => $url, 'headers' => [], 'queryString' => []],
            'response' => ['status' => 200, 'headers' => [], 'content' => ['mimeType' => 'application/json', 'text' => '{"message":"x","status":"success"}']],
            '_resourceType' => 'fetch',
        ], $urls);
        $archive = new HarArchive();
        $collection = $archive->toPostman(['log' => ['entries' => $entries]]);
        $document = (new PostmanCollection())->toOpenApi($collection);
        return [array_keys($document['paths']), $document['servers'][0]['url'] ?? null];
    }

    public function testWordsThatChangeBetweenCapturedCallsAreValues(): void
    {
        [$paths] = self::har([
            'https://dogs.test/api/breeds/list',
            'https://dogs.test/api/breeds/image/random',
            'https://dogs.test/api/breeds/image/random/3',
            'https://dogs.test/api/breed/hound/images',
            'https://dogs.test/api/breed/beagle/images',
            'https://dogs.test/api/breed/hound/list',
            'https://dogs.test/api/breed/terrier/list',
            'https://dogs.test/api/breed/hound/afghan/images',
            'https://dogs.test/api/breed/terrier/yorkshire/images',
            'https://dogs.test/api/breed/bulldog/french/images/random',
            'https://dogs.test/api/breed/hound/afghan/images/random',
        ]);
        sort($paths);

        self::assertSame([
            '/breed/{breed}/images',
            '/breed/{breed}/list',
            '/breed/{breed}/{subBreed}/images',
            '/breed/{breed}/{subBreed}/images/random',
            '/breeds/image/random',
            '/breeds/image/random/{count}',
            '/breeds/list',
        ], $paths, '`images` and `list` are used elsewhere, so they are resources; `bulldog` is a breed where breeds are');
    }

    public function testAShortNumberAfterAVersionIsPartOfTheBasePath(): void
    {
        [$paths, $server] = self::har([
            'https://www.meals.test/api/json/v1/1/search.php?s=Arrabiata',
            'https://www.meals.test/api/json/v1/1/lookup.php?i=52772',
        ]);

        self::assertSame('https://www.meals.test/api/json/v1/1', $server, 'TheMealDB\'s test key `1` is part of the address');
        self::assertSame(['/search.php', '/lookup.php'], $paths);
    }
}
