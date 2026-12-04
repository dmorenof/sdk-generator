<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Generation;

use SDKGenerator\Generator\Contract\ApiContract;
use SDKGenerator\Generator\Contract\ModelDefinition;
use SDKGenerator\Generator\Contract\OperationDefinition;
use SDKGenerator\Generator\Contract\SchemaDefinition;
use SDKGenerator\Generator\Contract\SchemaKind;
use InvalidArgumentException;

/**
 * Deterministic source emitter for the explicitly supported canonical IR subset.
 *
 * Output is a path => UTF-8 source map, independent of input API dialect
 * and of the filesystem. Endpoint interfaces describe typed signatures;
 * executable HTTP transport and JSON hydration are a separate milestone.
 */
final class PhpContractEmitter
{
    /** Namespace of the shared runtime that generated SDKs build on. */
    public const RUNTIME_NAMESPACE = 'SDKGenerator\\Runtime';
    public const RUNTIME_CONSTRAINT = '^2.0.0';
    private ?PhpModelNameResolver $modelNames = null;
    /** @var array<string, ModelDefinition> */
    private array $modelDefinitions = [];
    /** @var array<string, string> Child schema name => parent schema name. */
    private array $modelParents = [];
    /** @var array<string, true> Models whose allOf narrowed a list of the parent: they stand alone, with no PHP parent. */
    private array $flattened = [];
    /** @var array<string, array{type:?string,nullable:bool,schemaNullable:bool,noContentAllowed:bool,rules?:array<string,mixed>,byStatus?:array<int|string,array{type:?string,schemaNullable:bool,rules?:array<string,mixed>}>}> */
    private array $operationSuccessTypes = [];
    /** @var array<string, array<string, ?string>> */
    private array $operationErrorTypes = [];
    /** @var array<string,array<int|string,array{type:?string,schemaNullable:bool,rules?:array<string,mixed>,mediaType?:string}>> */
    private array $operationErrorResponses = [];
    /** @var array<string,int> "status|shape" => how many operations declare exactly that inline error body. */
    private array $errorShapeUses = [];
    /** @var array<string,string> "status|shape" => the one class every operation with that body uses. */
    private array $sharedErrorTypes = [];
    /** @var array<string,array<string,int>> Status => "status|shape" => its number among the shared shapes of that status. */
    private array $sharedErrorVariants = [];
    /** @var array<string,string> Operation ID => fully-qualified request body DTO. */
    private array $operationBodyTypes = [];
    /** @var array<string,array<string,array<array-key,string>>> Operation ID / location / wire name => object type. */
    private array $operationParameterTypes = [];
    /** @var array<string,array<string,array<string,string>>> Operation ID / location / wire name => enum type of a scalar parameter. */
    private array $operationParameterEnums = [];
    /** @var array<string, list<string>> Class name of a union => the unions (by full name) that used it for naming their branches, in order. */
    private array $branchHintOwners = [];
    /** Whether the contract was read in repair mode (what cannot be honored, a discriminator, is left out instead of refused) and what the emitter left out or chose then. */
    private \SDKGenerator\Generator\Parsing\RepairPolicy $policy;

    /**
     * What the last emission repaired (only for a contract read in repair mode): each thing it could not honor and what it did.
     *
     * @return list<array{where: string, message: string}>
     */
    /** @return list<array{where: string, message: string}> */
    public function unionWarnings(): array
    {
        return $this->unionWarnings;
    }

    public function repairs(): array
    {
        return [...$this->policy->notes(), ...array_map(
            static fn (string $name, array $d): array => ['where' => $name, 'message' => "Another schema has the same class name but for case: this one is called {$d['to']}."],
            array_keys($this->modelNames->disambiguated()), $this->modelNames->disambiguated(),
        )];
    }
    /** @var array<string, string> Route, location, parameter, backing type and values of an enum parameter => its type, so an identical one is shared. */
    private array $routeParameterEnums = [];
    /** @var array<string, string> Collection item type and rules => generated FQCN. */
    private array $collectionTypes = [];
    /** @var array<int,true> Body schema identities requiring native multipart file lists. */
    private array $multipartSchemas = [];
    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/D';
    private const PHP_KEYWORDS = [
        'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch',
        'class', 'clone', 'const', 'continue', 'declare', 'default', 'die',
        'do', 'echo', 'else', 'elseif', 'empty', 'enddeclare', 'endfor',
        'endforeach', 'endif', 'endswitch', 'endwhile', 'enum', 'eval',
        'exit', 'extends', 'final', 'finally', 'fn', 'for', 'foreach',
        'function', 'global', 'goto', 'if', 'implements', 'include',
        'include_once', 'instanceof', 'insteadof', 'interface', 'isset',
        'list', 'match', 'namespace', 'new', 'or', 'print', 'private',
        'protected', 'public', 'readonly', 'require', 'require_once',
        'return', 'static', 'switch', 'throw', 'trait', 'try', 'unset',
        'use', 'var', 'while', 'xor', 'yield', 'true', 'false', 'null',
        'int', 'float', 'string', 'bool', 'void', 'object', 'mixed',
        'never', 'self', 'parent',
    ];

    private ?ApiContract $emittedContract = null;

    /** The contract the last emission generated, after unions of one shape became models (see withSameShapeUnionsAsModels()). */
    public function emittedContract(): ?ApiContract
    {
        return $this->emittedContract;
    }

    /** @var list<array{where: string, message: string}> Unions whose branches no mark tells apart, and what was done about them. */
    private array $unionWarnings = [];

    /**
     * @param bool $unionSchemas Also embed every branch schema (and the schemas it reaches) in each anyOf/oneOf wrapper, so a value is
     *                           checked against the whole schema of its branch. Off by default: a branch is recognized by its marks.
     */
    public function __construct(
        private readonly string $namespace = 'Generated\\Sdk',
        private readonly string $packageName = 'example/generated-sdk',
        private readonly bool $unionSchemas = false,
    ) {
        $this->policy = new \SDKGenerator\Generator\Parsing\RepairPolicy(false);
        foreach (explode('\\', $this->namespace) as $component) {
            $this->checkName($component, 'namespace segment');
        }
        if (preg_match('/^[a-z0-9][a-z0-9_.-]*\/[a-z0-9][a-z0-9_.-]*$/D', $packageName) !== 1) {
            throw new InvalidArgumentException("Invalid Composer package name: $packageName");
        }
    }

    /** @return array<string, string> Stable generated relative paths => UTF-8 contents. */
    public function emit(ApiContract $contract): array
    {
        $files = [];
        $this->policy = new \SDKGenerator\Generator\Parsing\RepairPolicy(($contract->annotations['x-sdk-repair'] ?? false) === true);
        $contract = $this->withSameShapeUnionsAsModels($contract);
        $this->emittedContract = $contract;
        $roles = self::modelRolesFor($contract);
        $this->modelNames = new PhpModelNameResolver($this->namespace, $contract->models, $roles, $this->policy->enabled());
        $this->modelDefinitions = [];
        $this->operationSuccessTypes = [];
        $this->operationErrorTypes = [];
        $this->operationErrorResponses = [];
        $this->errorShapeUses = [];
        $this->sharedErrorTypes = [];
        $this->sharedErrorVariants = [];
        $this->branchHintOwners = [];
        $this->operationBodyTypes = [];
        $this->operationParameterTypes = [];
        $this->operationParameterEnums = [];
        $this->routeParameterEnums = [];
        $this->collectionTypes = [];
        foreach ($contract->models as $model) {
            $this->modelDefinitions[$model->name] = $model;
        }
        $this->countErrorShapes($contract);
        $this->multipartSchemas = [];
        foreach ($contract->operations as $operation) {
            if ($operation->requestBody?->mediaType !== \SDKGenerator\Generator\Parsing\FormSupport::MULTIPART) {
                continue;
            }
            $bodySchema = $operation->requestBody->schema;
            if ($bodySchema->kind === SchemaKind::Reference) {
                $bodySchema = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($bodySchema, $contract->models);
            }
            $this->multipartSchemas[spl_object_id($bodySchema)] = true;
        }
        $this->modelParents = [];
        foreach ($contract->models as $model) {
            $parent = $this->inheritanceParent($model->schema, $model->name);
            if ($parent !== null) {
                $this->modelParents[$model->name] = $parent;
            }
        }
        $names = [];
        foreach ($contract->models as $model) {
            if ($model->schema->kind === SchemaKind::Reference) { continue; }
            $key = strtolower($model->name);
            if (isset($names[$key]) && !$this->policy->enabled()) {
                throw new InvalidArgumentException("Duplicate PHP model name: $model->name");
            }
            $names[$key] = true;
            $resolvedModel = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($model->schema, $contract->models);
            if ($resolvedModel->enumValues === [] && (in_array($resolvedModel->kind, [SchemaKind::String, SchemaKind::Integer, SchemaKind::Number, SchemaKind::Boolean, SchemaKind::Null, SchemaKind::Mixed, SchemaKind::Array], true)
                || ($resolvedModel->kind === SchemaKind::AnyOf && array_key_exists('schema', $resolvedModel->validation)))) { continue; }
            if ($model->schema->kind === SchemaKind::AnyOf || $model->schema->kind === SchemaKind::OneOf) {
                $path = $this->modelNames->path($model->name);
                $files[$path] = $this->renderCompositionClass(
                    $this->modelNames->fqcn($model->name),
                    $model->schema,
                    $files,
                );
                continue;
            }
            if ($model->schema->enumValues !== []) {
                $fqcn = $this->modelNames->fqcn($model->name);
                $class = substr($fqcn, strrpos($fqcn, '\\') + 1);
                $namespace = substr($fqcn, 1, strrpos($fqcn, '\\') - 1);
                $path = $this->modelNames->path($model->name);
                $files[$path] = $this->renderEnum($class, $model->schema, $namespace);
                continue;
            }
            if ($model->schema->kind === SchemaKind::AllOf) {
                $model = new ModelDefinition($model->name, $this->expandAllOf($model->schema, $model->name));
            }
            if ($model->schema->kind !== SchemaKind::Object) {
                throw new InvalidArgumentException("Unsupported non-object model: $model->name");
            }
            $path = $this->modelNames->path($model->name);
            if (isset($files[$path])) {
                throw new InvalidArgumentException("Generated class path collides with another generated class: $path");
            }
            if ($model->schema->properties === [] && $this->hasOpenAdditionalProperties($model->schema)) {
                $files[$path] = $this->renderMapClass(
                    $this->modelNames->fqcn($model->name),
                    $model->schema->additionalProperties,
                    $files,
                    $model->name,
                    rules: $model->schema->validation,
                );
            } else {
                $files[$path] = $this->renderModel($model, $files, $roles[$model->name] ?? 'DTO');
            }
        }

        $files['src/Api/Operations.php'] = $this->renderOperations($contract, $files);
        $files = array_replace($files,
            (new PhpOperationRequestEmitter($this->namespace, $this->modelNames, $this->operationBodyTypes, new ParameterTypes($this->operationParameterTypes, $this->operationParameterEnums)))->emit($contract));
        $files['src/Api/OperationCatalog.php'] = $this->renderCatalog($contract);
        $manifest = [
            'name' => $this->packageName,
            'description' => 'Contract-generated PHP SDK built on the shared sdk-generator/sdk-runtime.',
            'type' => 'library',
            'require' => ['sdk-generator/sdk-runtime' => self::RUNTIME_CONSTRAINT, 'php' => '^8.4'],
            'autoload' => ['psr-4' => [$this->namespace . '\\' => 'src/']],
        ];
        $files['composer.json'] = json_encode(
            $manifest,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ) . "\n";

        ksort($files, SORT_STRING);
        return $files;
    }

    /** @return array<string, array{type:?string,nullable:bool,schemaNullable:bool,noContentAllowed:bool,rules?:array<string,mixed>,byStatus?:array<int|string,array{type:?string,schemaNullable:bool,rules?:array<string,mixed>}>}> */
    public function operationSuccessTypes(): array
    {
        return $this->operationSuccessTypes;
    }

    /** @return array<string, array<string, ?string>> */
    public function operationErrorTypes(): array
    {
        return $this->operationErrorTypes;
    }

    /** @return array<string,array<int|string,array{type:?string,schemaNullable:bool,rules?:array<string,mixed>,mediaType?:string}>> */
    public function operationErrorResponses(): array { return $this->operationErrorResponses; }

    /** @return array<string,string> */
    public function operationBodyTypes(): array
    {
        return $this->operationBodyTypes;
    }

    /** @return array<string,array<string,array<array-key,string>>> */
    public function operationParameterTypes(): array
    {
        return $this->operationParameterTypes;
    }

    /** @return array<string,array<string,array<string,string>>> Enum class of each path, query, header and cookie parameter whose schema is an enum. */
    public function operationParameterEnums(): array
    {
        return $this->operationParameterEnums;
    }


    /**
     * Schema identities must remain reusable independent of input/output
     * position. Request and response modes belong to the runtime operation.
     *
     * @return array<string, 'DTO'>
     */
    public static function modelRolesFor(ApiContract $contract): array
    {
        $roles = [];
        foreach ($contract->models as $model) {
            $roles[$model->name] = 'DTO';
        }
        return $roles;
    }

    /** @param array<string,string> $files */
    private function renderModel(ModelDefinition $model, array &$files, string $baseClass): string
    {
        return $this->renderObjectModel(
            $this->modelNames->fqcn($model->name),
            $model->schema,
            $files,
            $baseClass,
            $model->name,
            $this->modelParents[$model->name] ?? null,
            in_array($model->name, $this->modelParents, true),
        );
    }

