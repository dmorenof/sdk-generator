<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Tests;

use SDKGenerator\Generator\Generation\PhpExecutableEmitter;
use SDKGenerator\Generator\Parsing\SpecificationNormalizer;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
final class SecurityGenerationTest extends TestCase
{
    /** @return array<string, string> */
    private static function generatedFiles(): array
    {
        $source = (string) file_get_contents(__DIR__ . '/fixtures/accounts-security-references-openapi31.json');
        $spec = json_decode($source, true, 512, JSON_THROW_ON_ERROR);
        $contract = (new SpecificationNormalizer())->fromJson(json_encode($spec, JSON_THROW_ON_ERROR));
        return (new PhpExecutableEmitter('Example\\SecuritySdk', 'example/security-sdk'))->emit($contract);
    }

    public static function setUpBeforeClass(): void
    {
        $files = self::generatedFiles();
        foreach ([
            'src/Enums/NewUser/RoleEnum.php',
            'src/Enums/User/RoleEnum.php',
            'src/Collections/StringCollection.php',
            'src/DTOs/Profile.php',
            'src/DTOs/NewUser.php',
            'src/DTOs/User.php',
            'src/Client.php',
            'src/Resources/Users.php',
        ] as $path) {
            eval(substr($files[$path], strlen('<?php')));
        }
    }

    public function testBearerAndApiKeyAreAppliedAsAnAndRequirement(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([self::response()]));
        $stack->push(Middleware::history($history));
        $client = \Example\SecuritySdk\Client::connect(\SDKGenerator\Generator\Tests\Support\Cfg::make(
            'https://api.example.test/v1',
            new Client(['handler' => $stack]),
            ['Authorization' => 'caller-value'],
            new \SDKGenerator\Runtime\Security\SecurityCredentials([
                'Bearer' => 'test-token',
                'HeaderKey' => 'test-key',
            ]),
        ));

        $client->resource(\Example\SecuritySdk\Resources\Users::class)->getById(88);

        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('Bearer test-token', $request->getHeaderLine('Authorization'));
        self::assertSame('test-key', $request->getHeaderLine('X-API-Key'));
    }

    public function testApiKeyQueryAlternativeIsSelectedWhenBearerGroupIsIncomplete(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([self::response()]));
        $stack->push(Middleware::history($history));
        $client = \Example\SecuritySdk\Client::connect(\SDKGenerator\Generator\Tests\Support\Cfg::make(
            'https://api.example.test/v1',
            new Client(['handler' => $stack]),
            [],
            new \SDKGenerator\Runtime\Security\SecurityCredentials(['QueryKey' => 'query-key']),
        ));

        $client->resource(\Example\SecuritySdk\Resources\Users::class)->getById(88);

        self::assertSame(
            'https://api.example.test/v1/users/88?api_key=query-key',
            (string) $history[0]['request']->getUri(),
        );
    }

    public function testBasicAuthAlternativeUsesEncodedCredentials(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([self::response()]));
        $stack->push(Middleware::history($history));
        $client = \Example\SecuritySdk\Client::connect(\SDKGenerator\Generator\Tests\Support\Cfg::make(
            'https://api.example.test/v1',
            new Client(['handler' => $stack]),
            [],
            new \SDKGenerator\Runtime\Security\SecurityCredentials([
                'Basic' => new \SDKGenerator\Runtime\Security\BasicAuthCredentials('user', 'secret'),
            ]),
        ));

        $client->resource(\Example\SecuritySdk\Resources\Users::class)->getById(88);

        self::assertSame('Basic ' . base64_encode('user:secret'), $history[0]['request']->getHeaderLine('Authorization'));
    }

    public function testMissingCredentialsFailBeforeSendingRequest(): void
    {
        $client = \Example\SecuritySdk\Client::connect(\SDKGenerator\Generator\Tests\Support\Cfg::make(
            'https://api.example.test/v1',
            new Client(['handler' => HandlerStack::create(new MockHandler([]))]),
        ));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No configured credentials satisfy');
        $client->resource(\Example\SecuritySdk\Resources\Users::class)->getById(88);
    }

    public function testBaseDefinitionCredentialsDoNotReplaceTheRequiredAliasCredentials(): void
    {
        $client = \Example\SecuritySdk\Client::connect(\SDKGenerator\Generator\Tests\Support\Cfg::make('https://api.example.test/v1',
            new Client(['handler' => HandlerStack::create(new MockHandler([]))]), [],
            new \SDKGenerator\Runtime\Security\SecurityCredentials(['BearerBase' => 'base-token', 'HeaderKeyBase' => 'base-key'])));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No configured credentials satisfy');
        $client->resource(\Example\SecuritySdk\Resources\Users::class)->getById(88);
    }

    private static function response(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 88,
            'name' => 'Ada',
            'role' => 'admin',
            'profile' => ['city' => 'Madrid', 'visits' => 2],
            'labels' => ['php', 'sdk'],
        ], JSON_THROW_ON_ERROR));
    }
}
