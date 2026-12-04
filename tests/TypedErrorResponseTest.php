<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Tests;

use SDKGenerator\Generator\Generation\PhpExecutableEmitter;
use SDKGenerator\Generator\Parsing\SpecificationNormalizer;
use PHPUnit\Framework\TestCase;

final class TypedErrorResponseTest extends TestCase
{
    /** @return array<string,string> */
    private static function files(): array
    {
        $input = file_get_contents(__DIR__ . '/fixtures/accounts-openapi31.json');
        self::assertIsString($input);
        $spec = json_decode($input, true, 512, JSON_THROW_ON_ERROR);
        $spec['components']['schemas']['ApiError'] = [
            'type' => 'object',
            'required' => ['message', 'code'],
            'properties' => [
                'message' => ['type' => 'string', 'minLength' => 3],
                'code' => ['type' => 'integer'],
            ],
        ];
        $error = [
            'description' => 'Error',
            'content' => ['application/json' => ['schema' => [
                '$ref' => '#/components/schemas/ApiError',
            ]]],
        ];
        $spec['paths']['/users/{id}']['get']['responses']['404'] = $error;
        $spec['paths']['/users/{id}']['get']['responses']['default'] = $error;
        $contract = (new SpecificationNormalizer())->fromJson(json_encode($spec, JSON_THROW_ON_ERROR));
        return (new PhpExecutableEmitter('Example\\ErrorSdk', 'example/error-sdk'))->emit($contract);
    }

    public static function setUpBeforeClass(): void
    {
        $files = self::files();
        foreach ([
            'src/Enums/NewUser/RoleEnum.php', 'src/Enums/User/RoleEnum.php',
            'src/Collections/StringCollection.php',
            'src/DTOs/ApiError.php', 'src/DTOs/Profile.php',
            'src/DTOs/NewUser.php', 'src/DTOs/User.php',
            'src/Client.php', 'src/Resources/Users.php',
        ] as $path) {
            self::assertArrayHasKey($path, $files);
            eval(substr($files[$path], strlen('<?php')));
        }
    }

    private static function connect(int $status, string $body): \Example\ErrorSdk\Client
    {
        $transport = new class($status, $body) implements \SDKGenerator\Runtime\Transport\TransportInterface {
            public function __construct(private int $status, private string $body) {}
            public function send(string $method, string $url, array $headers, ?string $body): \SDKGenerator\Runtime\Transport\HttpResponse
            {
                return new \SDKGenerator\Runtime\Transport\HttpResponse(
                    $this->status,
                    $this->body,
                    ['X-Correlation-ID' => 'test-123'],
                );
            }
        };
        return \Example\ErrorSdk\Client::connect(\SDKGenerator\Generator\Tests\Support\Cfg::make('https://api.example.test/v1', transport: $transport));
    }

    public function testDeclaredErrorResponseHydratesTypedDTOAndRetainsRawHTTP(): void
    {
        $payload = '{"message":"Missing user","code":4041}';
        try {
            $client = self::connect(404, $payload);
            $client->resource(\Example\ErrorSdk\Resources\Users::class)->getById(42);
            self::fail('Expected typed HTTP exception');
        } catch (\SDKGenerator\Runtime\ApiException $e) {
            self::assertInstanceOf(\RuntimeException::class, $e);
            self::assertSame(404, $e->getCode());
            self::assertSame(404, $e->response->status);
            self::assertSame($payload, $e->response->body);
            self::assertSame('test-123', $e->response->headers['X-Correlation-ID']);
            self::assertInstanceOf(\Example\ErrorSdk\DTOs\ApiError::class, $e->error);
            self::assertSame('Missing user', $e->error->message);
            self::assertSame(4041, $e->error->code);
            self::assertNull($e->getPrevious());
        }
    }

    public function testDefaultErrorSchemaAppliesToOtherwiseUnknownStatus(): void
    {
        try {
            $client = self::connect(503, '{"message":"Service unavailable","code":503}');
            $client->resource(\Example\ErrorSdk\Resources\Users::class)->getById(42);
            self::fail('Expected HTTP exception');
        } catch (\SDKGenerator\Runtime\ApiException $e) {
            self::assertSame(503, $e->response->status);
            self::assertInstanceOf(\Example\ErrorSdk\DTOs\ApiError::class, $e->error);
            self::assertSame(503, $e->error->code);
        }
    }

    public function testAnErrorDTOThatLacksARequiredFieldIsReadAsItCame(): void
    {
        try {
            $client = self::connect(404, '{"message":"No"}');
            $client->resource(\Example\ErrorSdk\Resources\Users::class)->getById(42);
            self::fail('Expected HTTP exception');
        } catch (\SDKGenerator\Runtime\ApiException $e) {
            self::assertSame(404, $e->response->status);
            self::assertSame('{"message":"No"}', $e->response->body);
            // The answer is trusted: the model is built from what the API sent, and nothing went wrong to explain.
            self::assertInstanceOf(\Example\ErrorSdk\DTOs\ApiError::class, $e->error);
            self::assertSame('No', $e->error->message);
            self::assertNull($e->getPrevious());
        }
    }

    public function testErrorDecoderDoesNotLoseRawBodyOnInvalidJson(): void
    {
        try {
            $client = self::connect(404, '{broken');
            $client->resource(\Example\ErrorSdk\Resources\Users::class)->getById(42);
            self::fail('Expected HTTP exception');
        } catch (\SDKGenerator\Runtime\ApiException $e) {
            self::assertSame('{broken', $e->response->body);
            self::assertNull($e->error);
            self::assertInstanceOf(\JsonException::class, $e->getPrevious());
        }
    }
}
