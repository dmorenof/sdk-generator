<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Tests;

use SDKGenerator\Generator\Generation\PhpExecutableEmitter;
use SDKGenerator\Generator\Parsing\SpecificationNormalizer;
use PHPUnit\Framework\TestCase;

final class PhpExecutableEmitterTest extends TestCase
{
    private static bool $defaultClassesLoaded = false;

    /** @return array<string, string> */
    private function files(string $fixture = 'accounts-swagger2.json'): array
    {
        $source = file_get_contents(__DIR__ . '/fixtures/' . $fixture);
        self::assertIsString($source);
        $contract = (new SpecificationNormalizer())->fromJson($source);
        return (new PhpExecutableEmitter('Example\\ExecutableSdk', 'example/executable-sdk'))->emit($contract);
    }

    private function loadGeneratedClasses(): void
    {
        if (self::$defaultClassesLoaded) {
            return;
        }
        $files = $this->files();
        foreach ([
            'src/Enums/NewUser/RoleEnum.php',
            'src/Enums/User/RoleEnum.php',
            'src/Collections/StringCollection.php',
            'src/DTOs/Profile.php',
            'src/DTOs/NewUser.php',
            'src/DTOs/User.php',
            'src/GetParams/Users/ById.php',
            'src/Client.php',
            'src/Resources/Users.php',
            
        ] as $file) {
            $source = $files[$file];
            eval(substr($source, strlen('<?php')));
        }
        self::$defaultClassesLoaded = true;
    }