    /** @param array<string,string> $files */
    private function renderObjectModel(
        string $fqcn,
        SchemaDefinition $schema,
        array &$files,
        string $baseClass = 'DTO',
        string $hint = '',
        ?string $parent = null,
        bool $extensible = false,
    ): string {
        $inherited = [];
        if ($parent !== null) {
            foreach ($this->expandAllOf($this->modelDefinitions[$parent]->schema, $parent)->properties as $property) {
                $inherited[$property->wireName] = true;
            }
        }
        $fields = [];
        /** @var list<string> One `match` arm per property whose JSON value is converted inline (see assignMember()). */
        $memberArms = [];
        $validation = [];
        $readOnly = [];
        $writeOnly = [];
        $propertyMap = [];
        $wirePropertyMap = [];
        $seen = [];
        foreach ($schema->properties as $property) {
            $propertyName = $this->propertyName($property->wireName);
            $key = strtolower($propertyName);
            if (isset($seen[$key])) {
                throw new InvalidArgumentException("Duplicate PHP property in $fqcn: $property->wireName");
            }
            $seen[$key] = true;
            if ($propertyName !== $property->wireName) {
                $propertyMap[$property->wireName] = $propertyName;
                $wirePropertyMap[$propertyName] = $property->wireName;
            }
            $addedField = null;
            $originalSchema = $this->effectiveSchema($property->schema);
            $nullableBranch = self::nullableCompositionBranch($originalSchema);
            $propertySchema = $nullableBranch ?? $originalSchema;
            $fileList = $propertySchema->kind === SchemaKind::Array
                && \SDKGenerator\Generator\Parsing\FormSupport::fileItem($propertySchema, array_values($this->modelDefinitions)) !== null
                && (isset($this->multipartSchemas[spl_object_id($schema)]) || $this->inheritsMultipartFileList($parent, $property->wireName));
            if (!isset($inherited[$property->wireName])) {
                $type = $fileList ? 'array' : $this->typeFor(
                    $propertySchema,
                    $hint . '.' . ucfirst($propertyName),
                    $files,
                    $baseClass,
                );
                $nullable = $property->schema->nullable || $nullableBranch !== null || $propertySchema->nullable;
                if ($type === 'string' && $propertySchema->format === 'binary') {
                    $type .= '|\\Psr\\Http\\Message\\UploadedFileInterface' . ($nullable ? '|null' : '');
                } elseif ($nullable) {
                    $type = PhpParameterTypeResolver::nullableType($type, true);
                }
                // Deliberately uninitialized when absent, including optional fields.
                // The runtime reads only initialized properties, which keeps absent distinct from null.
                $docTags = [];
                if (!$fileList && PhpDoc::hasArray($type)) { $docTags[] = '@var ' . PhpDoc::type($type); }
                if ($fileList) { $docTags[] = '@var list<string|\\Psr\\Http\\Message\\UploadedFileInterface>' . ($nullable ? '|null' : ''); }
                $fields[] = PhpDoc::render(['description' => $property->schema->description ?? $propertySchema->description, 'format' => $propertySchema->format] + $property->schema->annotations, $docTags)
                    . '    public ' . $type . ' $' . $propertyName . ';';
                // A native array cannot be edited in place once its property has a hook (`$model->list[] = x` is an Error), so lists are checked when built and by typed collections, not by a hook.
                if (!$fileList && !PhpDoc::hasArray($type)) {
                    $addedField = array_key_last($fields);
                }
                if (!$fileList) {
                    $arm = $this->inlineMemberArm($property->wireName, $propertyName, $type, $propertySchema);
                    if ($arm !== null) {
                        $memberArms[] = $arm;
                    }
                }
            }
            $propertyValidation = $originalSchema->validation;
            if ($fileList) {
                $propertyValidation['items'] = ['type' => 'binary', 'rules' => []];
            }
            if ($nullableBranch !== null) {
                $propertyValidation += $nullableBranch->validation;
                if ($nullableBranch->pattern !== null) {
                    $propertyValidation['pattern'] = $nullableBranch->pattern;
                }
            }
            if ($propertyValidation !== []) {
                $validation[$propertyName] = $propertyValidation;
            }
            if ($property->schema->pattern !== null) {
                $validation[$propertyName]['pattern'] = $property->schema->pattern;
            }
            if ($addedField !== null && isset($validation[$propertyName])) {
                // The property checks its own rules when a value is assigned or hydrated, so nothing has to walk the model later.
                $fields[$addedField] = preg_replace('/;\z/', " {\n        set {\n            \$this->assigning('$propertyName', \$value);\n            \$this->$propertyName = \$value;\n        }\n    }", $fields[$addedField]);
            }
            if ($property->schema->readOnly) {
                $readOnly[] = $propertyName;
            }
            if ($property->schema->writeOnly) {
                $writeOnly[] = $propertyName;
            }
        }

        $required = [];
        foreach ($schema->properties as $property) {
            if ($property->required) {
                $required[] = $this->propertyName($property->wireName);
            }
        }
        $additionalPropertiesType = null;
        $additionalPropertiesNullable = false;
        $additionalPropertiesValidation = [];
        if ($schema->additionalProperties === true
            || ($schema->additionalProperties === null && $this->discriminatedModel($hint))) {
            $additionalPropertiesType = 'mixed';
        } elseif ($schema->additionalProperties instanceof SchemaDefinition) {
            $additionalSchema = $schema->additionalProperties;
            $additionalPropertiesType = $this->typeFor(
                $additionalSchema,
                $hint . 'AdditionalProperty',
                $files,
                $baseClass,
            );
            $additionalPropertiesNullable = $additionalSchema->nullable;
            $additionalPropertiesValidation = $additionalSchema->validation;
            if ($additionalSchema->pattern !== null) {
                $additionalPropertiesValidation['pattern'] = $additionalSchema->pattern;
            }
        }
        $class = substr($fqcn, strrpos($fqcn, '\\') + 1);
        $namespace = substr($fqcn, 1, strrpos($fqcn, '\\') - 1);
        $extends = $parent !== null ? $this->modelNames->fqcn($parent) : '\\' . self::RUNTIME_NAMESPACE . '\\DTO';
        $source = $this->header($namespace)
            . PhpDoc::render(['title' => $schema->title, 'description' => $schema->description] + $schema->annotations, indent: '')
            . ($extensible ? 'class ' : 'final class ') . $class . ' extends ' . $extends . "\n{\n"
            // The runtime reads REQUIRED_FIELDS from the model when it declares them; an empty list is the default.
            // A subclass keeps its own, because an empty one overrides what its parent requires.
            . ($required === [] && $parent === null ? '' : "    public const array REQUIRED_FIELDS = " . PhpLiteral::export($required) . ";\n\n");
        $mapping = $schema->discriminator !== null ? $this->discriminatorOrNull($schema, $hint) : null;
        if ($mapping !== null && $schema->discriminator !== null) {
            $source .="    public const string DISCRIMINATOR_BASE = self::class;\n"
                . "    public const string DISCRIMINATOR_PROPERTY = " . PhpLiteral::export($schema->discriminator->propertyName) . ";\n"
                . "    public const array DISCRIMINATOR_MAPPING = " . PhpLiteral::export($mapping) . ";\n\n";
        }
        if ($propertyMap !== []) {
            $source .= "    protected const array PROPERTY_MAP = " . PhpLiteral::export($propertyMap) . ";\n"
                . "    protected const array WIRE_PROPERTY_MAP = " . PhpLiteral::export($wirePropertyMap) . ";\n\n";
        }
        if ($schema->validation !== []) {
            $source .= "    protected const array MODEL_VALIDATION = " . PhpLiteral::export($schema->validation) . ";\n\n";
        }
        if ($validation !== []) {
            $source .= "    protected const array VALIDATION = " . PhpLiteral::export($validation) . ";\n\n";
        }
        if ($readOnly !== []) {
            $source .= "    protected const array READ_ONLY_FIELDS = " . PhpLiteral::export($readOnly) . ";\n\n";
        }
        if ($writeOnly !== []) {
            $source .= "    protected const array WRITE_ONLY_FIELDS = " . PhpLiteral::export($writeOnly) . ";\n\n";
        }
        if ($additionalPropertiesType !== null) {
            $source .= "    protected const string ADDITIONAL_PROPERTIES_TYPE = "
                . PhpLiteral::export($additionalPropertiesType) . ";\n"
                . "    protected const bool ADDITIONAL_PROPERTIES_NULLABLE = "
                . PhpLiteral::export($additionalPropertiesNullable) . ";\n";
            if ($additionalPropertiesValidation !== []) {
                $source .= "    protected const array ADDITIONAL_PROPERTIES_VALIDATION = "
                    . PhpLiteral::export($additionalPropertiesValidation) . ";\n";
            }
            $source .= "\n";
        }
        if ($fields !== []) {
            $source .= implode("\n", $fields) . "\n\n";
        }
        if ($memberArms !== []) {
            $source .= "    protected function assignMember(string \$name, mixed \$value): void\n    {\n        match (\$name) {\n"
                . implode("\n", $memberArms)
                . "\n            default => parent::assignMember(\$name, \$value),\n        };\n    }\n";
        }
        $source .= "}\n";
        return $source;
    }

    /**
     * The `match` arm that sets a property from its JSON member without the general dispatch, for a property whose
     * JSON value is already what the declared type needs: a scalar, an enum case or a plain nested model. Any other
     * value takes the general path, so what is accepted, converted or refused does not change.
     */
    private function inlineMemberArm(string $wireName, string $propertyName, string $type, SchemaDefinition $schema): ?string
    {
        $nullable = str_starts_with($type, '?');
        $name = ltrim($type, '?');
        if (in_array($name, ['string', 'int', 'float', 'bool'], true)) {
            $accepted = 'is_' . $name . '($value)';
            $converted = '$value';
        } elseif (($backing = $this->enumBacking($schema)) !== null) {
            $accepted = 'is_' . $backing . '($value)';
            $converted = $name . '::from($value)';
        } elseif (($itemTest = $this->scalarItemTest($schema)) !== null && $name !== 'array') {
            // A list whose items are all of the declared scalar type is wrapped as it is.
            $accepted = 'is_array($value) && array_is_list($value) && array_all($value, static fn (mixed $item): bool => ' . $itemTest . ')';
            $converted = 'new ' . $name . '($value)';
        } elseif (($itemClass = $this->plainModelItemClass($schema)) !== null && $name !== 'array') {
            // A list of plain models: every item is an object, and a model is built from each.
            $accepted = 'is_array($value) && array_is_list($value) && array_all($value, static fn (mixed $item): bool => $item instanceof \\stdClass)';
            $converted = 'new ' . $name . '(\\SDKGenerator\\Runtime\\Hydrator::models($value, ' . $itemClass . '::class))';
        } elseif ($this->isPlainModel($schema)) {
            $accepted = '$value instanceof \\stdClass';
            $converted = 'new ' . $name . '($value)';
        } else {
            return null;
        }
        if ($nullable) {
            $accepted = '$value === null || ' . (str_contains($accepted, ' && ') ? '(' . $accepted . ')' : $accepted);
            $converted = $converted === '$value' ? '$value' : '$value === null ? null : ' . $converted;
        }
        // A value that is not what the property needs is left to the general path, which converts it or refuses it.
        return '            ' . PhpLiteral::export($wireName) . ' => ' . $accepted . ' ? $this->' . $propertyName . ' = ' . $converted
            . ' : parent::assignMember($name, $value),';
    }

    /** The test that an item of a list of plain scalars passes (`is_string($item)`), or null when the items are anything else. */
    private function scalarItemTest(SchemaDefinition $schema): ?string
    {
        $array = $this->effectiveSchema($schema);
        if ($array->kind !== SchemaKind::Array || $array->items === null) {
            return null;
        }
        $items = $this->effectiveSchema($array->items);
        if ($items->nullable || $items->enumValues !== [] || ($items->kind === SchemaKind::String && $items->format === 'binary')) {
            return null;
        }
        return match ($items->kind) {
            SchemaKind::String => 'is_string($item)',
            SchemaKind::Integer => 'is_int($item)',
            SchemaKind::Number => 'is_float($item)',
            SchemaKind::Boolean => 'is_bool($item)',
            default => null,
        };
    }

    /** The class of the items of a list of plain models (see isPlainModel()), or null for any other list. */
    private function plainModelItemClass(SchemaDefinition $schema): ?string
    {
        $array = $this->effectiveSchema($schema);
        if ($array->kind !== SchemaKind::Array || $array->items === null || $array->items->nullable) {
            return null;
        }
        $items = $this->effectiveSchema($array->items);
        return $this->isPlainModel($items) ? $this->reference($items) : null;
    }

    /** `string` or `int` when the schema is a backed enum, else null. */
    private function enumBacking(SchemaDefinition $schema): ?string
    {
        $resolved = $schema->kind === SchemaKind::Reference
            ? \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($schema, array_values($this->modelDefinitions))
            : $schema;
        if ($resolved->enumValues === []) {
            return null;
        }
        return match ($resolved->kind) {
            SchemaKind::String => 'string',
            SchemaKind::Integer => 'int',
            default => null,
        };
    }

    /** A named object model with its own properties and no discriminator or composition: it hydrates with `new`. */
    private function isPlainModel(SchemaDefinition $schema): bool
    {
        if ($schema->kind !== SchemaKind::Reference) {
            return false;
        }
        $resolved = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($schema, array_values($this->modelDefinitions));
        return $resolved->kind === SchemaKind::Object
            && $resolved->discriminator === null
            && $resolved->enumValues === []
            && $resolved->properties !== []
            && $resolved->branches === [];
    }

    private function inheritsMultipartFileList(?string $parent, string $wireName): bool
    {
        $seen = [];
        while ($parent !== null && !isset($seen[$parent])) {
            $seen[$parent] = true;
            $schema = $this->modelDefinitions[$parent]->schema;
            if (isset($this->multipartSchemas[spl_object_id($schema)])) {
                foreach ($schema->properties as $property) {
                    if ($property->wireName === $wireName && $property->schema->kind === SchemaKind::Array
                        && \SDKGenerator\Generator\Parsing\FormSupport::fileItem($property->schema, array_values($this->modelDefinitions)) !== null) {
                        return true;
                    }
                }
            }
            $parent = $this->modelParents[$parent] ?? null;
        }
        return false;
    }

    private function effectiveSchema(SchemaDefinition $schema): SchemaDefinition
    {
        if ($schema->kind !== SchemaKind::Reference) { return $schema; }
        $resolved = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($schema, array_values($this->modelDefinitions));
        if ($resolved->enumValues === [] && (in_array($resolved->kind, [SchemaKind::String, SchemaKind::Integer, SchemaKind::Number, SchemaKind::Boolean, SchemaKind::Null, SchemaKind::Mixed, SchemaKind::Array], true)
            || ($resolved->kind === SchemaKind::AnyOf && array_key_exists('schema', $resolved->validation)))) { return $resolved; }
        return $schema;
    }

