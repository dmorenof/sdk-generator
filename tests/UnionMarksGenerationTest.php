<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Tests;

use SDKGenerator\Generator\Generation\PhpExecutableEmitter;
use SDKGenerator\Generator\Parsing\SpecificationNormalizer;
use PHPUnit\Framework\TestCase;

/** How a union recognizes its branch without embedded schemas: marks, a tag nobody declared, and what an ambiguous oneOf builds. */
final class UnionMarksGenerationTest extends TestCase
{
    /** @var array<string, string> */
    private static array $files = [];
    /** @var list<array{where: string, message: string}> */
    private static array $warnings = [];

    public static function setUpBeforeClass(): void
    {
        $ref = static fn (string $name): array => ['$ref' => "#/components/schemas/$name"];
        $object = static fn (array $required, array $properties): array => ['type' => 'object', 'required' => $required, 'properties' => $properties];
        $source = json_encode(['openapi' => '3.0.3', 'info' => ['title' => 'Marks', 'version' => '1'], 'paths' => [], 'components' => ['schemas' => [
            'Customer' => $object(['id', 'object', 'created'], ['id' => ['type' => 'string'], 'object' => ['type' => 'string', 'enum' => ['customer']],
                'created' => ['type' => 'integer'], 'email' => ['type' => 'string', 'nullable' => true]]),
            'DeletedCustomer' => $object(['id', 'object', 'deleted'], ['id' => ['type' => 'string'], 'object' => ['type' => 'string', 'enum' => ['customer']],
                'deleted' => ['type' => 'boolean', 'enum' => [true]]]),
            'ExpandableCustomer' => ['nullable' => true, 'anyOf' => [['type' => 'string', 'maxLength' => 10], $ref('Customer'), $ref('DeletedCustomer')]],
            'Hangup' => ['type' => 'string', 'enum' => ['hangup']],
            'Detect' => ['type' => 'string', 'enum' => ['machineDetection']],
            'Action' => ['oneOf' => [$ref('Hangup'), $ref('Detect')]],
            'NumberOrder' => $object([], ['type' => ['type' => 'string', 'enum' => ['NUMBER_PURCHASE']], 'number' => ['type' => 'string']]),
            'AlphaOrder' => $object([], ['type' => ['type' => 'string', 'enum' => ['ALPHANUMERIC_REGISTRATION']], 'sender' => ['type' => 'string']]),
            'Order' => ['oneOf' => [$ref('NumberOrder'), $ref('AlphaOrder')]],
            'PlatformError' => $object([], ['requestError' => ['type' => 'object']]),
            'CamaraError' => $object([], ['status' => ['type' => 'integer'], 'code' => ['type' => 'string']]),
            'ErrorChoice' => ['oneOf' => [$ref('PlatformError'), $ref('CamaraError')]],
            'EmailSubscription' => $object(['events'], ['events' => ['type' => 'array', 'items' => ['type' => 'string']], 'name' => ['type' => 'string', 'description' => 'E-mail']]),
            'SmsSubscription' => $object(['events'], ['events' => ['type' => 'array', 'items' => ['type' => 'string']], 'name' => ['type' => 'string', 'description' => 'SMS']]),
            'Subscription' => ['oneOf' => [$ref('EmailSubscription'), $ref('SmsSubscription')]],
            'EmailHook' => $object(['events'], ['events' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['OPEN', 'CLICK', 'DELIVERY']]]]),
            'SmsHook' => $object(['events'], ['events' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['DELIVERY', 'SEEN']]]]),
            'Hook' => ['oneOf' => [$ref('EmailHook'), $ref('SmsHook')]],
            'Charge' => $object(['id'], ['id' => ['type' => 'string'], 'customer' => $ref('ExpandableCustomer')]),
        ]]], JSON_THROW_ON_ERROR);
        $emitter = new PhpExecutableEmitter('Example\\MarksSdk', 'example/marks');
        self::$files = $emitter->emit((new SpecificationNormalizer())->fromJson($source));
        self::$warnings = $emitter->unionWarnings();
        spl_autoload_register(static function (string $class): void {
            $prefix = 'Example\\MarksSdk\\';
            if (str_starts_with($class, $prefix)) {
                $path = 'src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (isset(self::$files[$path])) {
                    eval(substr(self::$files[$path], 5));
                }
            }
        });
    }

    public function testNoSchemaIsEmbedded(): void
    {
        foreach (self::$files as $path => $source) {
            self::assertStringNotContainsString('SCHEMA_DEFINITIONS', $source, $path);
            self::assertStringNotContainsString('BRANCH_SCHEMAS', $source, $path);
        }
        self::assertMatchesRegularExpression("/'deleted' => \\[\\s*true,\\s*\\]/", self::$files['src/DTOs/AnyOfExpandableCustomer.php']);
    }

    public function testATombstoneAndTheLiveObjectAreToldApartByTheirMarks(): void
    {
        $read = static fn (string $json) => \SDKGenerator\Runtime\DTO::readingResponse(
            static fn () => new \Example\MarksSdk\DTOs\Charge(json_decode($json, false, 512, JSON_THROW_ON_ERROR)),
        );
        self::assertSame(['cus_1'], $read('{"id":"ch","customer":"cus_1"}')->customer->matchedVariants());
        $live = $read('{"id":"ch","customer":{"id":"cus_1","object":"customer","created":1}}')->customer->matchedVariants();
        self::assertCount(1, $live);
        self::assertInstanceOf(\Example\MarksSdk\DTOs\Customer::class, $live[0]);
        $gone = $read('{"id":"ch","customer":{"id":"cus_1","object":"customer","deleted":true}}')->customer->matchedVariants();
        self::assertCount(1, $gone);
        self::assertInstanceOf(\Example\MarksSdk\DTOs\DeletedCustomer::class, $gone[0]);
        // The referenced union is `nullable: true` beside its anyOf: null is one more branch.
        self::assertSame([null], $read('{"id":"ch","customer":null}')->customer->matchedVariants());
    }

    public function testScalarEnumsAndAnUndeclaredTagNeedNoWarning(): void
    {
        $wheres = array_column(self::$warnings, 'where');
        self::assertSame([], array_filter($wheres, static fn (string $w): bool => str_contains($w, 'Action') || str_contains($w, 'Order')));
        // Two string enums are one enum of both.
        self::assertSame('machineDetection', \Example\MarksSdk\Enums\Action::from('machineDetection')->value);
        $order = \Example\MarksSdk\DTOs\OneOfOrder::fromValue((object) ['type' => 'ALPHANUMERIC_REGISTRATION', 'sender' => 'ACME']);
        self::assertInstanceOf(\Example\MarksSdk\DTOs\AlphaOrder::class, $order->matchedVariants()[0]);
    }

    public function testBranchesThatAreTheSameObjectAreOneModelNamedAfterTheUnion(): void
    {
        self::assertArrayNotHasKey('src/DTOs/OneOfSubscription.php', self::$files);
        self::assertArrayHasKey('src/DTOs/Subscription.php', self::$files);
        $subscription = new \Example\MarksSdk\DTOs\Subscription((object) ['events' => ['sent'], 'name' => 'x']);
        self::assertSame('x', $subscription->name);
    }

    public function testTheValuesOfAMemberTellBranchesOfTheSameShapeApart(): void
    {
        $read = static fn (string $json) => \SDKGenerator\Runtime\DTO::readingResponse(
            static fn () => \Example\MarksSdk\DTOs\OneOfHook::fromValue(json_decode($json, false, 512, JSON_THROW_ON_ERROR)),
        );
        self::assertInstanceOf(\Example\MarksSdk\DTOs\EmailHook::class, $read('{"events":["OPEN","DELIVERY"]}')->matchedVariants()[0]);
        self::assertInstanceOf(\Example\MarksSdk\DTOs\SmsHook::class, $read('{"events":["SEEN"]}')->matchedVariants()[0]);
        // DELIVERY alone is both: the contract gives nothing to decide, so the SDK says so instead of picking one.
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('does not show which of');
        $read('{"events":["DELIVERY"]}');
    }

    public function testBranchesNothingTellsApartAreReadByTheirMembers(): void
    {
        $warning = array_values(array_filter(self::$warnings, static fn (array $w): bool => str_contains($w['where'], 'ErrorChoice')));
        self::assertCount(1, $warning);
        self::assertStringContainsString('narrowest', $warning[0]['message']);
        $read = static fn (object $value) => \SDKGenerator\Runtime\DTO::readingResponse(static fn () => \Example\MarksSdk\DTOs\OneOfErrorChoice::fromValue($value));
        self::assertInstanceOf(\Example\MarksSdk\DTOs\PlatformError::class, $read((object) ['requestError' => (object) []])->matchedVariants()[0]);
        self::assertInstanceOf(\Example\MarksSdk\DTOs\CamaraError::class, $read((object) ['status' => 403, 'code' => 'DENIED'])->matchedVariants()[0]);
        // Nothing in the value says which: neither the contract nor the answer tell, and the SDK does not guess.
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('does not show which of');
        $read((object) []);
    }
}