    public function testInvalidOperationIdentifiersAreMappedToStablePhpNames(): void
    {
        $raw = json_decode(
            (string) file_get_contents(__DIR__ . '/fixtures/accounts-openapi30.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $raw['paths']['/users']['post']['operationId'] = 'operation-with-hyphens';
        $contract = (new SpecificationNormalizer())->fromJson(json_encode($raw, JSON_THROW_ON_ERROR));
        $files = (new PhpExecutableEmitter())->emit($contract);

        self::assertStringContainsString("public function post(", $files['src/Resources/Users.php']);
        self::assertStringContainsString("'method' => 'POST'", $files['src/Resources/Users.php']);
        self::assertStringContainsString("'path' => '/users'", $files['src/Resources/Users.php']);
        self::assertStringNotContainsString("'operation-with-hyphens'", $files['src/Resources/Users.php']);
        self::assertStringContainsString(
            'extends \\Generated\\Sdk\\Client',
            $files['src/Resources/Users.php'],
        );
        self::assertStringContainsString('$this->executeBody(', $files['src/Resources/Users.php']);
    }

    public function testNullablePrimitiveAnyOfIsSupportedForHttpParameters(): void
    {
        $raw = json_decode(
            (string) file_get_contents(__DIR__ . '/fixtures/accounts-openapi30.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $raw['paths']['/users/{id}']['get']['parameters'][1]['schema'] = [
            'anyOf' => [
                ['type' => 'string'],
                ['type' => 'null'],
            ],
        ];
        $contract = (new SpecificationNormalizer())->fromJson(json_encode($raw, JSON_THROW_ON_ERROR));
        $files = (new PhpExecutableEmitter())->emit($contract);

        self::assertStringContainsString(
            'public ?string $verbose;',
            $files['src/GetParams/Users/ById.php'],
        );
    }

    public function testEnumHttpParametersAreEnums(): void
    {
        $raw = json_decode(
            (string) file_get_contents(__DIR__ . '/fixtures/accounts-openapi30.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $raw['paths']['/users/{id}']['get']['parameters'][1]['schema'] = [
            'type' => 'string',
            'enum' => ['brief', 'full'],
        ];
        $contract = (new SpecificationNormalizer())->fromJson(json_encode($raw, JSON_THROW_ON_ERROR));
        $files = (new PhpExecutableEmitter(
            'Example\\EnumParameterSdk',
            'example/enum-parameter-sdk',
        ))->emit($contract);

        // The parameter is an enum, which already refuses any other value, so no rule repeats the list.
        self::assertStringNotContainsString("'enum' => [", $files['src/GetParams/Users/ById.php']);
        $enumFiles = array_values(array_filter(array_keys($files), static fn (string $path): bool => str_starts_with($path, 'src/Enums/') && str_contains($path, '/Query/')));
        self::assertCount(1, $enumFiles);
        self::assertStringContainsString("case Brief = 'brief';", $files[$enumFiles[0]]);
        self::assertStringContainsString("case Full = 'full';", $files[$enumFiles[0]]);

        foreach ([...$enumFiles, 'src/Client.php', 'src/Resources/Users.php', 'src/GetParams/Users/ById.php'] as $file) {
            eval(substr($files[$file], strlen('<?php')));
        }
        $transport = new class implements \SDKGenerator\Runtime\Transport\TransportInterface {
            public function send(string $method, string $url, array $headers, ?string $body): \SDKGenerator\Runtime\Transport\HttpResponse
            {
                throw new \RuntimeException('Valid enum value reached transport.');
            }
        };
        $client = \Example\EnumParameterSdk\Client::connect(\SDKGenerator\Generator\Tests\Support\Cfg::make(
            'https://api.example.test',
            transport: $transport,
        ));
        try {
            new \Example\EnumParameterSdk\GetParams\Users\ById((object) ['verbose' => 'invalid']);
            self::fail('A value outside the declared set was accepted.');
        } catch (\ValueError) {
            self::assertTrue(true);
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Valid enum value reached transport.');
        $client->resource(\Example\EnumParameterSdk\Resources\Users::class)->getById(1, new \Example\EnumParameterSdk\GetParams\Users\ById((object) ['verbose' => 'brief']));
    }

    public function testInlineSuccessAndErrorResponsesGenerateAndHydrateNamedTypes(): void
    {
        $raw = json_decode(
            (string) file_get_contents(__DIR__ . '/fixtures/accounts-openapi30.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $raw['paths']['/users/{id}']['get']['responses']['200']['content']['application/json']['schema'] = [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'required' => ['id', 'name'],
                'properties' => [
                    'id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                ],
            ],
        ];
        $raw['paths']['/users/{id}']['get']['responses']['404'] = [
            'description' => 'Not found',
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'properties' => ['detail' => ['type' => 'string']],
                    ],
                ],
            ],
        ];
        $raw['paths']['/users/{id}']['get']['responses']['204'] = ['description' => 'No content'];
        $contract = (new SpecificationNormalizer())->fromJson(json_encode($raw, JSON_THROW_ON_ERROR));
        $files = (new PhpExecutableEmitter(
            'Example\\InlineResponseSdk',
            'example/inline-response-sdk',
        ))->emit($contract);

        self::assertArrayHasKey('src/Collections/Users/ById/Get/UsersByIdCollection.php', $files);
        self::assertArrayHasKey('src/Responses/Users/ById/Get/UsersByIdResponse.php', $files);
        self::assertArrayHasKey('src/Responses/Errors/Users/ById/GetStatus404Response.php', $files);
        self::assertStringContainsString(
            '): ?\\Example\\InlineResponseSdk\\Collections\\Users\\ById\\Get\\UsersByIdCollection',
            $files['src/Resources/Users.php'],
        );
        self::assertStringContainsString('    204,', $files['src/Resources/Users.php']);
        self::assertStringContainsString("'responseTypes' =>", $files['src/Resources/Users.php']);
        self::assertStringNotContainsString("'noContentAllowed' => true", $files['src/Resources/Users.php']);
        self::assertStringContainsString('GetStatus404Response', $files['src/Resources/Users.php']);

        foreach ([
            'src/Responses/Users/ById/Get/UsersByIdResponse.php',
            'src/Collections/Users/ById/Get/UsersByIdCollection.php',
            'src/Responses/Errors/Users/ById/GetStatus404Response.php',
        ] as $file) {
            eval(substr($files[$file], strlen('<?php')));
        }
        $response = \SDKGenerator\Runtime\JsonHydrator::decode(
            '[{"id":7,"name":"Ada"}]',
            \Example\InlineResponseSdk\Collections\Users\ById\Get\UsersByIdCollection::class,
        );
        self::assertInstanceOf(\Example\InlineResponseSdk\Collections\Users\ById\Get\UsersByIdCollection::class, $response);
        self::assertInstanceOf(
            \Example\InlineResponseSdk\Responses\Users\ById\Get\UsersByIdResponse::class,
            $response->getArrayCopy()[0],
        );
        self::assertSame(7, $response->getArrayCopy()[0]->id);
        $error = new \Example\InlineResponseSdk\Responses\Errors\Users\ById\GetStatus404Response(
            (object) ['detail' => 'Not found'],
        );
        self::assertInstanceOf(\SDKGenerator\Runtime\DTO::class, $error);
        self::assertSame('Not found', $error->detail);
    }

    public function testOutputIsIdenticalForThreeEquivalentDialects(): void
    {
        self::assertSame($this->files(), $this->files('accounts-openapi30.json'));
        self::assertSame($this->files(), $this->files('accounts-openapi31.json'));
        self::assertArrayHasKey('src/Client.php', $this->files());
        self::assertArrayNotHasKey('src/Core/DTO.php', $this->files());
        self::assertArrayNotHasKey('src/Transport/Psr18Transport.php', $this->files());
    }

    public function testEveryGeneratedPhpFileIsSyntacticallyValid(): void
    {
        foreach ($this->files() as $path => $source) {
            if (!str_ends_with($path, '.php')) {
                continue;
            }
            $file = tempnam(sys_get_temp_dir(), 'sdk-executable-');
            self::assertNotFalse($file);
            try {
                file_put_contents($file, $source);
                exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $lines, $exit);
                self::assertSame(0, $exit, "$path: " . implode("\n", $lines));
                $lines = [];
                $exit = 0;
            } finally {
                unlink($file);
            }
        }
    }

    public function testGeneratedClientPerformsGETAndPOSTAndHydratesTypedResponses(): void
    {
        $this->loadGeneratedClasses();

        $fake = new class implements \SDKGenerator\Runtime\Transport\TransportInterface {
            public array $calls = [];

            public function send(string $method, string $url, array $headers, ?string $body): \SDKGenerator\Runtime\Transport\HttpResponse
            {
                $this->calls[] = compact('method', 'url', 'headers', 'body');
                $payload = json_encode([
                    'id' => 42,
                    'name' => 'Ada',
                    'role' => 'admin',
                    'profile' => ['city' => 'Madrid', 'visits' => 3],
                    'labels' => ['php', 'sdk'],
                ], JSON_THROW_ON_ERROR);
                return new \SDKGenerator\Runtime\Transport\HttpResponse(
                    $method === 'GET' ? 200 : 201,
                    $payload,
                );
            }
        };
        $client = \Example\ExecutableSdk\Client::connect(\SDKGenerator\Generator\Tests\Support\Cfg::make('https://api.example.test/v1/', transport: $fake));
        $user = $client->resource(\Example\ExecutableSdk\Resources\Users::class)->getById(42, new \Example\ExecutableSdk\GetParams\Users\ById((object) ['verbose' => false]));
        self::assertInstanceOf(\Example\ExecutableSdk\DTOs\User::class, $user);
        self::assertSame(42, $user->id);
        self::assertSame('Ada', $user->name);
        self::assertSame('Madrid', $user->profile->city);
        self::assertSame(3, $user->profile->visits);
        self::assertSame(\Example\ExecutableSdk\Enums\User\RoleEnum::Admin, $user->role);
        self::assertInstanceOf(\Example\ExecutableSdk\Collections\StringCollection::class, $user->labels);
        self::assertSame(['php', 'sdk'], $user->labels->getArrayCopy());
        self::assertFalse(isset($user->nickname));
        self::assertSame('GET', $fake->calls[0]['method']);
        self::assertSame('https://api.example.test/v1/users/42?verbose=false', $fake->calls[0]['url']);
        self::assertNull($fake->calls[0]['body']);

        $input = new \Example\ExecutableSdk\DTOs\NewUser();
        $input->name = 'Grace';
        $input->role = \Example\ExecutableSdk\Enums\NewUser\RoleEnum::Viewer;
        $result = $client->resource(\Example\ExecutableSdk\Resources\Users::class)->post($input);
        self::assertInstanceOf(\Example\ExecutableSdk\DTOs\User::class, $result);
        self::assertSame('POST', $fake->calls[1]['method']);
        self::assertSame('https://api.example.test/v1/users', $fake->calls[1]['url']);
        self::assertSame('application/json', $fake->calls[1]['headers']['Content-Type']);
        self::assertSame(['name' => 'Grace', 'role' => 'viewer'], json_decode(
            $fake->calls[1]['body'],
            true,
            512,
            JSON_THROW_ON_ERROR,
        ));
    }

    public function testGeneratedClientRejectsUnexpectedHttpStatus(): void
    {
        if (!class_exists(\Example\ExecutableSdk\Client::class, false)) {
            $this->loadGeneratedClasses();
        }
        $fake = new class implements \SDKGenerator\Runtime\Transport\TransportInterface {
            public function send(string $method, string $url, array $headers, ?string $body): \SDKGenerator\Runtime\Transport\HttpResponse
            {
                return new \SDKGenerator\Runtime\Transport\HttpResponse(404, '{"error":"not found"}');
            }
        };
        $client = \Example\ExecutableSdk\Client::connect(\SDKGenerator\Generator\Tests\Support\Cfg::make('https://api.example.test/v1', transport: $fake));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unexpected HTTP status from GET /users/{id}: 404');
        $client->resource(\Example\ExecutableSdk\Resources\Users::class)->getById(1);
    }

    public function testUndeclaredHTTPErrorRetainsStatusAndResponseWithoutAssumingErrorDTO(): void
    {
        if (!class_exists(\Example\ExecutableSdk\Client::class, false)) {
            $this->loadGeneratedClasses();
        }
        $fake = new class implements \SDKGenerator\Runtime\Transport\TransportInterface {
            public function send(string $method, string $url, array $headers, ?string $body): \SDKGenerator\Runtime\Transport\HttpResponse
            {
                return new \SDKGenerator\Runtime\Transport\HttpResponse(429, '{"reason":"throttled"}');
            }
        };
        $client = \Example\ExecutableSdk\Client::connect(\SDKGenerator\Generator\Tests\Support\Cfg::make('https://api.example.test/v1', transport: $fake));
        try {
            $client->resource(\Example\ExecutableSdk\Resources\Users::class)->getById(1);
            self::fail('Unexpected status did not throw');
        } catch (\SDKGenerator\Runtime\ApiException $e) {
            self::assertSame(429, $e->getCode());
            self::assertNull($e->error);
            self::assertSame('{"reason":"throttled"}', $e->response->body);
        }
    }

    public function testAnAnswerWithoutARequiredFieldIsReadAsItCame(): void
    {
        if (!class_exists(\Example\ExecutableSdk\Client::class, false)) {
            $this->loadGeneratedClasses();
        }
        $fake = new class implements \SDKGenerator\Runtime\Transport\TransportInterface {
            public function send(string $method, string $url, array $headers, ?string $body): \SDKGenerator\Runtime\Transport\HttpResponse
            {
                return new \SDKGenerator\Runtime\Transport\HttpResponse(200, '{"name":"Ada"}');
            }
        };
        $client = \Example\ExecutableSdk\Client::connect(\SDKGenerator\Generator\Tests\Support\Cfg::make('https://api.example.test/v1', transport: $fake));
        // The answer is trusted: the field the API left out is simply not set.
        $user = $client->resource(\Example\ExecutableSdk\Resources\Users::class)->getById(1);
        self::assertSame('Ada', $user->name);
        self::assertFalse(isset($user->id));
    }

    public function testHydratorRejectsInvalidScalarTypes(): void
    {
        if (!class_exists(\Example\ExecutableSdk\Client::class, false)) {
            $this->loadGeneratedClasses();
        }
        $fake = new class implements \SDKGenerator\Runtime\Transport\TransportInterface {
            public function send(string $method, string $url, array $headers, ?string $body): \SDKGenerator\Runtime\Transport\HttpResponse
            {
                return new \SDKGenerator\Runtime\Transport\HttpResponse(200, '{"id":"oops","name":"Ada"}');
            }
        };
        $client = \Example\ExecutableSdk\Client::connect(\SDKGenerator\Generator\Tests\Support\Cfg::make('https://api.example.test/v1', transport: $fake));
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid scalar value');
        $client->resource(\Example\ExecutableSdk\Resources\Users::class)->getById(1);
    }
}
