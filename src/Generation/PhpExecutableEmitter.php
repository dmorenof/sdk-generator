<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Generation;

use SDKGenerator\Generator\Contract\ApiContract;
use SDKGenerator\Generator\Contract\SecuritySchemeDefinition;

/**
 * End-to-end HTTP SDK emitter.
 *
 * It adds the instance client and executable resource methods to the contract
 * emitter. No API-specific rules are coded here. Transport, hydration,
 * validation and security are inherited from the shared sdk-generator/sdk-runtime
 * package; the generator is never required at runtime.
 */
final class PhpExecutableEmitter
{
    private ?PhpModelNameResolver $modelNames = null;
    /** @var list<SecuritySchemeDefinition> */
    private array $securitySchemes = [];
    /** @var array<string, array{type:?string,nullable:bool,schemaNullable:bool,noContentAllowed:bool,byStatus?:array<int,array{type:?string,schemaNullable:bool}>}> */
    private array $operationSuccessTypes = [];
    /** @var array<string, array<string, string>> */
    private array $operationErrorTypes = [];
    public function __construct(
        private readonly string $namespace = 'Generated\Sdk',
        private readonly string $packageName = 'example/generated-sdk',
        /** @var array<string,string> Route prefix => generated class. */
        private readonly array $apiGroups = [],
        /** Embed each union branch's whole schema instead of its marks (see PhpContractEmitter). */
        private readonly bool $unionSchemas = false,
    ) {}

    /** @var list<array{where: string, message: string}> */
    private array $repairs = [];

    /** @var list<array{where: string, message: string}> */
    private array $unionWarnings = [];

    /**
     * oneOf unions whose branches no mark tells apart, found by the last emission, and what the generated SDK does with such a value.
     *
     * @return list<array{where: string, message: string}>
     */
    public function unionWarnings(): array
    {
        return $this->unionWarnings;
    }

    /**
     * What the last emission repaired in a contract read in repair mode.
     *
     * @return list<array{where: string, message: string}>
     */
    public function repairs(): array
    {
        return $this->repairs;
    }

    /** @return array<string, string> */
    public function emit(ApiContract $contract): array
    {
        $this->securitySchemes = $contract->securitySchemes;
        $contractEmitter = new PhpContractEmitter($this->namespace, $this->packageName, $this->unionSchemas);
        $files = $contractEmitter->emit($contract);
        $contract = $contractEmitter->emittedContract() ?? $contract;
        $this->repairs = $contractEmitter->repairs();
        $this->unionWarnings = $contractEmitter->unionWarnings();
        $this->modelNames = new PhpModelNameResolver(
            $this->namespace,
            $contract->models,
            PhpContractEmitter::modelRolesFor($contract),
            ($contract->annotations['x-sdk-repair'] ?? false) === true,
        );
        $this->operationSuccessTypes = $contractEmitter->operationSuccessTypes();
        $this->operationErrorTypes = $contractEmitter->operationErrorTypes();
        $parameterTypes = new ParameterTypes($contractEmitter->operationParameterTypes(), $contractEmitter->operationParameterEnums());
        $requests = (new PhpOperationRequestEmitter(
            $this->namespace, $this->modelNames, $contractEmitter->operationBodyTypes(), $parameterTypes,
        ))->emitExecutable($contract);
        foreach ($requests['files'] as $path => $_source) {
            if (isset($files[$path])) {
                throw new \InvalidArgumentException("Operation Request conflicts with schema DTO: $path");
            }
        }
        unset(
            $files['src/Api/Operations.php'],
            $files['src/Api/OperationCatalog.php'],
        );
        foreach (array_keys($files) as $path) {
            if (str_starts_with($path, 'src/Api/')) {
                unset($files[$path]);
            }
        }
        $files = array_replace(
            $files,
            $requests['files'],
            (new PhpResourceEmitter(
                $this->namespace,
                $this->modelNames,
                new ResourceContext(
                    $this->securitySchemes,
                    $this->operationSuccessTypes,
                    $this->operationErrorTypes,
                    $requests['types'],
                    $contractEmitter->operationErrorResponses(),
                    $parameterTypes,
                    $contract->models,
                    $this->apiGroups,
                ),
            ))->emit($contract),
        );
        ksort($files, SORT_STRING);
        return $files;
    }
}