    /** @param array<string,string> $files */
    private function typeFor(
        SchemaDefinition $schema,
        string $hint,
        array &$files,
        string $baseClass = 'DTO',
    ): string
    {
        $schema = $this->effectiveSchema($schema);
        if ($schema->enumValues !== []) {
            if (!in_array($schema->kind, [SchemaKind::String, SchemaKind::Integer], true)) {
                throw new InvalidArgumentException("Only string/integer backed enums are supported at $hint");
            }
            $entry = $this->modelNames->derived($hint, 'Enums');
            $this->addFile($files, $entry['path'], $this->renderEnum($entry['class'], $schema, ltrim($entry['namespace'], '\\')));
            return $entry['type'];
        }
        return match ($schema->kind) {
            SchemaKind::String => 'string',
            SchemaKind::Integer => 'int',
            SchemaKind::Number => 'float',
            SchemaKind::Boolean => 'bool',
            SchemaKind::Mixed => 'mixed',
            SchemaKind::Null => 'null',
            SchemaKind::Reference => $this->reference($schema),
            SchemaKind::Array => $this->collectionType($schema, $hint, $files, $baseClass),
            SchemaKind::AnyOf, SchemaKind::OneOf => $this->compositionType($schema, $hint, $files, $baseClass),
            SchemaKind::AllOf => $this->inlineAllOfType($schema, $hint, $files, $baseClass),
            SchemaKind::Object => $this->inlineObjectType($schema, $hint, $files, $baseClass),
            default => throw new InvalidArgumentException("Unsupported inline/object schema at $hint"),
        };
    }

    private static function nullableCompositionBranch(SchemaDefinition $schema): ?SchemaDefinition
    {
        if (!in_array($schema->kind, [SchemaKind::AnyOf, SchemaKind::OneOf], true)
            || count($schema->branches) !== 2) {
            return null;
        }
        $nonNull = array_values(array_filter(
            $schema->branches,
            static fn (SchemaDefinition $branch): bool => $branch->kind !== SchemaKind::Null,
        ));
        if (count($nonNull) !== 1) {
            return null;
        }
        return $nonNull[0];
    }

    private static function categoryForBaseClass(string $baseClass): string
    {
        // Inline operation envelopes have their own identity. Reusable named
        // schemas always remain in DTOs irrespective of request/response usage.
        return match ($baseClass) {
            'Request' => 'Requests',
            'Response' => 'Responses',
            default => 'DTOs',
        };
    }

    private static function nameCategoryForBaseClass(string $baseClass): string
    {
        return match ($baseClass) {
            'Request' => 'Requests',
            'Response' => 'Responses',
            default => 'DTOs',
        };
    }

    /** @param array<string,string> $files */
    private function inlineObjectType(
        SchemaDefinition $schema,
        string $hint,
        array &$files,
        string $baseClass = 'DTO',
        ?string $className = null,
    ): string
    {
        if ($schema->properties === [] && $this->hasOpenAdditionalProperties($schema)) {
            return $this->inlineMapType($schema->additionalProperties, $hint, $files, $baseClass, $schema->validation);
        }
        if ($className === null && str_starts_with($hint, 'Errors.')) {
            $segments = explode('.', $hint);
            $className = end($segments) . 'Response';
        }
        $entry = $this->modelNames->derived(
            $hint,
            self::categoryForBaseClass($baseClass),
            $className,
            self::nameCategoryForBaseClass($baseClass),
        );
        $this->addFile(
            $files,
            $entry['path'],
            $this->renderObjectModel($entry['type'], $schema, $files, $baseClass, $hint),
        );
        return $entry['type'];
    }

    /** @param array<string,string> $files */
    private function inlineMapType(
        bool|SchemaDefinition $valueSchema,
        string $hint,
        array &$files,
        string $baseClass = 'DTO',
        array $rules = [],
    ): string
    {
        $entry = $this->modelNames->derived($hint . 'Map', self::categoryForBaseClass($baseClass), null, self::nameCategoryForBaseClass($baseClass));
        $this->addFile(
            $files,
            $entry['path'],
            $this->renderMapClass($entry['type'], $valueSchema, $files, $hint, $baseClass, $rules),
        );
        return $entry['type'];
    }

    /** @param array<string,string> $files */
    private function renderMapClass(
        string $fqcn,
        bool|SchemaDefinition $valueSchema,
        array &$files,
        string $hint,
        string $baseClass = 'DTO',
        array $rules = [],
    ): string {
        $valueType = 'mixed';
        $nullable = false;
        $validation = [];
        if ($valueSchema instanceof SchemaDefinition) {
            $valueSchema = $this->effectiveSchema($valueSchema);
            $valueType = $this->typeFor($valueSchema, $hint . 'Value', $files, $baseClass);
            $nullable = $valueSchema->nullable;
            $validation = $valueSchema->validation;
            if ($valueSchema->pattern !== null) {
                $validation['pattern'] = $valueSchema->pattern;
            }
        }
        $class = substr($fqcn, strrpos($fqcn, '\\') + 1);
        $namespace = substr($fqcn, 1, strrpos($fqcn, '\\') - 1);
        $source = $this->header($namespace)
            . self::extendsDoc('Map', $valueType, $nullable)
            . "final class $class extends \\" . self::RUNTIME_NAMESPACE . "\\Map\n{\n"
            . "    protected const string VALUE_TYPE = " . PhpLiteral::export($valueType) . ";\n"
            . "    protected const bool VALUE_NULLABLE = " . PhpLiteral::export($nullable) . ";\n";
        if ($validation !== []) {
            $source .= "    protected const array VALUE_VALIDATION = " . PhpLiteral::export($validation) . ";\n";
        }
        if ($rules !== []) {
            $source .= "    protected const array MAP_VALIDATION = " . PhpLiteral::export($rules) . ";\n";
        }
        return $source . "}\n";
    }

    private function hasOpenAdditionalProperties(SchemaDefinition $schema): bool
    {
        return $schema->additionalProperties === true
            || $schema->additionalProperties instanceof SchemaDefinition;
    }

    /** @param array<string,string> $files */
    private function inlineAllOfType(
        SchemaDefinition $schema,
        string $hint,
        array &$files,
        string $baseClass = 'DTO',
    ): string
    {
        $expanded = $this->expandAllOf($schema, $hint);
        return $this->inlineObjectType(
            $expanded,
            PhpModelNameResolver::prefixLastSegment($hint, 'AllOf'),
            $files,
            $baseClass,
        );
    }

    /** @param array<string,string> $files */
    private function compositionType(
        SchemaDefinition $schema,
        string $hint,
        array &$files,
        string $baseClass = 'DTO',
    ): string
    {
        if (array_key_exists('schema', $schema->validation)) {
            $types = [];
            foreach ($schema->branches as $branch) {
                $types[] = match ($branch->kind) { SchemaKind::String => 'string', SchemaKind::Integer => 'int', SchemaKind::Number => 'float', SchemaKind::Boolean => 'bool', SchemaKind::Null => 'null', SchemaKind::Object => '\\stdClass', SchemaKind::Array => 'array', default => throw new InvalidArgumentException('Unsupported native type union.') };
            }
            return implode('|', array_unique($types));
        }
        // A union of finite enums with the same backing type is itself a finite
        // enum. Keep anyOf wrappers only when they add actual model semantics.
        if ($schema->kind === SchemaKind::AnyOf) {
            $kind = null;
            $values = [];
            foreach ($schema->branches as $branch) {
                if ($branch->kind === SchemaKind::Reference) {
                    $branch = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($branch, array_values($this->modelDefinitions));
                }
                if ($branch->enumValues === [] || $branch->nullable
                    || $branch->validation !== [] || $branch->pattern !== null
                    || !in_array($branch->kind, [SchemaKind::String, SchemaKind::Integer], true)
                    || ($kind !== null && $kind !== $branch->kind)) {
                    $values = [];
                    break;
                }
                $kind = $branch->kind;
                foreach ($branch->enumValues as $value) {
                    if (!in_array($value, $values, true)) {
                        $values[] = $value;
                    }
                }
            }
            if ($values !== []) {
                return $this->typeFor(new SchemaDefinition($kind, enumValues: $values), $hint, $files, $baseClass);
            }
        }
        // Branches that are the same object under several names (Infobip's 23 `*SubscriptionRequest`, nothing but the name
        // differs) are one shape: no value could ever tell them apart, so the union is that object, named after the union.
        $shape = $this->sameShape($schema);
        if ($shape !== null && $this->singleModel($schema)) {
            // Two names for one model (an alias): the union is that model.
            return $this->typeFor($schema->branches[0], $hint, $files, $baseClass);
        }
        if ($shape !== null) {
            $this->unionWarnings[] = ['where' => $hint, 'message' => 'Its ' . count($schema->branches) . ' branches are the same object under different names: it is generated as one model.'];
            return $this->typeFor($shape, $hint, $files, $baseClass);
        }
        $prefix = $schema->kind === SchemaKind::AnyOf ? 'AnyOf' : 'OneOf';
        $name = PhpModelNameResolver::prefixLastSegment($hint, $prefix);
        $entry = $this->modelNames->derived($name, self::categoryForBaseClass($baseClass), null, self::nameCategoryForBaseClass($baseClass));
        $this->addFile(
            $files,
            $entry['path'],
            $this->renderCompositionClass($entry['type'], $schema, $files, $baseClass),
        );
        return $entry['type'];
    }

    /** @param array<string,string> $files */
    private function renderCompositionClass(
        string $fqcn,
        SchemaDefinition $schema,
        array &$files,
        string $baseClass = 'DTO',
    ): string {
        if (!in_array($schema->kind, [SchemaKind::AnyOf, SchemaKind::OneOf], true) || $schema->branches === []) {
            throw new InvalidArgumentException('Expected a nonempty anyOf/oneOf schema.');
        }
        $class = substr($fqcn, strrpos($fqcn, '\\') + 1);
        $namespace = substr($fqcn, 1, strrpos($fqcn, '\\') - 1);
        // Two unions of the same class name in different namespaces (the second is placed apart when the first owns the name) would
        // give their branches the same hint, and with it the same class: each later union takes a number after its class name.
        $owners = $this->branchHintOwners[$class] ?? [];
        $position = array_search($fqcn, $owners, true);
        if ($position === false) {
            $owners[] = $fqcn;
            $this->branchHintOwners[$class] = $owners;
            $position = count($owners) - 1;
        }
        $stem = $position === 0 ? $class : $class . ($position + 1);
        $types = [];
        foreach ($schema->branches as $index => $branch) {
            $type = $branch->kind === SchemaKind::Null
                ? 'null'
                : $this->typeFor($branch, $stem . 'Variant' . ($index + 1), $files, $baseClass);
            $types[] = str_starts_with($type, '\\')
                ? $type . '::class'
                : var_export($type, true);
        }
        $core = $schema->kind === SchemaKind::AnyOf ? 'AnyOf' : 'OneOf';
        // `nullable: true` beside the anyOf (OpenAPI 3.0) is one more branch: null.
        $nullBranch = $schema->nullable && !in_array(SchemaKind::Null, array_map(static fn (SchemaDefinition $b): SchemaKind => $b->kind, $schema->branches), true);
        if ($nullBranch) {
            $types[] = "'null'";
        }
        $unionMapping = $schema->discriminator !== null ? $this->discriminatorOrNull($schema, $fqcn) : null;
        $source = $this->header($namespace)
            . "final class $class extends \\" . self::RUNTIME_NAMESPACE . "\\$core\n{\n"
            . '    protected const array TYPES = [' . implode(', ', $types) . "];\n";
        if (!$this->unionSchemas) {
            $selector = [];
            foreach ($schema->branches as $branch) {
                $selector[] = $this->branchSignature($branch);
            }
            if ($nullBranch) {
                $selector[] = ['json' => ['null']];
            }
            $fallback = $this->unionFallback($schema, $selector, $unionMapping !== null, $fqcn);
            $source .= '    protected const array SELECTOR = ' . PhpLiteral::export($selector) . ";\n";
            if ($fallback !== null) {
                $source .= '    protected const string FALLBACK = ' . $fallback . "::class;\n";
            }
            if ($unionMapping !== null && $schema->discriminator !== null) {
                $source .= "    protected const string DISCRIMINATOR_PROPERTY = " . PhpLiteral::export($schema->discriminator->propertyName) . ";\n"
                    . "    protected const array DISCRIMINATOR_MAPPING = " . PhpLiteral::export($unionMapping) . ";\n";
            }
            return $source . "}\n";
        }
        $references = [];
        $branches = [];
        foreach ($schema->branches as $branch) {
            $branches[] = $this->schemaDescriptor($branch, $references);
        }
        if ($nullBranch) {
            $branches[] = ['kind' => 'null'];
        }
        // Collect only the reachable local definitions; references stay symbolic,
        // so recursive object models do not expand infinitely.
        $definitions = [];
        while (array_diff_key($references, $definitions) !== []) {
            foreach (array_diff_key($references, $definitions) as $name => $_) {
                $definitions[$name] = $this->schemaDescriptor($this->modelDefinitions[$name]->schema, $references);
            }
        }
        ksort($definitions);
        $source .= '    protected const array BRANCH_SCHEMAS = ' . PhpLiteral::export($branches) . ";\n"
            . '    protected const array SCHEMA_DEFINITIONS = ' . PhpLiteral::export($definitions) . ";\n";
        if ($unionMapping !== null && $schema->discriminator !== null) {
            $source .= "    protected const string DISCRIMINATOR_PROPERTY = " . PhpLiteral::export($schema->discriminator->propertyName) . ";\n"
                . "    protected const array DISCRIMINATOR_MAPPING = " . PhpLiteral::export($unionMapping) . ";\n";
        }
        return $source . "}\n";
    }

