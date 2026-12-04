<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Tests;

use SDKGenerator\Generator\Generation\PhpExecutableEmitter;
use SDKGenerator\Generator\Generation\PhpLiteral;
use SDKGenerator\Generator\Parsing\SpecificationNormalizer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class DtoValidationTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function spec(): array
    {
        $content = file_get_contents(__DIR__ . '/fixtures/accounts-openapi31.json');
        self::assertIsString($content);
        $raw = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $models = &$raw['components']['schemas'];
        $models['NewUser']['properties']['name']['minLength'] = 3;
        $models['NewUser']['properties']['name']['maxLength'] = 12;
        $models['NewUser']['properties']['name']['pattern'] = '^\p{Lu}.+$';
        $models['NewUser']['properties']['generatedId'] = [
            'type' => 'integer',
            'readOnly' => true,
        ];
        $models['NewUser']['required'][] = 'generatedId';
        $models['Profile']['properties']['city']['minLength'] = 3;
        $models['Profile']['properties']['serverLabel'] = [
            'type' => 'string',
            'readOnly' => true,
        ];
        $models['Profile']['properties']['privateLabel'] = [
            'type' => 'string',
            'writeOnly' => true,
        ];
        $models['Profile']['properties']['visits']['minimum'] = 0;
        $models['User']['properties']['id']['minimum'] = 1;
        $models['User']['properties']['id']['maximum'] = 999;
        $models['User']['properties']['name']['maxLength'] = 8;
        $models['User']['properties']['nickname']['minLength'] = 2;
        $models['User']['properties']['labels']['minItems'] = 1;
        $models['User']['properties']['labels']['maxItems'] = 2;
        $raw['paths']['/users/{id}']['get']['parameters'][0]['schema']['minimum'] = 1;
        return $raw;
    }

    /** @return array<string, string> */
    private static function generated(): array
    {
        $contract = (new SpecificationNormalizer())->fromJson(json_encode(self::spec(), JSON_THROW_ON_ERROR));
        return (new PhpExecutableEmitter('Example\\ConstraintSdk', 'example/constraint-sdk'))->emit($contract);
    }

    public static function setUpBeforeClass(): void
    {
        $files = self::generated();
        foreach ([
            'src/Enums/NewUser/RoleEnum.php', 'src/Enums/User/RoleEnum.php',
            'src/Collections/StringCollection.php',
            'src/DTOs/Profile.php', 'src/DTOs/NewUser.php', 'src/DTOs/User.php',
            'src/Client.php', 'src/Resources/Users.php',
            
        ] as $path) {
            self::assertArrayHasKey($path, $files);
            eval(substr($files[$path], strlen('<?php')));
        }
    }

    public function testConstraintsAreDeclarationsWithOneInheritedImplementation(): void
    {
        $files = self::generated();
        self::assertStringContainsString("'minLength' => 3", $files['src/DTOs/NewUser.php']);
        self::assertStringContainsString("'maxLength' => 12", $files['src/DTOs/NewUser.php']);
        self::assertStringContainsString("'maxItems' => 2", $files['src/DTOs/User.php']);
        self::assertStringContainsString("'minimum' => 1", $files['src/Resources/Users.php']);
        self::assertStringNotContainsString('function validate(', $files['src/DTOs/NewUser.php']);
        foreach ($files as $path => $content) {
            if (str_ends_with($path, '.php')) {
                self::assertDoesNotMatchRegularExpression('/\barray\s*\(/i', $content, $path);
            }
        }
    }

    public function testUnicodeOptionalNullAndNestedValidDTO(): void
    {
        $new = new \Example\ConstraintSdk\DTOs\NewUser((object)['name' => 'Été']);
        self::assertSame('Été', $new->name);
        $user = new \Example\ConstraintSdk\DTOs\User((object)[
            'id' => 7, 'name' => 'Ada', 'nickname' => null,
            'labels' => ['php'], 'profile' => (object)['city' => 'Madrid', 'visits' => 0],
        ]);
        $user->validate();
        self::assertSame('Madrid', $user->profile->city);
        self::assertNull($user->nickname);
        $withoutOptionals = new \Example\ConstraintSdk\DTOs\User((object)['id' => 7, 'name' => 'Ada']);
        self::assertArrayNotHasKey(
            'labels',
            json_decode((string)$withoutOptionals, true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testInboundMinLengthConstraintThrows(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('minLength');
        new \Example\ConstraintSdk\DTOs\NewUser((object)['name' => 'Li']);
    }

    public function testPatternConstraintValidatesStringValues(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('pattern');
        new \Example\ConstraintSdk\DTOs\NewUser((object)['name' => 'lowercase']);
    }

    public function testReadOnlyRequiredFieldIsOmittedFromRequestSerialization(): void
    {
        $request = new \Example\ConstraintSdk\DTOs\NewUser((object) [
            'name' => 'Grace',
        ]);
        self::assertArrayNotHasKey(
            'generatedId',
            json_decode(json_encode($request, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testReadOnlyFieldsRemainAndWriteOnlyFieldsAreOmittedInResponseSerialization(): void
    {
        $user = new \Example\ConstraintSdk\DTOs\User((object) [
            'id' => 1,
            'name' => 'Ada',
            'profile' => (object) [
                'city' => 'Madrid',
                'serverLabel' => 'trusted',
                'privateLabel' => 'secret',
            ],
        ]);
        $profile = json_decode((string) $user, true, 512, JSON_THROW_ON_ERROR)['profile'];
        self::assertSame(
            'trusted',
            $profile['serverLabel'],
        );
        self::assertArrayNotHasKey('privateLabel', $profile);
    }

    public function testReadOnlyFieldsAreFilteredRecursivelyFromRequestPayloads(): void
    {
        $request = new class((object) ['profile' => (object) [
            'city' => 'Madrid',
            'serverLabel' => 'trusted',
            'privateLabel' => 'secret',
        ]]) extends \SDKGenerator\Runtime\Request {
            public \Example\ConstraintSdk\DTOs\Profile $profile;
        };
        self::assertSame(
            ['profile' => ['city' => 'Madrid', 'privateLabel' => 'secret']],
            json_decode(json_encode($request, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testMaxLengthIsCheckedByValidateAfterMutation(): void
    {
        $dto = new \Example\ConstraintSdk\DTOs\NewUser((object)['name' => 'Grace']);
        $this->expectException(UnexpectedValueException::class);
        $dto->name = 'An excessively long name';
        $this->expectExceptionMessage('maxLength');
        $dto->validate();
    }

    public function testNumberBoundsAndNestedDTOValidation(): void
    {
        $dto = new \Example\ConstraintSdk\DTOs\User((object)[
            'id' => 7, 'name' => 'Ada', 'profile' => (object)['city' => 'Madrid'],
        ]);
        try {
            $dto->id = 1000;
            $dto->validate();
            self::fail('Expected maximum failure');
        } catch (UnexpectedValueException $e) {
            self::assertStringContainsString('maximum', $e->getMessage());
        }
        $dto->id = 7;
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('minLength');
        $dto->profile->city = 'A';
    }

    public function testTypedCollectionCountsAreRevalidated(): void
    {
        $dto = new \Example\ConstraintSdk\DTOs\User((object)[
            'id' => 7, 'name' => 'Ada', 'labels' => ['php'],
        ]);
        $dto->labels->append('sdk');
        $dto->validate();
        $dto->labels->append('extra');
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('maxItems');
        $dto->validate();
    }

    public function testEmptyCollectionFailsMinItems(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('minItems');
        new \Example\ConstraintSdk\DTOs\User((object)[
            'id' => 7, 'name' => 'Ada', 'labels' => [],
        ]);
    }

    public function testAPathValueIsNotCheckedWhenSending(): void
    {
        $transport = new class implements \SDKGenerator\Runtime\Transport\TransportInterface {
            public int $calls = 0;
            public function send(string $method, string $url, array $headers, ?string $body): \SDKGenerator\Runtime\Transport\HttpResponse
            {
                ++$this->calls;
                throw new \LogicException('Unexpected HTTP');
            }
        };
        $client = \Example\ConstraintSdk\Client::connect(\SDKGenerator\Generator\Tests\Support\Cfg::make('https://api.example.test/v1', transport: $transport));
        // A call only serializes: the identifier is sent as it is, and the transport (which refuses everything) is reached.
        try {
            $client->resource(\Example\ConstraintSdk\Resources\Users::class)->getById(0);
            self::fail('The request was not sent');
        } catch (\LogicException $e) {
            self::assertSame('Unexpected HTTP', $e->getMessage());
        }
        self::assertSame(1, $transport->calls);
    }

    public function testInvalidBodyDTOCannotReachHTTP(): void
    {
        $transport = new class implements \SDKGenerator\Runtime\Transport\TransportInterface {
            public int $calls = 0;
            public function send(string $method, string $url, array $headers, ?string $body): \SDKGenerator\Runtime\Transport\HttpResponse
            {
                ++$this->calls;
                throw new \LogicException('Unexpected HTTP');
            }
        };
        $client = \Example\ConstraintSdk\Client::connect(\SDKGenerator\Generator\Tests\Support\Cfg::make('https://api.example.test/v1', transport: $transport));
        $dto = new \Example\ConstraintSdk\DTOs\NewUser();
        try {
            $dto->name = 'Li';
            $client->resource(\Example\ConstraintSdk\Resources\Users::class)->post($dto);
            self::fail('Expected validation error');
        } catch (UnexpectedValueException $e) {
            self::assertStringContainsString('minLength', $e->getMessage());
        }
        self::assertSame(0, $transport->calls);
    }

    public function testContradictoryBoundsAreNotSilentlyAccepted(): void
    {
        $spec = self::spec();
        $spec['components']['schemas']['NewUser']['properties']['name']['minLength'] = 25;
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Contradictory minLength and maxLength');
        (new SpecificationNormalizer())->fromJson(json_encode($spec, JSON_THROW_ON_ERROR));
    }

    public function testArrayItemConstraintIsEmittedOnCollectionType(): void
    {
        $spec = self::spec();
        $spec['components']['schemas']['User']['properties']['labels']['items']['minLength'] = 2;
        $contract = (new SpecificationNormalizer())->fromJson(json_encode($spec, JSON_THROW_ON_ERROR));
        $files = (new PhpExecutableEmitter('Example\\UnsupportedSdk', 'example/unsupported-sdk'))->emit($contract);
        self::assertStringContainsString(
            'protected const array ITEM_VALIDATION',
            $files['src/Collections/User/LabelsCollection.php'],
        );
        self::assertStringContainsString("'minLength' => 2", $files['src/Collections/User/LabelsCollection.php']);
    }

    public function testPhpLiteralUsesSquareBracketsForNestedArrays(): void
    {
        $input = ['words' => ['a', 'b'], 'nullable' => null, 'minLength' => 3];
        $literal = PhpLiteral::export($input);
        self::assertStringNotContainsString('array (', $literal);
        self::assertSame($input, eval('return ' . $literal . ';'));
    }
}