    /**
     * The marks a JSON value of one union branch carries, which the runtime checks instead of walking the branch's schema: the JSON
     * types it may have, and for an object the members it must carry and those limited to a few values; for a scalar, its rules.
     * What lies deeper is checked as the branch's own type is built.
     *
     * @return array<string, mixed>
     */
    private function branchSignature(SchemaDefinition $schema, int $depth = 0): array
    {
        $nullable = $schema->nullable;
        if ($schema->kind === SchemaKind::Reference) {
            try {
                $schema = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($schema, array_values($this->modelDefinitions));
            } catch (InvalidArgumentException) {
                return [];
            }
            $nullable = $nullable || $schema->nullable;
        }
        if ($schema->kind === SchemaKind::AllOf) {
            try {
                $schema = $this->expandAllOf($schema, 'union branch');
            } catch (InvalidArgumentException) {
                return ['json' => ['object']];
            }
        }
        if (in_array($schema->kind, [SchemaKind::AnyOf, SchemaKind::OneOf], true)) {
            $json = $nullable ? ['null'] : [];
            $values = [];
            foreach ($schema->branches as $branch) {
                $inner = $depth < 16 ? $this->branchSignature($branch, $depth + 1) : [];
                if (!isset($inner['json'])) {
                    return [];
                }
                $json = [...$json, ...$inner['json']];
                $values = isset($values, $inner['rules']['enum']) && count($inner) === 2 ? [...$values, ...$inner['rules']['enum']] : null;
            }
            $json = array_values(array_unique($json));
            sort($json);
            // A union of enums of one type (`SimpleSmsEvents | FormatAwareSmsEvents`) takes the values of both.
            return count($json) === 1 && $values !== null ? ['json' => $json, 'rules' => ['enum' => array_values(array_unique($values))]] : ['json' => $json];
        }
        if ($schema->kind === SchemaKind::Mixed) {
            return [];
        }
        $signature = ['json' => $nullable && $schema->kind !== SchemaKind::Null ? [$schema->kind->value, 'null'] : [$schema->kind->value]];
        if ($schema->kind === SchemaKind::Object) {
            $required = [];
            $fixed = [];
            foreach ($schema->properties as $property) {
                // A member that travels one way only (readOnly, writeOnly) is not there in the other.
                if ($property->required && !$property->schema->readOnly && !$property->schema->writeOnly) {
                    $required[] = $property->wireName;
                }
                $values = $this->memberValues($property->schema);
                if ($values !== null) {
                    $fixed[$property->wireName] = $values;
                }
            }
            sort($required);
            ksort($fixed);
            if ($required !== []) {
                $signature['required'] = $required;
            }
            if ($fixed !== []) {
                $signature['enum'] = $fixed;
            }
            // What it declares: kept (as `members`) only for a branch that its marks cannot tell apart, see unionFallback().
            $signature['_members'] = array_map(static fn ($property): string => $property->wireName, $schema->properties);
            // The marks of its members' own values (the events a subscription lists): kept (as `deep`) only where the marks
            // above do not tell branches apart.
            $deep = [];
            foreach ($depth < 3 ? $schema->properties : [] as $property) {
                if (isset($fixed[$property->wireName])) {
                    continue;
                }
                $inner = self::withoutPrivateMarks($this->branchSignature($property->schema, $depth + 1));
                if (self::informative($inner)) {
                    $deep[$property->wireName] = $inner;
                }
            }
            ksort($deep);
            if ($deep !== []) {
                $signature['_deep'] = $deep;
            }
            return $signature;
        }
        if ($schema->kind === SchemaKind::Array && $schema->items !== null && $depth < 3) {
            $items = self::withoutPrivateMarks($this->branchSignature($schema->items, $depth + 1));
            if (self::informative($items)) {
                $signature['items'] = $items;
            }
        }
        $rules = array_diff_key($schema->validation, ['schema' => true]);
        if ($schema->pattern !== null) {
            $rules['pattern'] = $schema->pattern;
        }
        if ($schema->enumValues !== []) {
            $rules['enum'] = $nullable ? [...$schema->enumValues, null] : $schema->enumValues;
        }
        if ($rules !== []) {
            $signature['rules'] = $rules;
        }
        return $signature;
    }

    /** @param array<string, mixed> $signature @return array<string, mixed> The marks without those kept only for some branches. */
    private static function withoutPrivateMarks(array $signature): array
    {
        if (isset($signature['_deep'])) {
            $signature['deep'] = $signature['_deep'];
        }
        unset($signature['_members'], $signature['_deep']);
        return $signature;
    }

    /** @param array<string, mixed> $signature Whether the marks say more than a JSON type: values, items or members with values. */
    private static function informative(array $signature): bool
    {
        return isset($signature['rules']['enum']) || isset($signature['items']) || isset($signature['enum']) || isset($signature['deep']);
    }

    /** @return list<string|int|float|bool>|null The few values a member may take (an enum or a const), if it is limited to them. */
    private function memberValues(SchemaDefinition $schema): ?array
    {
        try {
            $schema = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($schema, array_values($this->modelDefinitions));
        } catch (InvalidArgumentException) {
            return null;
        }
        if ($schema->nullable) {
            return null;
        }
        $values = $schema->enumValues;
        if ($values === [] && is_string($schema->validation['jsonSchema'] ?? null)) {
            $rule = json_decode($schema->validation['jsonSchema'], true);
            if (is_array($rule) && count($rule) === 1) {
                $values = array_key_exists('const', $rule) ? [$rule['const']] : (is_array($rule['enum'] ?? null) ? $rule['enum'] : []);
            }
        }
        if ($values === [] || count($values) > 32) {
            return null;
        }
        foreach ($values as $value) {
            if (!is_scalar($value)) {
                return null;
            }
        }
        return array_values($values);
    }

    /**
     * How a oneOf decides between branches whose marks a value can carry at once. Each such object branch keeps the names of the
     * members it declares (`members`): the runtime builds the narrowest branch that declares every member the value carries (a Cat
     * that hunts is a Cat, a Pet with nothing more is a Pet). When the members do not decide, it builds the model they all extend;
     * with none, the value is refused, since neither contract nor value say what it is. Generation reports the union (`Union warning`).
     * anyOf keeps every branch that fits, so it needs none of this.
     *
     * @param list<array<string, mixed>> $selector Branch marks; `_members` is turned into `members` or removed.
     * @return string|null The class of the shared model, if any.
     */
    private function unionFallback(SchemaDefinition $schema, array &$selector, bool $tagged, string $where): ?string
    {
        $overlap = static function (array $selector): array {
            $overlapping = [];
            foreach ($selector as $i => $left) {
                foreach ($selector as $j => $right) {
                    if ($j > $i && !self::signaturesExclusive($left, $right)) {
                        $overlapping[$i] = true;
                        $overlapping[$j] = true;
                    }
                }
            }
            return $overlapping;
        };
        $overlapping = $schema->kind === SchemaKind::AnyOf ? [] : $overlap($selector);
        // Where the marks of an object do not tell branches apart, the marks of its members' values may (Infobip's subscriptions
        // differ only in the events they list): those branches keep them, and only those.
        foreach ($selector as $index => &$signature) {
            if (isset($overlapping[$index], $signature['_deep'])) {
                $signature['deep'] = $signature['_deep'];
            }
            unset($signature['_deep']);
        }
        unset($signature);
        $overlapping = $overlapping === [] ? [] : $overlap($selector);
        foreach ($selector as $index => &$signature) {
            if (isset($overlapping[$index]) && isset($signature['_members']) && $signature['_members'] !== []) {
                $signature['members'] = $signature['_members'];
                sort($signature['members']);
            }
            unset($signature['_members']);
        }
        unset($signature);
        if ($overlapping === []) {
            return null;
        }
        $names = [];
        foreach (array_keys($overlapping) as $index) {
            $branch = $schema->branches[$index];
            $names[] = $branch->kind === SchemaKind::Reference
                ? (\SDKGenerator\Generator\Parsing\SchemaReferences::name($branch, array_values($this->modelDefinitions)) ?? '#' . ($index + 1))
                : '#' . ($index + 1);
        }
        $shared = $this->sharedAncestor($names);
        $label = implode(', ', $names);
        $when = $tagged ? ' when the value carries no known tag' : '';
        $advice = 'Declare a discriminator, or a member of its own (required, or with values of its own) on each.';
        $objects = true;
        foreach (array_keys($overlapping) as $index) {
            $objects = $objects && ($selector[$index]['json'] ?? []) === ['object'];
        }
        if (!$objects) {
            $this->unionWarnings[] = ['where' => $where, 'message' => "No mark tells branches $label apart$when: a value that fits more than one of them is refused. $advice"];
            return null;
        }
        $this->unionWarnings[] = ['where' => $where, 'message' => "No mark tells branches $label apart$when: a value is read by its members, as the narrowest of them "
            . 'that declares every member it carries; '
            . ($shared !== null ? "a value whose members do not decide is built as $shared, the model they extend." : 'a value whose members do not decide is refused.') . " $advice"];
        return $shared !== null ? $this->modelNames->fqcn($shared) : null;
    }

    /**
     * Whether no JSON value can carry the marks of both branches: they accept no JSON type in common, or a member one of them requires
     * takes values in each that the other never allows, or each requires a member the other does not (the usual "own field" of a variant: a value with both
     * is then refused by a oneOf, as the schema says).
     *
     * @param array<string, mixed> $left
     * @param array<string, mixed> $right
     */
    private static function signaturesExclusive(array $left, array $right): bool
    {
        if (!isset($left['json'], $right['json'])) {
            return false;
        }
        $widen = static fn (array $types): array => in_array('number', $types, true) ? [...$types, 'integer'] : $types;
        $common = array_intersect($widen($left['json']), $widen($right['json']));
        if ($common === []) {
            return true;
        }
        if (array_values($common) === ['array']) {
            // Lists of values no item of the other can be (an empty list aside).
            return isset($left['items'], $right['items']) && self::signaturesExclusive($left['items'], $right['items']);
        }
        if (array_values($common) !== ['object']) {
            // Scalars of one JSON type are told apart by enums that share no value (`hangup` / `machineDetection`).
            $leftValues = $left['rules']['enum'] ?? null;
            $rightValues = $right['rules']['enum'] ?? null;
            return is_array($leftValues) && is_array($rightValues) && array_intersect($leftValues, $rightValues) === []
                && !in_array('object', $common, true) && !in_array('array', $common, true) && count($common) === 1;
        }
        foreach ($left['enum'] ?? [] as $name => $values) {
            // A member limited to values the other branch never allows (`type: NUMBER_PURCHASE` / `type: ALPHANUMERIC_REGISTRATION`):
            // a value that has it belongs to one side only, which is what a tag is, declared or not.
            if (isset($right['enum'][$name]) && array_intersect($values, $right['enum'][$name]) === []) {
                return true;
            }
        }
        foreach ($left['deep'] ?? [] as $name => $marks) {
            // A member both carry (one requires it) whose values cannot be the same on both sides.
            if (isset($right['deep'][$name]) && (in_array($name, $left['required'] ?? [], true) || in_array($name, $right['required'] ?? [], true))
                && self::signaturesExclusive($marks, $right['deep'][$name])) {
                return true;
            }
        }
        $own = static fn (array $a, array $b): bool => array_diff($a['required'] ?? [], $b['required'] ?? []) !== [];
        return $own($left, $right) && $own($right, $left);
    }

    /**
     * A model and every model it extends through allOf (whether or not that became PHP inheritance), nearest first.
     *
     * @return list<string>
     */
    private function allOfAncestors(string $name): array
    {
        $chain = [];
        $queue = [$name];
        while ($queue !== [] && count($chain) < 64) {
            $current = array_shift($queue);
            if (in_array($current, $chain, true) || !isset($this->modelDefinitions[$current])) {
                continue;
            }
            $chain[] = $current;
            $schema = $this->modelDefinitions[$current]->schema;
            foreach ($schema->kind === SchemaKind::AllOf ? $schema->branches : [] as $branch) {
                if ($branch->kind === SchemaKind::Reference) {
                    $parent = \SDKGenerator\Generator\Parsing\SchemaReferences::name($branch, array_values($this->modelDefinitions));
                    if ($parent !== null) {
                        $queue[] = $parent;
                    }
                }
            }
        }
        return $chain;
    }

    /** @param list<string> $names @return string|null The nearest object model every named model is or extends. */
    private function sharedAncestor(array $names): ?string
    {
        $chains = [];
        foreach ($names as $name) {
            if (!isset($this->modelDefinitions[$name])) {
                return null;
            }
            $chains[] = $this->allOfAncestors($name);
        }
        foreach ($chains[0] ?? [] as $candidate) {
            $everywhere = true;
            foreach ($chains as $chain) {
                $everywhere = $everywhere && in_array($candidate, $chain, true);
            }
            if ($everywhere && in_array($this->modelDefinitions[$candidate]->schema->kind, [SchemaKind::Object, SchemaKind::AllOf], true)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * A named union whose branches are all the same object under different names (Infobip's 23 `*SubscriptionRequest`) is that
     * object: no value could ever tell the branches apart, so the model is generated as one class with the union's name.
     */
    private function withSameShapeUnionsAsModels(ApiContract $contract): ApiContract
    {
        $this->modelDefinitions = [];
        foreach ($contract->models as $model) {
            $this->modelDefinitions[$model->name] = $model;
        }
        $models = [];
        $changed = false;
        foreach ($contract->models as $model) {
            $shape = in_array($model->schema->kind, [SchemaKind::AnyOf, SchemaKind::OneOf], true) ? $this->sameShape($model->schema) : null;
            if ($shape !== null && !$this->singleModel($model->schema)) {
                $this->unionWarnings[] = ['where' => $model->name, 'message' => 'Its ' . count($model->schema->branches)
                    . ' branches are the same object under different names: it is generated as one model.'];
                $model = new ModelDefinition($model->name, $shape);
                $changed = true;
            }
            $models[] = $model;
        }
        return $changed ? new ApiContract(...array_replace(get_object_vars($contract), ['models' => $models])) : $contract;
    }

    /** Whether every branch names the same model (aliases of one schema). */
    private function singleModel(SchemaDefinition $schema): bool
    {
        $names = array_unique(array_map(fn (SchemaDefinition $b): ?string => $b->kind === SchemaKind::Reference
            ? \SDKGenerator\Generator\Parsing\SchemaReferences::name($b, array_values($this->modelDefinitions)) : null, $schema->branches));
        return count($names) === 1 && $names[0] !== null;
    }

    /** The one object schema every branch of a union is (ignoring names and documentation), or null when they differ. */
    private function sameShape(SchemaDefinition $schema): ?SchemaDefinition
    {
        if (count($schema->branches) < 2 || $schema->nullable || $schema->discriminator !== null) {
            return null;
        }
        $first = null;
        $key = null;
        foreach ($schema->branches as $branch) {
            try {
                $resolved = $this->expandAllOf(\SDKGenerator\Generator\Parsing\SchemaReferences::resolve($branch, array_values($this->modelDefinitions)), 'union branch');
            } catch (InvalidArgumentException) {
                return null;
            }
            if ($resolved->kind !== SchemaKind::Object || $resolved->properties === []) {
                return null;
            }
            $current = json_encode(self::shapeOf($resolved), JSON_THROW_ON_ERROR);
            if ($key !== null && $current !== $key) {
                return null;
            }
            $key = $current;
            $first ??= $resolved;
        }
        return $first === null ? null : self::withoutNotes($first);
    }

    /** @return array<string, mixed> What a schema accepts, without its documentation; references stay by name. */
    private static function shapeOf(SchemaDefinition $schema): array
    {
        $vars = get_object_vars($schema);
        unset($vars['title'], $vars['description'], $vars['annotations']);
        foreach ($vars as $name => $value) {
            if ($value instanceof SchemaDefinition) {
                $vars[$name] = self::shapeOf($value);
            } elseif ($value instanceof \BackedEnum) {
                $vars[$name] = $value->value;
            } elseif (is_object($value)) {
                $vars[$name] = get_object_vars($value);
            } elseif (is_array($value)) {
                $vars[$name] = array_map(static fn (mixed $item): mixed => $item instanceof SchemaDefinition ? self::shapeOf($item)
                    : ($item instanceof \SDKGenerator\Generator\Contract\PropertyDefinition
                        ? [$item->wireName, $item->required, self::shapeOf($item->schema)] : $item), $value);
            }
        }
        return $vars;
    }

    /** @param array<string, true> $references @return array<string, mixed> */
    private function schemaDescriptor(SchemaDefinition $schema, array &$references): array
    {
        $node = ['kind' => $schema->kind->value];
        if ($schema->kind === SchemaKind::Reference) {
            $references[$schema->reference] = true;
            $node['ref'] = $schema->reference;
            return $node;
        }
        if ($schema->nullable) {
            $node['nullable'] = true;
        }
        if ($schema->enumValues !== []) {
            $node['enum'] = $schema->enumValues;
        }
        $rules = $schema->validation;
        if ($schema->pattern !== null) {
            $rules['pattern'] = $schema->pattern;
        }
        if ($rules !== []) {
            $node['rules'] = $rules;
        }
        if ($schema->items !== null) {
            $node['items'] = $this->schemaDescriptor($schema->items, $references);
        }
        foreach ($schema->properties as $property) {
            $node['properties'][$property->wireName] = $this->schemaDescriptor($property->schema, $references);
            if ($property->required) {
                $node['required'][] = $property->wireName;
            }
            if ($property->schema->readOnly) {
                $node['readOnly'][] = $property->wireName;
            }
            if ($property->schema->writeOnly) {
                $node['writeOnly'][] = $property->wireName;
            }
        }
        if ($schema->additionalProperties !== null) {
            $node['additional'] = $schema->additionalProperties instanceof SchemaDefinition
                ? $this->schemaDescriptor($schema->additionalProperties, $references) : $schema->additionalProperties;
        }
        foreach ($schema->branches as $branch) {
            $node['branches'][] = $this->schemaDescriptor($branch, $references);
        }
        return $node;
    }

    /**
     * The discriminator mapping, or null when the document is being repaired and the mapping cannot be honored (the model is then
     * generated without its tag dispatch: a plain model, or a union that tries its branches).
     *
     * @return array<string, string>|null
     */
    private function discriminatorOrNull(SchemaDefinition $schema, string $where): ?array
    {
        try { return $this->discriminatorMapping($schema, $where); }
        catch (InvalidArgumentException $error) {
            if (!$this->policy->enabled()) { throw $error; }
            $this->policy->note($where, 'The discriminator cannot be honored (' . $error->getMessage() . '): it was left out.');
            return null;
        }
    }

    /** @return array<string, string> Discriminator values to generated class names. */
    private function discriminatorMapping(SchemaDefinition $schema, string $where): array
    {
        $discriminator = $schema->discriminator;
        if ($discriminator === null) {
            throw new \LogicException('Missing discriminator metadata.');
        }
        $candidates = [];
        if (in_array($schema->kind, [SchemaKind::OneOf, SchemaKind::AnyOf], true)) {
            foreach ($schema->branches as $branch) {
                if ($branch->kind !== SchemaKind::Reference) {
                    throw new InvalidArgumentException("Discriminator requires named reference branches at $where.");
                }
                $targetSchema = $this->expandAllOf(\SDKGenerator\Generator\Parsing\SchemaReferences::resolve($branch, array_values($this->modelDefinitions)), $where);
                $tagProperty = null;
                foreach ($targetSchema->properties as $property) {
                    if ($property->wireName === $discriminator->propertyName) {
                        $tagProperty = $property->schema;
                    }
                }
                // The tag is a string, whether written as one or as a reference to a string enum (an enum of one value fixes it).
                $tagKind = $tagProperty === null ? null
                    : \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($tagProperty, array_values($this->modelDefinitions))->kind;
                if ($targetSchema->kind !== SchemaKind::Object || $tagKind !== SchemaKind::String) {
                    throw new InvalidArgumentException("Discriminator branches must declare a string tag property at $where.");
                }
                $candidates[] = $branch->reference;
            }
        } else {
            foreach ($this->modelParents as $child => $parent) {
                while (true) {
                    if ($parent === $where) {
                        $candidates[] = $child;
                        break;
                    }
                    if (!isset($this->modelParents[$parent])) {
                        break;
                    }
                    $parent = $this->modelParents[$parent];
                }
            }
            $properties = [];
            foreach ($schema->properties as $property) {
                $properties[$property->wireName] = $property->schema;
            }
            // The tag may be a reference to a string enum (`type: {$ref: ActionType}`), which is a string tag.
            $tagKind = isset($properties[$discriminator->propertyName])
                ? \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($properties[$discriminator->propertyName], array_values($this->modelDefinitions))->kind
                : null;
            if ($tagKind !== SchemaKind::String) {
                throw new InvalidArgumentException("Discriminator property must be a declared string at $where.");
            }
        }
        $mapping = [];
        foreach ($candidates as $name) {
            $mapping[$name] = ltrim($this->modelNames->fqcn($name), '\\');
        }
        foreach ($discriminator->mapping as $tag => $target) {
            $candidateTypes = array_map(fn (string $name): string => $this->modelNames->fqcn($name), $candidates);
            if (!in_array($this->modelNames->fqcn($target), $candidateTypes, true)) {
                throw new InvalidArgumentException("Discriminator mapping '$tag' must target a compatible named subtype/branch at $where.");
            }
            $mapping[$tag] = ltrim($this->modelNames->fqcn($target), '\\');
        }
        if ($mapping === []) {
            throw new InvalidArgumentException("Discriminator has no compatible named subtypes at $where.");
        }
        ksort($mapping);
        return $mapping;
    }

    private function discriminatedModel(string $name): bool
    {
        while (isset($this->modelDefinitions[$name])) {
            foreach ($this->modelDefinitions as $model) {
                if ($model->schema->discriminator !== null
                    && in_array($model->schema->kind, [SchemaKind::OneOf, SchemaKind::AnyOf], true)) {
                    foreach ($model->schema->branches as $branch) {
                        if ($branch->kind === SchemaKind::Reference && \SDKGenerator\Generator\Parsing\SchemaReferences::name($branch, array_values($this->modelDefinitions)) === $name) {
                            return true;
                        }
                    }
                }
            }
            if ($this->modelDefinitions[$name]->schema->discriminator !== null) {
                return true;
            }
            if (!isset($this->modelParents[$name])) {
                break;
            }
            $name = $this->modelParents[$name];
        }
        return false;
    }

    /** The schema without its documentation (title, description, annotations): two declarations that differ only there agree. */
    private static function withoutNotes(SchemaDefinition $schema): SchemaDefinition
    {
        return new SchemaDefinition(...array_replace(get_object_vars($schema), ['title' => null, 'description' => null, 'annotations' => []]));
    }

    /** Bounded scalar enum intersection; the inherited PHP property keeps its original type. */
    private function refineProperty(SchemaDefinition $left, SchemaDefinition $right, string $where, string $name): SchemaDefinition
    {
        if ($left->kind === SchemaKind::Array && $right->kind === SchemaKind::Array && $this->narrowerItems($left, $right)) {
            // A list of a subtype refines a list of its type (a collection of alerts, a collection of features): the
            // model takes the narrower list, which PHP cannot do by inheritance (a property keeps its type), so it stands alone.
            $this->flattened[$where] = true;
            return $right;
        }
        if ($left->kind === SchemaKind::Array && $right->kind === SchemaKind::Array && ($items = $this->refinedItems($left, $right)) !== null) {
            // The extension describes the items of the base's list inline (weather.gov: `features` of GeoJsonFeature, re-declared
            // as items whose `properties` is an Alert): allOf asks for both, so each item is the base's model with the extension.
            $this->flattened[$where] = true;
            return new SchemaDefinition(...array_replace(get_object_vars($right), ['items' => $items]));
        }
        if ($left->kind === SchemaKind::Object && self::openObject($left) && $left->nullable === $right->nullable
            && ($right->kind === SchemaKind::Object ? $right->discriminator === null : $this->objectModel($right))) {
            // A free-form object (`properties: {type: object}` in a GeoJSON feature) that the extension declares as a model or
            // an object with fields: any object satisfies the base, so the extension's declaration is the intersection.
            $this->flattened[$where] = true;
            return $right;
        }
        // A property that the extension re-declares as a model that extends the model the base declared (`action`: `VoiceActionDetails`
        // in the base, `PlainVoiceActionDetails` in the extension) is the narrower model, as with lists above.
        if ($left->kind === SchemaKind::Reference && $right->kind === SchemaKind::Reference && $left->nullable === $right->nullable) {
            $known = array_values($this->modelDefinitions);
            $base = \SDKGenerator\Generator\Parsing\SchemaReferences::name($left, $known);
            $narrow = \SDKGenerator\Generator\Parsing\SchemaReferences::name($right, $known);
            if ($base !== null && $narrow !== null) {
                if ($this->extendsModel($narrow, $base)) { $this->flattened[$where] = true; return $right; }
                if ($this->extendsModel($base, $narrow)) { $this->flattened[$where] = true; return $left; }
            }
        }
        // allOf asks for both declarations of a property: when one is the bare scalar (`type: string`, or an integer with its
        // width) and the other the same scalar with limits or a model of that type, the limited one is the intersection.
        $models = array_values($this->modelDefinitions);
        try {
            $l = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($left, $models);
            $r = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($right, $models);
        } catch (InvalidArgumentException) {
            $l = $r = null;
        }
        $scalars = [SchemaKind::String, SchemaKind::Integer, SchemaKind::Number, SchemaKind::Boolean];
        if ($l !== null && $r !== null && $l->kind === $r->kind && in_array($l->kind, $scalars, true) && $l->nullable === $r->nullable) {
            $bare = static fn (SchemaDefinition $x): bool => array_diff_key($x->validation, ['format' => true]) === [] && $x->pattern === null && $x->enumValues === [];
            $width = ['int32', 'int64', 'float', 'double'];
            $sameFormat = $l->format === $r->format || $l->format === null || $r->format === null
                || (in_array($l->format, $width, true) && in_array($r->format, $width, true));
            if ($sameFormat && $bare($l)) { return $right; }
            if ($sameFormat && $bare($r)) { return $left; }
        }
        if ($left->kind === SchemaKind::Object && $right->kind === SchemaKind::Object && $left->enumValues === [] && $right->enumValues === []
            && $left->nullable === $right->nullable && $left->additionalProperties == $right->additionalProperties
            && $left->discriminator === null && $right->discriminator === null) {
            // Two inline objects for one property (a base model's `consumer` and the extension's `consumer` with more fields) are
            // one object with the fields of both: allOf asks for both, and a field both declare must be declared the same.
            $merged = [];
            foreach ($left->properties as $property) { $merged[$property->wireName] = $property; }
            foreach ($right->properties as $property) {
                $known = $merged[$property->wireName] ?? null;
                if ($known !== null && self::withoutNotes($known->schema) != self::withoutNotes($property->schema)) {
                    throw new InvalidArgumentException("Conflicting allOf property '$name.$property->wireName' at $where");
                }
                $merged[$property->wireName] = $known === null ? $property
                    : new \SDKGenerator\Generator\Contract\PropertyDefinition($property->wireName, $property->schema, $known->required || $property->required);
            }
            $this->flattened[$where] = true;
            return new SchemaDefinition(...array_replace(get_object_vars($left), ['properties' => array_values($merged)]));
        }
        $a = get_object_vars(self::withoutNotes($left));
        $b = get_object_vars(self::withoutNotes($right));
        unset($a['enumValues'], $b['enumValues']);
        if ($a !== $b || !in_array($left->kind, [SchemaKind::String, SchemaKind::Integer], true)) {
            if ($this->policy->enabled()) {
                // Two declarations that cannot be reconciled (two unrelated models for one property): the extension's stands, as
                // the most specific one, and the model is flattened so that it does not inherit the other.
                $this->flattened[$where] = true;
                $this->policy->note($where, "The property '$name' is declared twice in an allOf in ways that cannot be reconciled: the extension's declaration was kept.");
                return $right;
            }
            throw new InvalidArgumentException("Conflicting allOf property '$name' at $where");
        }
        if ($left->enumValues === [] && $right->enumValues === []) {
            return $left; // The same declaration twice (only its documentation may differ).
        }
        $values = $left->enumValues === [] ? $right->enumValues
            : ($right->enumValues === [] ? $left->enumValues
                : array_values(array_filter($left->enumValues, static fn ($value): bool => in_array($value, $right->enumValues, true))));
        if ($values === []) {
            throw new InvalidArgumentException("Empty allOf enum intersection for '$name' at $where");
        }
        return new SchemaDefinition(...array_replace(get_object_vars($left), ['enumValues' => $values]));
    }

    /** Whether the items of $right are a model that extends the model of the items of $left, and nothing else differs. */
    private function narrowerItems(SchemaDefinition $left, SchemaDefinition $right): bool
    {
        if ($left->items === null || $right->items === null || $left->items->kind !== SchemaKind::Reference || $right->items->kind !== SchemaKind::Reference) {
            return false;
        }
        $a = get_object_vars($left);
        $b = get_object_vars($right);
        unset($a['items'], $b['items']);
        $models = array_values($this->modelDefinitions);
        $base = \SDKGenerator\Generator\Parsing\SchemaReferences::name($left->items, $models);
        $narrow = \SDKGenerator\Generator\Parsing\SchemaReferences::name($right->items, $models);
        return $a == $b && $base !== null && $narrow !== null && $this->extendsModel($narrow, $base);
    }

    /**
     * The items of $right as allOf the items of $left, when $left lists a model and $right describes its items inline with an
     * object, or with an allOf that already names that model (or a model that extends it); null when they are not a refinement.
     */
    private function refinedItems(SchemaDefinition $left, SchemaDefinition $right): ?SchemaDefinition
    {
        $base = $left->items;
        $items = $right->items;
        if ($base === null || $items === null || $base->kind !== SchemaKind::Reference || $base->nullable !== $items->nullable) {
            return null;
        }
        $a = get_object_vars($left);
        $b = get_object_vars($right);
        unset($a['items'], $b['items'], $a['title'], $b['title'], $a['description'], $b['description'], $a['annotations'], $b['annotations']);
        if ($a != $b) {
            return null;
        }
        $models = array_values($this->modelDefinitions);
        $name = \SDKGenerator\Generator\Parsing\SchemaReferences::name($base, $models);
        if ($name === null) {
            return null;
        }
        if ($items->kind === SchemaKind::Object && $items->discriminator === null && $items->enumValues === []) {
            return new SchemaDefinition(SchemaKind::AllOf, nullable: $items->nullable, branches: [$base, $items],
                title: $items->title, description: $items->description, annotations: $items->annotations);
        }
        if ($items->kind === SchemaKind::AllOf) {
            foreach ($items->branches as $branch) {
                $parent = $branch->kind === SchemaKind::Reference ? \SDKGenerator\Generator\Parsing\SchemaReferences::name($branch, $models) : null;
                if ($parent !== null && ($parent === $name || $this->extendsModel($parent, $name))) {
                    return $items;
                }
            }
        }
        return null;
    }

    /** Whether a reference names a model that is an object (directly or as an allOf of objects). */
    private function objectModel(SchemaDefinition $schema): bool
    {
        if ($schema->kind !== SchemaKind::Reference) {
            return false;
        }
        try {
            $target = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($schema, array_values($this->modelDefinitions));
        } catch (InvalidArgumentException) {
            return false;
        }
        return in_array($target->kind, [SchemaKind::Object, SchemaKind::AllOf], true);
    }

    /** An object that declares nothing about its members (`type: object`): any object satisfies it. */
    private static function openObject(SchemaDefinition $schema): bool
    {
        return $schema->properties === [] && $schema->enumValues === [] && $schema->discriminator === null
            && ($schema->additionalProperties === null || $schema->additionalProperties === true)
            && $schema->validation === [] && $schema->branches === [];
    }

    /** Whether a model is, through allOf references, a kind of another. */
    private function extendsModel(string $model, string $ancestor, int $depth = 0): bool
    {
        $schema = $this->modelDefinitions[$model]->schema ?? null;
        if ($depth > 32 || $schema === null || $schema->kind !== SchemaKind::AllOf) {
            return false;
        }
        $models = array_values($this->modelDefinitions);
        foreach ($schema->branches as $branch) {
            if ($branch->kind !== SchemaKind::Reference) {
                continue;
            }
            $parent = \SDKGenerator\Generator\Parsing\SchemaReferences::name($branch, $models);
            if ($parent === $ancestor || ($parent !== null && $this->extendsModel($parent, $ancestor, $depth + 1))) {
                return true;
            }
        }
        return false;
    }

    /** Only a single referenced object plus inline object extensions maps to PHP inheritance. */
    private function inheritanceParent(SchemaDefinition $schema, string $where): ?string
    {
        if ($schema->kind !== SchemaKind::AllOf) {
            return null;
        }
        $this->expandAllOf($schema, $where);
        if (isset($this->flattened[$where])) {
            return null;
        }
        $references = array_values(array_filter(
            $schema->branches,
            static fn (SchemaDefinition $branch): bool => $branch->kind === SchemaKind::Reference,
        ));
        if (count($references) !== 1) {
            return null;
        }
        foreach ($schema->branches as $branch) {
            if (!in_array($branch->kind, [SchemaKind::Reference, SchemaKind::Object], true)) {
                return null;
            }
        }
        $parent = \SDKGenerator\Generator\Parsing\SchemaReferences::name($references[0], array_values($this->modelDefinitions));
        if ($parent === null) {
            return null;
        }
        $base = $this->expandAllOf($this->modelDefinitions[$parent]->schema, $parent);
        if ($base->kind !== SchemaKind::Object || $base->properties === []) {
            return null;
        }
        return $parent;
    }

    private function expandAllOf(SchemaDefinition $schema, string $where, array $seen = []): SchemaDefinition
    {
        if ($schema->kind !== SchemaKind::AllOf) {
            return $schema;
        }
        $properties = [];
        $required = [];
        $validation = [];
        foreach ($schema->branches as $index => $branch) {
            if ($branch->kind === SchemaKind::Reference) {
                $reference = $branch->reference;
                if ($reference === null || isset($seen[$reference]) || !isset($this->modelDefinitions[$reference])) {
                    throw new InvalidArgumentException("Invalid or cyclic allOf reference at $where.allOf.$index");
                }
                $seen[$reference] = true;
                $branch = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($branch, array_values($this->modelDefinitions));
            }
            if ($branch->kind === SchemaKind::AllOf) {
                $branch = $this->expandAllOf($branch, "$where.allOf.$index", $seen);
            }
            // An extension that also says what its extra fields are (`additionalProperties`) is read, when repairing, by its
            // declared properties: a model with a fixed shape cannot also be a map.
            if ($this->policy->enabled() && $branch->kind !== SchemaKind::Object) {
                $this->policy->note("$where.allOf.$index", 'An allOf branch that is not an object adds no fields: it was ignored.');
                continue; // An allOf branch that is not an object (a string, say) adds no fields to a model.
            }
            if ($branch->kind !== SchemaKind::Object
                || (!$this->policy->enabled() && $branch->additionalProperties !== null && $branch->additionalProperties !== false)) {
                throw new InvalidArgumentException("Unsupported allOf branch at $where.allOf.$index");
            }
            foreach ($branch->validation as $rule => $limit) {
                if ($rule === 'jsonSchema' && isset($validation[$rule])) {
                    $validation[$rule] = \SDKGenerator\Generator\Parsing\DeclarativeSchemaRules::conjoin($validation[$rule], $limit);
                    continue;
                }
                $validation[$rule] = isset($validation[$rule]) ? ($rule === 'minProperties' ? max($validation[$rule], $limit) : min($validation[$rule], $limit)) : $limit;
            }
            foreach ($branch->properties as $property) {
                if (isset($properties[$property->wireName])
                    && $properties[$property->wireName]->schema != $property->schema) {
                    $property = new \SDKGenerator\Generator\Contract\PropertyDefinition(
                        $property->wireName,
                        $this->refineProperty($properties[$property->wireName]->schema, $property->schema, $where, $property->wireName),
                        $property->required,
                    );
                }
                $properties[$property->wireName] = $property;
                if ($property->required) {
                    $required[$property->wireName] = true;
                }
            }
        }
        $closed = false;
        foreach ($schema->branches as $branch) {
            if ($branch->kind === SchemaKind::Reference) {
                $branch = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($branch, array_values($this->modelDefinitions));
            }
            if ($branch->kind === SchemaKind::AllOf) {
                $branch = $this->expandAllOf($branch, $where);
            }
            if ($branch->additionalProperties === false) {
                $closed = true;
                $allowed = array_map(static fn ($property): string => $property->wireName, $branch->properties);
                if (array_diff(array_keys($properties), $allowed) !== []) {
                    throw new InvalidArgumentException("Cannot extend a closed allOf branch at $where");
                }
            }
        }
        foreach ($properties as $name => $property) {
            if ($property->required !== isset($required[$name])) {
                $properties[$name] = new \SDKGenerator\Generator\Contract\PropertyDefinition(
                    $property->wireName,
                    $property->schema,
                    isset($required[$name]),
                );
            }
        }
        ksort($properties);
        return new SchemaDefinition(
            SchemaKind::Object,
            properties: array_values($properties),
            additionalProperties: $closed ? false : null,
            discriminator: $schema->discriminator,
            title: $schema->title, description: $schema->description, annotations: $schema->annotations,
            validation: $validation,
        );
    }

    private function reference(SchemaDefinition $schema): string
    {
        if ($schema->reference === null) {
            throw new InvalidArgumentException('Missing model reference.');
        }
        return $this->modelNames->fqcn($schema->reference);
    }

    /** @param array<string,string> $files */
    private function collectionType(
        SchemaDefinition $schema,
        string $hint,
        array &$files,
        string $baseClass = 'DTO',
    ): string
    {
        if ($schema->items === null) {
            throw new InvalidArgumentException("Missing collection items at $hint");
        }
        $itemSchema = $this->effectiveSchema($schema->items);
        if ($itemSchema->kind === SchemaKind::Mixed || ($itemSchema->kind === SchemaKind::AnyOf && array_key_exists('schema', $itemSchema->validation))) { return 'array'; }
        $itemType = $this->typeFor($itemSchema, $hint . 'Item', $files, $baseClass);
        $itemValidation = $itemSchema->validation;
        if ($schema->items->pattern !== null) {
            $itemValidation['pattern'] = $schema->items->pattern;
        }
        $rules = $itemValidation;
        ksort($rules);
        // Existing shared collection names describe item types; keep them for old contracts.
        $collectionRules = array_intersect_key($schema->validation, array_flip(['uniqueItems', 'const', 'jsonSchema']));
        $key = serialize([$itemType, $schema->items->nullable, $rules, $collectionRules]);
        if (isset($this->collectionTypes[$key])) {
            return $this->collectionTypes[$key];
        }
        $sharedName = $itemValidation === [] && $collectionRules === [] ? match ($itemType) {
            'string' => 'StringCollection',
            'int' => 'IntegerCollection',
            'float' => 'FloatCollection',
            'bool' => 'BooleanCollection',
            default => null,
        } : null;
        $entry = $this->modelNames->derived(
            $sharedName ?? $hint . 'Array', 'Collections', $sharedName,
        );
        $name = $entry['class'];
        $expected = match ($itemType) {
            'string' => "'string'",
            'int' => "'integer'",
            'float' => "'double'",
            'bool' => "'boolean'",
            default => $itemType . '::class',
        };
        $file = $this->header(ltrim($entry['namespace'], '\\'))
            . self::extendsDoc('TypedArray', $itemType, $schema->items->nullable)
            . "final class $name extends \\" . self::RUNTIME_NAMESPACE . "\\TypedArray\n"
            . "{\n"
            . "    protected string \$expected_type = $expected;\n";
        if ($collectionRules !== []) {
            $file .= "    protected const array COLLECTION_VALIDATION = " . PhpLiteral::export($collectionRules) . ";\n";
        }
        if ($itemValidation !== []) {
            $file .= "    protected const array ITEM_VALIDATION = "
                . PhpLiteral::export($itemValidation) . ";\n";
        }
        $file .= "}\n";
        $this->addFile($files, $entry['path'], $file);
        $this->collectionTypes[$key] = $entry['type'];
        return $entry['type'];
    }

    private function renderEnum(string $name, SchemaDefinition $schema, string $namespace): string
    {
        $backing = $schema->kind === SchemaKind::String ? 'string' : 'int';
        $cases = [];
        $seen = [];
        foreach ($schema->enumValues as $value) {
            try { \SDKGenerator\Runtime\Constraints::validate($value, $schema->validation, $name); }
            catch (\UnexpectedValueException) { continue; }
            if (($backing === 'string' && !is_string($value))
                || ($backing === 'int' && !is_int($value))) {
                throw new InvalidArgumentException("Invalid $backing enum backing value in $name");
            }
            $case = is_string($value)
                ? preg_replace('/[^A-Za-z0-9]+/', '', ucwords(PhpNameTransliterator::latin($value), '-_ '))
                : 'Value' . ($value < 0 ? 'Neg' . abs($value) : $value);
            // The backing value is what matters; the case name only has to be a unique, valid identifier.
            if ($case === '') {
                $case = $value === '' ? 'Empty' : 'Value' . (count($cases) + 1);
            } elseif (preg_match('/^[0-9]/', $case) === 1) {
                $case = 'Value' . $case;
            }
            if (preg_match(self::IDENTIFIER, $case) !== 1) {
                throw new InvalidArgumentException("Cannot safely name enum case in $name");
            }
            if (in_array(strtolower($case), self::PHP_KEYWORDS, true)) {
                $case .= '_';
            }
            $baseCase = $case;
            $suffix = 2;
            while (isset($seen[strtolower($case)])) {
                $case = $baseCase . $suffix++;
            }
            $this->checkName($case, 'enum case');
            $seen[strtolower($case)] = true;
            $cases[] = '    case ' . $case . ' = ' . var_export($value, true) . ';';
        }
        if ($cases === []) { throw new InvalidArgumentException("Enum $name has no values satisfying its constraints."); }
        return $this->header($namespace)
            . "enum $name: $backing\n{\n" . implode("\n", $cases) . "\n}\n";
    }

    private function renderOperations(ApiContract $contract, array &$files): string
    {
        $methods = [];
        $seen = [];
        foreach ($contract->operations as $operation) {
            if (in_array($operation->requestBody?->mediaType, [\SDKGenerator\Generator\Parsing\FormSupport::MEDIA, \SDKGenerator\Generator\Parsing\FormSupport::MULTIPART], true)
                && \SDKGenerator\Generator\Parsing\FormSupport::formats($operation->requestBody, $contract->models) === null) {
                throw new InvalidArgumentException("Unsupported form body schema or encoding at $operation->operationId.");
            }
            preg_match_all('/\{([^{}]+)\}/', $operation->path, $matches);
            $pathNames = [];
            foreach ($operation->parameters as $parameter) {
                if ($parameter->location === 'path') {
                    if (!$parameter->required || $parameter->schema->nullable) {
                        throw new InvalidArgumentException("Path parameters must be required and nonnullable at $operation->operationId.");
                    }
                    $pathNames[] = $parameter->wireName;
                }
                if ($parameter->serialization->allowReserved === true
                    && (($parameter->location !== 'query' && !($parameter->location === 'path' && $this->policy->enabled())) || $parameter->wireName === '')) {
                    throw new InvalidArgumentException('Reserved expansion requires a named OpenAPI query parameter.');
                }
                if ($parameter->serialization->allowEmptyValue === true && $parameter->location !== 'query') {
                    throw new InvalidArgumentException('allowEmptyValue applies only to query parameters.');
                }
                if ($parameter->content !== []) {
                    if (!\SDKGenerator\Generator\Parsing\ParameterContentSupport::supported($parameter, $contract->models)) {
                        throw new InvalidArgumentException('Unsupported parameter content schema or media type.');
                    }
                    if (in_array(\SDKGenerator\Generator\Parsing\SchemaReferences::resolve($parameter->schema, $contract->models)->kind, [SchemaKind::Object, SchemaKind::Array, SchemaKind::AllOf], true)) {
                        $segments = PhpRouteNameResolver::resolve($contract)['parameterSegments'][$operation->operationId];
                        $hint = implode('.', [...$segments, ucfirst(strtolower($operation->method)), ucfirst($parameter->location), ucfirst($parameter->wireName)]);
                        $this->operationParameterTypes[$operation->operationId][$parameter->location][$parameter->wireName] = $this->typeFor($parameter->schema, $hint, $files);
                    }
                    continue;
                }
                if ($parameter->location === 'cookie') {
                    $resolved = PhpParameterTypeResolver::resolve($parameter->schema, $operation->operationId . '.' . $parameter->wireName, false, $contract->models);
                    if ($resolved['nullable'] || $parameter->wireName === '' || $parameter->content !== []
                        || !in_array($parameter->serialization->style, [null, 'form'], true)
                        || $parameter->serialization->collectionFormat !== null
                        || $parameter->serialization->allowReserved === true || $parameter->serialization->allowEmptyValue === true) {
                        throw new InvalidArgumentException('Only non-null scalar form cookie schemas are supported.');
                    }
                }
                $object = \SDKGenerator\Generator\Parsing\QueryObjectSupport::supported($parameter, $contract->models);
                if (!$object && in_array($parameter->location, ['path', 'header'], true)) {
                    $resolved = PhpParameterTypeResolver::resolve($parameter->schema, $operation->operationId . '.' . $parameter->wireName, true, $contract->models);
                    if ($parameter->location === 'path' && $resolved['nullable']) {
                        throw new InvalidArgumentException("Path parameters must be nonnullable at $operation->operationId.");
                    }
                    if ($resolved['type'] === 'array' && ($resolved['nullable'] || $parameter->content !== []
                        || \SDKGenerator\Generator\Parsing\QueryArraySupport::format($parameter->serialization, $parameter->location) === null)) {
                        throw new InvalidArgumentException("Unsupported simple list at $operation->operationId.$parameter->wireName.");
                    }
                }
                if ($object) {
                    $segments = PhpRouteNameResolver::resolve($contract)['parameterSegments'][$operation->operationId];
                    $hint = implode('.', [...$segments, ucfirst(strtolower($operation->method)), ucfirst($parameter->location), ucfirst($parameter->wireName)]);
                    $this->operationParameterTypes[$operation->operationId][$parameter->location][$parameter->wireName] = $this->typeFor($parameter->schema, $hint, $files);
                } else {
                    // A scalar parameter with a list of allowed values is an enum, like a model field; the runtime sends its backing value.
                    $base = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($parameter->schema, $contract->models);
                    if (in_array($base->kind, [SchemaKind::String, SchemaKind::Integer], true) && $base->enumValues !== []) {
                        $segments = PhpRouteNameResolver::resolve($contract)['parameterSegments'][$operation->operationId];
                        $hint = implode('.', [...$segments, ucfirst(strtolower($operation->method)), ucfirst($parameter->location), ucfirst($parameter->wireName)]);
                        // The operations of one route share the one file of path parameters, so an enum that is identical on that route
                        // (same parameter, same backing type, same values) is one class, as identical error bodies are: the first
                        // operation names it, the others use it. A different enum on the same route stays a different class.
                        $shared = implode('|', [implode('/', $segments), $parameter->location, $parameter->wireName, $base->kind->value, json_encode($base->enumValues, JSON_THROW_ON_ERROR)]);
                        $this->operationParameterEnums[$operation->operationId][$parameter->location][$parameter->wireName]
                            = $this->routeParameterEnums[$shared] ??= $this->typeFor($parameter->schema, $hint, $files);
                    }
                }
            }
            if (array_diff($matches[1], $pathNames) !== [] || array_diff($pathNames, $matches[1]) !== []) {
                throw new InvalidArgumentException("Path placeholders and declared parameters differ at $operation->operationId.");
            }
            if ($operation->requestBody !== null) {
                $this->operationBodyTypes[$operation->operationId] = $this->requestBodyType($operation, $files);
            }
            $methodName = PhpOperationNameResolver::resolve($operation->operationId);
            if (isset($seen[strtolower($methodName)])) {
                throw new InvalidArgumentException("Duplicate PHP operation name: $operation->operationId");
            }
            $seen[strtolower($methodName)] = true;
            $methodArgs = [];
            if ($operation->parameters !== []) {
                // Keep URL/header fields together in a discoverable typed
                // Request instead of several unrelated scalar arguments.
                $methodArgs[] = [
                    'request',
                    (new PhpOperationRequestEmitter($this->namespace))->fqcn($operation),
                    true,
                ];
            } elseif ($operation->requestBody !== null) {
                // A body-only model already extends Core\Request.
                $methodArgs[] = [
                    'body',
                    $this->operationBodyTypes[$operation->operationId],
                    $operation->requestBody->required,
                ];
            }
            $args = [];
            $seenArgs = [];
            // Required arguments first, preserving order within each category.
            usort($methodArgs, static fn (array $a, array $b): int => (int) $b[2] <=> (int) $a[2]);
            foreach ($methodArgs as [$argName, $argType, $required]) {
                $key = strtolower($argName);
                if (isset($seenArgs[$key])) {
                    throw new InvalidArgumentException("Duplicate operation parameter $argName in $operation->operationId");
                }
                $seenArgs[$key] = true;
                $args[] = PhpParameterTypeResolver::nullableType($argType, !$required)
                    . ' $' . $argName . ($required ? '' : ' = null');
            }
            $return = $this->successResponseType($operation, $files);
            foreach ($operation->responses as $response) {
                if (preg_match('/^2(?:[0-9]{2}|XX)$/', $response->status) === 1) { continue; }
                $this->operationErrorTypes[$operation->operationId][$response->status] = null;
                if ($response->schema === null) {
                    $this->operationErrorResponses[$operation->operationId][$response->status] = ['type' => null, 'schemaNullable' => false];
                    continue;
                }
                $schema = $this->effectiveSchema($response->schema);
                $resolved = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($response->schema, $contract->models);
                $hint = $this->operationResponseHint($operation, $response->status);
                if ($this->binaryResponse($response)) {
                    $type = 'string';
                } elseif ($schema->kind === SchemaKind::Reference) {
                    $type = $this->reference($schema);
                    if ($resolved->kind === SchemaKind::AllOf || ($resolved->kind === SchemaKind::Object && $resolved->properties !== [])) {
                        $this->operationErrorTypes[$operation->operationId][$response->status] = $type;
                    }
                } elseif (($schema->kind === SchemaKind::Object && !($schema->properties === [] && $this->hasOpenAdditionalProperties($schema))) || $schema->kind === SchemaKind::AllOf) {
                    $type = $response->status === 'default' ? $this->responseSchemaType($schema, $hint, $files) : $this->errorModelType($response->status, $schema, $hint, $files);
                    $this->operationErrorTypes[$operation->operationId][$response->status] = $type;
                } else { $type = $this->responseSchemaType($schema, $hint, $files); }
                $rules = $resolved->validation;
                if ($resolved->pattern !== null) { $rules['pattern'] = $resolved->pattern; }
                $entry = ['type' => $type, 'schemaNullable' => $resolved->nullable];
                if ($rules !== []) { $entry['rules'] = $rules; }
                if ($response->mediaType !== null && $response->mediaType !== 'application/json') { $entry['mediaType'] = $response->mediaType; }
                if ($response->mediaType !== null && \SDKGenerator\Generator\Parsing\RawMediaSupport::rawMedia($response->mediaType)) { $entry['encoding'] = $this->binaryResponse($response) ? 'binary' : 'text'; }
                $this->operationErrorResponses[$operation->operationId][$response->status] = $entry;
            }
            $returnDoc = ltrim($return, '?') === 'array' ? '    /** @return list<mixed>' . (str_starts_with($return, '?') ? '|null' : '') . " */\n" : '';
            $methods[] = $returnDoc . '    public function ' . $methodName
                . '(' . implode(', ', $args) . '): ' . $return . ';';
        }
        return $this->header($this->namespace . '\\Api')
            . "/** Typed operation signatures; runtime/transport implementation follows separately. */\n"
            . "interface Operations\n{\n"
            . implode("\n", $methods) . "\n}\n";
    }

    /** @param array<string,string> $files */
    private function requestBodyType(OperationDefinition $operation, array &$files): string
    {
        $body = $operation->requestBody;
        if ($body === null) {
            throw new InvalidArgumentException("Request body is absent at $operation->operationId");
        }
        if (\SDKGenerator\Generator\Parsing\RawMediaSupport::rawMedia($body->mediaType)) {
            $rawSchema = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($body->schema, array_values($this->modelDefinitions));
            return $rawSchema->format === 'binary' ? 'string|\\Psr\\Http\\Message\\StreamInterface' : 'string';
        }
        if (!in_array($body->mediaType, [\SDKGenerator\Generator\Parsing\FormSupport::MEDIA, \SDKGenerator\Generator\Parsing\FormSupport::MULTIPART], true)) {
            $schema = $this->effectiveSchema($body->schema);
            if ($schema->kind !== SchemaKind::Object || $body->schema->kind === SchemaKind::Reference) {
                $type = $this->typeFor($schema, $operation->operationId . 'Body', $files, 'Request');
                $resolved = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($body->schema, array_values($this->modelDefinitions));
                return PhpParameterTypeResolver::nullableType($type, $resolved->nullable);
            }
        }
        if ($body->schema->kind === SchemaKind::Reference) {
            return $this->bodyType($body->schema, $operation->operationId);
        }
        if ($body->schema->kind !== SchemaKind::Object) {
            throw new InvalidArgumentException(
                "Unsupported inline request body at $operation->operationId: expected object."
            );
        }
        $segments = [];
        foreach (explode('/', trim($operation->path, '/')) as $part) {
            $segments[] = preg_match('/^\{([^{}]+)\}$/D', $part, $match) === 1
                ? 'By' . PhpResourceNameResolver::pascal($match[1])
                : PhpResourceNameResolver::pascal($part);
        }
        $verb = ucfirst(strtolower($operation->method));
        return PhpParameterTypeResolver::nullableType($this->inlineObjectType(
            $body->schema,
            implode('.', [...$segments, $verb]),
            $files,
            'Request',
            $verb,
        ), $body->schema->nullable);
    }

    private function bodyType(SchemaDefinition $schema, string $where): string
    {
        if ($this->effectiveSchema($schema)->kind !== SchemaKind::Reference) {
            throw new InvalidArgumentException("Native root request bodies remain unsupported at $where.");
        }
        if ($schema->nullable || $schema->kind !== SchemaKind::Reference) {
            throw new InvalidArgumentException("Unsupported non-reference request body at $where");
        }
        return $this->reference($schema);
    }

    private function binaryResponse(\SDKGenerator\Generator\Contract\ResponseDefinition $response): bool {
        return $response->schema !== null && $response->mediaType !== null
            && \SDKGenerator\Generator\Parsing\RawMediaSupport::rawMedia($response->mediaType)
            && \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($response->schema, array_values($this->modelDefinitions))->format === 'binary';
    }

    private function successResponseType(OperationDefinition $operation, array &$files): string
    {
        $success = [];
        $hasSuccessRange = count(array_filter($operation->responses, static fn ($response): bool => $response->status === '2XX')) > 0;
        foreach ($operation->responses as $response) {
            if (($response->status === 'default' && !$hasSuccessRange) || preg_match('/^2(?:[0-9]{2}|XX)$/', $response->status) === 1) {
                $success[] = $response;
            }
        }
        if ($success === []) {
            throw new InvalidArgumentException("Expected at least one successful response for $operation->operationId");
        }
        $withSchema = array_values(array_filter(
            $success,
            static fn ($response): bool => $response->schema !== null,
        ));
        if (count($success) === 1 && $success[0]->alternatives !== [] && ctype_digit($success[0]->status)) {
            $alternatives = [];
            $types = [];
            // Two JSON representations (eLife's `article-poa+json` and `article-vor+json`) each name their own classes.
            $jsonAlternatives = count(array_filter($success[0]->alternatives, static fn (array $alternative): bool => $alternative['encoding'] === 'json'));
            foreach ($success[0]->alternatives as $alternative) {
                $schema = $alternative['schema'] === null ? null : $this->effectiveSchema($alternative['schema']);
                $hint = $this->operationResponseHint($operation);
                if ($jsonAlternatives > 1 && $alternative['encoding'] === 'json') {
                    $hint = PhpModelNameResolver::prefixLastSegment($hint, self::mediaTypeName($alternative['mediaType']));
                }
                $type = match ($alternative['encoding']) {
                    'binary' => '\\Psr\\Http\\Message\\ResponseInterface',
                    'text' => 'string',
                    default => $this->responseSchemaType($schema, $hint, $files),
                };
                $entry = ['type' => $type, 'schemaNullable' => $schema?->nullable ?? false, 'mediaType' => $alternative['mediaType'], 'encoding' => $alternative['encoding']];
                if ($alternative['encoding'] === 'json' && $schema?->validation) { $entry['rules'] = $schema->validation; }
                $alternatives[] = $entry;
                $types[] = $type;
            }
            $types = array_values(array_unique($types));
            if (in_array('mixed', $types, true)) { $types = ['mixed']; }
            $nullable = count(array_filter($alternatives, static fn (array $entry): bool => $entry['schemaNullable'])) > 0;
            if ($nullable && count($types) > 1) { $types[] = 'null'; $nullable = false; }
            $type = implode('|', $types);
            $this->operationSuccessTypes[$operation->operationId] = [
                'type' => $type, 'nullable' => $nullable, 'schemaNullable' => false, 'noContentAllowed' => false,
                'byStatus' => [$success[0]->status => ['type' => null, 'schemaNullable' => false, 'alternatives' => $alternatives]],
            ];
            return ($nullable ? '?' : '') . $type;
        }
        $encoding = count($success) === 1 && !$hasSuccessRange ? \SDKGenerator\Generator\Parsing\StreamingSupport::encoding($success[0]->mediaType) : null;
        if ($encoding !== null) {
            $schema = $success[0]->schema === null ? null : $this->effectiveSchema($success[0]->schema);
            $this->operationSuccessTypes[$operation->operationId] = [
                'type' => $schema === null ? null : $this->responseSchemaType($schema, $this->operationResponseHint($operation), $files),
                'nullable' => false, 'schemaNullable' => $schema?->nullable ?? false, 'noContentAllowed' => false,
                'rules' => $schema?->validation ?? [], 'mediaType' => $success[0]->mediaType, 'encoding' => $encoding, 'stream' => true,
            ];
            return '\\Generator';
        }
        if ($withSchema !== [] && count($withSchema) === count($success) && !$hasSuccessRange
            && count(array_filter($success, static fn ($response): bool => $response->status === 'default')) === 0
            && count(array_filter($withSchema, fn ($response): bool => $this->binaryResponse($response))) === count($withSchema)
            && count(array_unique(array_map(static fn ($response) => $response->mediaType, $withSchema))) === 1) {
            $type = '\\Psr\\Http\\Message\\ResponseInterface';
            $this->operationSuccessTypes[$operation->operationId] = [
                'type' => $type, 'nullable' => false, 'schemaNullable' => false, 'noContentAllowed' => false,
                'mediaType' => $withSchema[0]->mediaType, 'encoding' => 'binary',
            ];
            return $type;
        }
        if ($withSchema === []) {
            $this->operationSuccessTypes[$operation->operationId] = [
                'type' => null,
                'nullable' => false,
                'schemaNullable' => false,
                'noContentAllowed' => false,
            ];
            return 'void';
        }
        if (count($success) > 1 || in_array($success[0]->status, ['2XX', 'default'], true)) {
            $byStatus = [];
            $types = [];
            $nullable = $hasSuccessRange || count(array_filter($success, static fn ($response): bool => $response->status === 'default')) > 0;
            foreach ($success as $response) {
                $schema = $response->schema === null ? null : $this->effectiveSchema($response->schema);
                $type = $this->binaryResponse($response)
                    ? '\\Psr\\Http\\Message\\ResponseInterface'
                    : ($schema === null ? null : $this->responseSchemaType($schema,
                        $this->operationResponseHint($operation, count($withSchema) > 1 || $response->status === 'default' ? $response->status : null), $files));
                $byStatus[$response->status] = ['type' => $type, 'schemaNullable' => $schema?->nullable ?? false];
                if ($response->mediaType !== null && $response->mediaType !== 'application/json') { $byStatus[$response->status]['mediaType'] = $response->mediaType; }
                if ($response->mediaType !== null && \SDKGenerator\Generator\Parsing\RawMediaSupport::rawMedia($response->mediaType)) { $byStatus[$response->status]['encoding'] = $this->binaryResponse($response) ? 'binary' : 'text'; }
                if ($schema?->validation !== null && $schema->validation !== []) { $byStatus[$response->status]['rules'] = $schema->validation; }
                $nullable = $nullable || $schema === null || $schema->nullable;
                if ($type !== null) {
                    $types[] = $type;
                }
            }
            $types = array_values(array_unique($types));
            if (in_array('mixed', $types, true)) {
                $types = ['mixed'];
                $nullable = false; // mixed already includes null.
            }
            if ($nullable && count($types) > 1) {
                $types[] = 'null';
                $nullable = false; // PHP nullable shorthand is only valid for a single type.
            }
            $type = implode('|', $types);
            $this->operationSuccessTypes[$operation->operationId] = [
                'type' => $type, 'nullable' => $nullable, 'schemaNullable' => false,
                'noContentAllowed' => false, 'byStatus' => $byStatus,
            ];
            return ($nullable ? '?' : '') . $type;
        }
        $response = $withSchema[0];
        $effectiveResponse = $this->effectiveSchema($response->schema);
        $schemaNullable = $effectiveResponse->nullable;
        $noContentAllowed = count($success) > 1;
        $nullable = $schemaNullable || $noContentAllowed;
        $type = $this->responseSchemaType(
            $effectiveResponse,
            $this->operationResponseHint($operation),
            $files,
        );
        $this->operationSuccessTypes[$operation->operationId] = [
            'type' => $type,
            'nullable' => $nullable,
            'schemaNullable' => $schemaNullable,
            'noContentAllowed' => $noContentAllowed,
            'rules' => $effectiveResponse->validation,
            'mediaType' => $response->mediaType ?? 'application/json',
            'encoding' => $response->mediaType !== null && \SDKGenerator\Generator\Parsing\RawMediaSupport::rawMedia($response->mediaType) ? 'text' : 'json',
        ];
        return ($nullable ? '?' : '') . $type;
    }

    /** @param array<string,string> $files */
    private function responseSchemaType(SchemaDefinition $schema, string $hint, array &$files): string
    {
        $schema = $this->effectiveSchema($schema);
        if ($schema->kind === SchemaKind::Reference) {
            return $this->reference($schema);
        }
        if ($schema->kind === SchemaKind::Object) {
            // A response is an operation-owned envelope, not a reusable schema.
            // /api/v1/user POST -> Responses\Api\V1\User\Post.
            $segments = explode('.', $hint);
            if (count($segments) >= 2 && end($segments) === 'Response') {
                array_pop($segments);
                $verb = (string) end($segments);
                return $this->inlineObjectType(
                    $schema,
                    implode('.', $segments),
                    $files,
                    'Response',
                    $verb,
                );
            }
            return $this->inlineObjectType($schema, $hint, $files, 'Response');
        }
        if ($schema->kind === SchemaKind::AllOf) {
            return $this->inlineAllOfType($schema, $hint, $files, 'Response');
        }
        return $this->typeFor($schema, $hint, $files, 'Response');
    }

    /**
     * The inline error body of a response that gets a model of its own, or null when it has none (a reference to a
     * named model, a binary or raw body, the `default` response, an open map).
     */
    private function inlineErrorSchema(\SDKGenerator\Generator\Contract\ResponseDefinition $response): ?SchemaDefinition
    {
        if ($response->schema === null || $response->status === 'default' || preg_match('/^2(?:[0-9]{2}|XX)$/', $response->status) === 1
            || $this->binaryResponse($response)) {
            return null;
        }
        $schema = $this->effectiveSchema($response->schema);
        if ($schema->kind === SchemaKind::Reference) {
            return null;
        }
        $model = ($schema->kind === SchemaKind::Object && !($schema->properties === [] && $this->hasOpenAdditionalProperties($schema)))
            || $schema->kind === SchemaKind::AllOf;
        return $model ? $schema : null;
    }

    /** Operations that declare the very same inline body for the same status share one model (see errorModelType()). */
    private function errorShapeKey(string $status, SchemaDefinition $schema): string
    {
        return $status . '|' . md5(serialize($schema));
    }

    private function countErrorShapes(ApiContract $contract): void
    {
        foreach ($contract->operations as $operation) {
            foreach ($operation->responses as $response) {
                $schema = $this->inlineErrorSchema($response);
                if ($schema !== null) {
                    $key = $this->errorShapeKey($response->status, $schema);
                    $this->errorShapeUses[$key] = ($this->errorShapeUses[$key] ?? 0) + 1;
                }
            }
        }
    }

    /**
     * The model of an inline error body. A body that two or more operations declare identically for the same status is
     * one class, `Responses\Errors\Status401Response` (a second, different shared body of that status is
     * `Status401Variant2Response`), so a typed 401 is caught with one class and not one per operation. A body only one
     * operation declares keeps the class named after that operation.
     *
     * @param array<string,string> $files
     */
    private function errorModelType(string $status, SchemaDefinition $schema, string $hint, array &$files): string
    {
        $key = $this->errorShapeKey($status, $schema);
        if (($this->errorShapeUses[$key] ?? 0) < 2) {
            return $this->typeFor($schema, $hint, $files, 'Response');
        }
        if (!isset($this->sharedErrorTypes[$key])) {
            $variant = ($this->sharedErrorVariants[$status][$key] ??= count($this->sharedErrorVariants[$status] ?? []) + 1);
            $name = (preg_match('/^[A-Za-z]/', $status) === 1 ? ucfirst(strtolower($status)) : 'Status' . preg_replace('/[^A-Za-z0-9]/', '', $status))
                . ($variant > 1 ? 'Variant' . $variant : '');
            $this->sharedErrorTypes[$key] = $this->typeFor($schema, 'Errors.' . $name, $files, 'Response');
        }
        return $this->sharedErrorTypes[$key];
    }

    /**
     * Derive response types from their structural URL hierarchy.
     * The HTTP verb is a namespace segment, avoiding GET/DELETE or v1/v2
     * collisions without opaque suffixes.
     */
    private function operationResponseHint(OperationDefinition $operation, ?string $status = null): string
    {
        $segments = [];
        foreach (explode('/', trim($operation->path, '/')) as $part) {
            if ($part === '') {
                continue;
            }
            $segments[] = preg_match('/^\{([^{}]+)\}$/D', $part, $match) === 1
                ? 'By' . PhpResourceNameResolver::pascal($match[1])
                : PhpResourceNameResolver::pascal($part);
        }
        $verb = ucfirst(strtolower($operation->method));
        if ($status === null) {
            return implode('.', [...$segments, $verb, 'Response']);
        }
        if (preg_match('/^2(?:[0-9]{2}|XX)$/', $status) === 1) {
            return implode('.', [...$segments, $verb . 'Status' . $status, 'Response']);
        }
        $statusName = preg_match('/^[A-Za-z]/', $status) === 1
            ? ucfirst(strtolower($status))
            : 'Status' . preg_replace('/[^A-Za-z0-9]/', '', $status);
        return implode('.', ['Errors', ...$segments, $verb . $statusName]);
    }

    private function renderCatalog(ApiContract $contract): string
    {
        $routes = [];
        foreach ($contract->operations as $operation) {
            $routes[$operation->operationId] = [
                'method' => $operation->method,
                'path' => $operation->path,
                'parameters' => array_map(static fn ($p): array => [
                    'name' => $p->wireName,
                    'in' => $p->location,
                    'required' => $p->required,
                ], $operation->parameters),
                'requestMediaType' => $operation->requestBody?->mediaType,
                'responses' => array_map(static fn ($r): array => [
                    'status' => $r->status, 'mediaType' => $r->mediaType,
                ], $operation->responses),
            ];
        }
        ksort($routes);
        $literal = PhpLiteral::export($routes);
        return $this->header($this->namespace . '\\Api')
            . "final class OperationCatalog\n{\n"
            . "    public const array ROUTES = $literal;\n"
            . "}\n";
    }

    /** `application/vnd.elife.article-poa+json;version=4` is `ArticlePoa`: the subtype without its vendor tree and suffix. */
    private static function mediaTypeName(string $mediaType): string
    {
        $subtype = strtolower(trim(explode(';', $mediaType, 2)[0]));
        $subtype = substr($subtype, (int) strpos($subtype, '/') + 1);
        $subtype = (string) preg_replace('/\+[a-z0-9.-]+$/', '', $subtype);
        $parts = explode('.', $subtype);
        if (count($parts) > 1 && in_array($parts[0], ['vnd', 'prs', 'x'], true)) {
            $parts = array_slice($parts, count($parts) > 2 ? 2 : 1);
        }
        $name = str_replace(' ', '', ucwords((string) preg_replace('/[^a-z0-9]+/', ' ', implode(' ', $parts))));
        return $name === '' || ctype_digit($name[0]) ? 'Json' . $name : $name;
    }

    /** @param array<string,string> $files */
    private function addFile(array &$files, string $path, string $content): void
    {
        if (isset($files[$path]) && $files[$path] !== $content) {
            throw new InvalidArgumentException("Generated class collision at $path");
        }
        $files[$path] = $content;
    }

    private function checkName(string $value, string $kind): void
    {
        if (preg_match(self::IDENTIFIER, $value) !== 1
            || in_array(strtolower($value), self::PHP_KEYWORDS, true)) {
            throw new InvalidArgumentException("Invalid PHP $kind identifier: $value");
        }
    }

    private function propertyName(string $wireName): string
    {
        $candidate = PhpNameTransliterator::property($wireName);
        $this->checkName($candidate, 'model property');
        return $candidate;
    }

    /**
     * What a collection or map holds, in the PHPDoc of its class, so that static analysis knows the type of each item it gives (without
     * it the runtime's generic base says `mixed`). Only a type that can be written exactly: a scalar or a class.
     */
    private static function extendsDoc(string $base, string $itemType, bool $nullable): string
    {
        if (!in_array($itemType, ['string', 'int', 'float', 'bool'], true) && preg_match('/^\\\\[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $itemType) !== 1) {
            return '';
        }
        return '/** @extends \\' . self::RUNTIME_NAMESPACE . '\\' . $base . '<' . $itemType . ($nullable ? '|null' : '') . "> */\n";
    }

    private function header(string $namespace): string
    {
        return "<?php\n"
            . "declare(strict_types=1);\n\n"
            . "namespace $namespace;\n\n";
    }
}
