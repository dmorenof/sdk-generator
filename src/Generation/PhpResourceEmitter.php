<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Generation;

use SDKGenerator\Generator\Contract\ApiContract;
use SDKGenerator\Generator\Contract\OperationDefinition;
use SDKGenerator\Generator\Contract\SchemaKind;
use InvalidArgumentException;

/** Emits instance clients with inherited execution and typed resource methods. */
final readonly class PhpResourceEmitter
{
    /** Must equal the runtime's Operation::DEFAULTS; a test enforces it. */
    public const OPERATION_DEFAULTS = [
        'security' => [],
        'success' => [200],
        'errors' => [],
        'responseType' => null,
        'schemaNullable' => false,
        'noContentAllowed' => false,
        'validation' => [],
        'serverUrl' => null,
        'querySerialization' => [],
        'requestMediaType' => 'application/json',
        'bodySerialization' => [],
        'bodyParts' => [],
        'responseTypes' => [],
        'pathSerialization' => [],
        'headerSerialization' => [],
        'queryAllowReserved' => [],
        'pathAllowReserved' => [],
        'parameterContent' => [],
        'responseValidation' => [],
        'requestBody' => null,
        'responseMediaType' => 'application/json',
        'errorResponses' => [],
        'responseEncoding' => 'json',
        'responseHeaders' => [],
        'servers' => [],
    ];

    /** @var list<\SDKGenerator\Generator\Contract\SecuritySchemeDefinition> */
    private array $securitySchemes;
    /** @var array<string,array{type:?string,nullable:bool,schemaNullable:bool,noContentAllowed:bool,rules?:array<string,mixed>,byStatus?:array<int|string,array{type:?string,schemaNullable:bool,rules?:array<string,mixed>,mediaType?:string}>}> */
    private array $successTypes;
    /** @var array<string,array<string,?string>> */
    private array $errorTypes;
    /** @var array<string,string> */
    private array $groupOverrides;
    /** @var array<string,array{identifier:?array,payload:?array}> operationId => public arguments */
    private array $requestTypes;
    /** @var list<\SDKGenerator\Generator\Contract\ModelDefinition> */
    private array $formModels;
    /** @var array<string,array<int|string,array{type:?string,schemaNullable:bool,rules?:array<string,mixed>,mediaType?:string}>> */
    private array $errorResponses;
    private ParameterTypes $parameterTypes;

    public function __construct(
        private string $namespace,
        private PhpModelNameResolver $modelNames,
        ResourceContext $context,
    ) {
        $this->securitySchemes = $context->securitySchemes;
        $this->successTypes = $context->successTypes;
        $this->errorTypes = $context->errorTypes;
        $this->groupOverrides = $context->groupOverrides;
        $this->requestTypes = $context->requestTypes;
        $this->formModels = $context->formModels;
        $this->errorResponses = $context->errorResponses;
        $this->parameterTypes = $context->parameterTypes;
    }

    /** @return array<string,string> */
    public function emit(ApiContract $contract): array
    {
        if ($this->groupOverrides !== []) {
            throw new InvalidArgumentException(
                'Grouped API overrides are obsolete: SDK namespaces now follow route segments.'
            );
        }
        $resolved = PhpRouteNameResolver::resolve($contract);
        $root = PhpApiNameResolver::sdkClassFromTitle($contract->title);
        $files = [
            'src/Client.php' => $this->renderConnector($contract),
            'src/Configuration.php' => $this->renderConfiguration($contract),
            "src/$root.php" => $this->renderSdkRoot($contract),
        ];
        $paths = [];
        foreach ($resolved['nodes'] as $node) {
            $segments = $node['segments'];
            $resourcePath = 'src/Resources/' . implode('/', $segments) . '.php';
            $facadePath = 'src/' . implode('/', $segments) . '.php';
            $facadeKey = strtolower($facadePath);
            if (isset($files[$facadePath]) || isset($paths[$facadeKey])) {
                throw new InvalidArgumentException("API route conflicts with reserved class: $facadePath.");
            }
            $paths[$facadeKey] = true;
            $files[$resourcePath] = $this->renderResource($node, $resolved['operationMethods'], $contract->servers[0] ?? null);
            $files[$facadePath] = $this->renderRouteFacade($node, $resolved['operationMethods'], $root);
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    private function renderSdkRoot(ApiContract $contract): string
    {
        $class = PhpApiNameResolver::sdkClassFromTitle($contract->title);
        return $this->header($this->namespace)
            . "abstract class $class\n{\n"
            . "    public static function configure(Configuration \$configuration): void\n"
            . "    {\n        Client::configure(\$configuration);\n    }\n\n"
            . "    protected static function client(): Client\n"
            . "    {\n        return Client::current();\n    }\n"
            . "}\n";
    }

    private function renderConnector(ApiContract $contract): string
    {
        $schemes = [];
        foreach ($this->securitySchemes as $scheme) {
            $schemes[$scheme->name] = [
                'type' => $scheme->type,
                'scheme' => $scheme->scheme,
                'location' => $scheme->location,
                'parameterName' => $scheme->parameterName,
            ] + ($scheme->openIdConnectUrl === null ? [] : ['openIdConnectUrl' => $scheme->openIdConnectUrl]);
        }
        $methods = <<<'PHP'

    private static ?self $currentConnection = null;

    /** Replace the current connection using a snapshot of the configuration. */
    public static function configure(Configuration $configuration): void
    {
        self::$currentConnection = self::connect($configuration);
    }

    public static function current(): self
    {
        return self::$currentConnection ?? throw new \LogicException(
            'Configure the SDK with Client::configure(Configuration) first.',
        );
    }
PHP;

        return $this->header($this->namespace)
            . 'class Client extends \\' . PhpContractEmitter::RUNTIME_NAMESPACE . "\\ApiClient\n{\n"
            . '    protected const array SECURITY_SCHEMES = ' . PhpLiteral::export($schemes) . ";\n"
            . (\SDKGenerator\Generator\Parsing\ServerSupport::isDynamic($contract->serverDefinitions)
                ? '    protected const array SERVERS = ' . PhpLiteral::export(\SDKGenerator\Generator\Parsing\ServerSupport::specs($contract->serverDefinitions)) . ";\n" : '')
            . $methods . "\n}\n";
    }

    private function renderConfiguration(ApiContract $contract): string
    {
        // A relative root server has no origin to default to: the application supplies the base URL it resolves against.
        $root = $contract->servers[0] ?? '';
        $baseUrl = PhpLiteral::export(\SDKGenerator\Generator\Parsing\ServerUrl::isRelative($root) ? '' : $root);
        return $this->header($this->namespace)
            . "final class Configuration extends \\SDKGenerator\\Runtime\\Configuration\n{\n"
            . "    public string \$baseUrl = $baseUrl;\n}\n";
    }

    /**
     * A route has exactly one public static facade that mirrors the URL.
     * All HTTP behavior stays in the reusable instance resource / runtime.
     *
     * @param array{segments:list<string>,operations:list<OperationDefinition>} $node
     * @param array<string,string> $operationMethods
     */
    private function renderRouteFacade(array $node, array $operationMethods, string $root): string
    {
        $segments = $node['segments'];
        $class = end($segments);
        $parent = array_slice($segments, 0, -1);
        $namespace = $this->namespace . ($parent === [] ? '' : '\\' . implode('\\', $parent));
        $resourceClass = '\\' . $this->namespace . '\\Resources\\' . implode('\\', $segments);
        $source = $this->header($namespace) . "final class $class extends \\{$this->namespace}\\$root\n{\n";
        foreach ($node['operations'] as $operation) {
            $method = $operationMethods[$operation->operationId]
                ?? throw new InvalidArgumentException("Missing route method: $operation->operationId");
            $label = str_replace(["\r", "\n", '*/'], [' ', ' ', '* /'],
                strtoupper($operation->method) . ' ' . $operation->path
                    . ' [operationId: ' . $operation->operationId . ']');
            $source .= "    /** $label */\n";
            $source .= $this->renderOperation($operation, $method, $resourceClass, $method, true);
        }
        return $source . "}\n";
    }

    /**
     * @param array{segments:list<string>,operations:list<OperationDefinition>} $node
     * @param array<string,string> $operationMethods
     */
    private function renderResource(array $node, array $operationMethods, ?string $rootServer): string
    {
        $segments = $node['segments'];
        $class = end($segments);
        $parent = array_slice($segments, 0, -1);
        $namespace = $this->namespace . '\\Resources'
            . ($parent === [] ? '' : '\\' . implode('\\', $parent));
        $source = $this->header($namespace)
            . "final class $class extends \\{$this->namespace}\\Client\n{\n";
        foreach ($node['operations'] as $operation) {
            $method = $operationMethods[$operation->operationId]
                ?? throw new InvalidArgumentException("Missing route method: $operation->operationId");
            $serverUrl = null;
            $servers = [];
            if ($operation->serverSource !== 'root' && \SDKGenerator\Generator\Parsing\ServerSupport::isDynamic($operation->serverDefinitions)) {
                $servers = \SDKGenerator\Generator\Parsing\ServerSupport::specs($operation->serverDefinitions);
            } elseif ($operation->serverSource !== 'root') {
                $selected = $operation->servers[0] ?? null;
                if ($selected === null || !\SDKGenerator\Generator\Parsing\ServerUrl::isSupported($selected)) {
                    throw new InvalidArgumentException("Unsupported operation server at $operation->operationId: only expanded HTTP(S) or relative path servers are executable.");
                }
                // Equivalent root declarations still follow the configured client baseUrl.
                if ($rootServer === null || !\SDKGenerator\Generator\Parsing\ServerUrl::same(rtrim($selected, '/'), rtrim($rootServer, '/'))) {
                    $serverUrl = \SDKGenerator\Generator\Parsing\ServerUrl::isRelative($selected) ? $selected : rtrim($selected, '/');
                }
            }
            $source .= $this->renderOperation($operation, $method, serverUrl: $serverUrl, servers: $servers);
        }
        return $source . "}\n";
    }

    private function renderOperation(OperationDefinition $operation, string $method, ?string $resourceClass = null, ?string $resourceMethod = null, bool $grouped = false, ?string $serverUrl = null, array $servers = []): string
    {
        $signature = $this->requestTypes[$operation->operationId]
            ?? throw new InvalidArgumentException("Missing operation signature: $operation->operationId");
        $identifier = $signature['identifier'];
        $payload = $signature['payload'];
        $nativeBody = $operation->requestBody !== null && !in_array($operation->requestBody->mediaType,
            [\SDKGenerator\Generator\Parsing\FormSupport::MEDIA, \SDKGenerator\Generator\Parsing\FormSupport::MULTIPART], true);
        $arguments = [];
        $forward = [];
        if ($identifier !== null) {
            $arguments[] = $identifier['type'] . ' $' . $identifier['name'];
            $forward[] = '$' . $identifier['name'];
        }
        if ($payload !== null) {
            $parameterName = $payload['kind'] === 'dto' ? 'params' : 'payload';
            $arguments[] = PhpParameterTypeResolver::nullableType($payload['type'], !$payload['required']) . ' $' . $parameterName
                . ($payload['required'] ? '' : ' = null');
            $forward[] = '$' . $parameterName;
        }
        $success = $this->successTypes[$operation->operationId]
            ?? throw new InvalidArgumentException("Missing success response metadata at $operation->operationId");
        $streamed = $success['stream'] ?? false;
        $returns = $streamed || $success['type'] !== null;
        $returnType = $streamed ? '\\Generator' : ($success['type'] ?? 'void');
        if ($success['nullable'] && $success['type'] !== null) {
            $returnType = PhpParameterTypeResolver::nullableType($returnType, true);
        }
        if ($resourceClass !== null) {
            $connector = $grouped ? 'self::client()'
                : ($resourceMethod === null ? 'StaticClient::client()' : 'Client::current()');
            $call = ($grouped ? '' : '\\' . $this->namespace . '\\') . $connector . '->resource('
                . $resourceClass . '::class)->' . ($resourceMethod ?? $method)
                . '(' . implode(', ', $forward) . ')';
            $omission = '';
            if ($nativeBody && $payload !== null && $payload['kind'] === 'body' && !$payload['required']) {
                $absentCall = substr($call, 0, strrpos($call, '(')) . '(' . implode(', ', array_slice($forward, 0, -1)) . ')';
                $omission = '        if (func_num_args() <= ' . ($identifier === null ? '0' : '1') . ") {\n"
                    . (!$returns ? "            $absentCall;\n            return;\n" : "            return $absentCall;\n") . "        }\n";
            }
            $docTags = [];
            if ($payload !== null && PhpDoc::hasArray($payload['type'])) { $docTags[] = '@param ' . PhpDoc::type(PhpParameterTypeResolver::nullableType($payload['type'], !$payload['required'])) . ' $payload'; }
            if ($streamed) { $docTags[] = '@return ' . self::streamDoc($success); }
            elseif (PhpDoc::hasArray($returnType)) { $docTags[] = '@return ' . PhpDoc::type($returnType); }
            return PhpDoc::render($operation->annotations, $docTags) . "    public static function $method(" . implode(', ', $arguments) . "): $returnType\n    {\n" . $omission
                . (!$returns ? "        $call;\n" : "        return $call;\n")
                . "    }\n\n";
        }

        $validation = [];
        $querySerialization = [];
        $queryAllowReserved = [];
        $pathAllowReserved = [];
        $parameterContent = [];
        $pathSerialization = [];
        $headerSerialization = [];
        $bodySerialization = [];
        $bodyParts = [];
        if ($operation->requestBody?->mediaType === \SDKGenerator\Generator\Parsing\FormSupport::MEDIA) {
            $bodySerialization = \SDKGenerator\Generator\Parsing\FormSupport::formats($operation->requestBody, $this->formModels);
            if ($bodySerialization === null) {
                throw new InvalidArgumentException("Unsupported form body schema or encoding at $operation->operationId.");
            }
        }
        if ($operation->requestBody?->mediaType === \SDKGenerator\Generator\Parsing\FormSupport::MULTIPART) {
            $bodyParts = \SDKGenerator\Generator\Parsing\FormSupport::parts($operation->requestBody, $this->formModels);
            if ($bodyParts === null) {
                throw new InvalidArgumentException("Unsupported multipart body schema or encoding at $operation->operationId.");
            }
        }
        foreach ($operation->parameters as $parameter) {
            if ($parameter->location === 'query' && $parameter->serialization->allowReserved === true) {
                $queryAllowReserved[] = $parameter->wireName;
            }
            if ($parameter->location === 'path' && $parameter->serialization->allowReserved === true) {
                $pathAllowReserved[] = $parameter->wireName;
            }
            $objectType = $this->parameterTypes->objects[$operation->operationId][$parameter->location][$parameter->wireName] ?? null;
            if ($parameter->content !== []) {
                $parameterContent[$parameter->location][$parameter->wireName] = strtolower($parameter->content[0]->mediaType);
                if ($parameter->location === 'path' && $objectType === null) {
                    $resolved = PhpParameterTypeResolver::resolve($parameter->schema, $operation->operationId . '.' . $parameter->wireName, false, $this->formModels);
                    $rules = $resolved['validation'] ?? $parameter->schema->validation;
                    if ($resolved['enumValues'] !== [] && !isset($this->parameterTypes->enums[$operation->operationId]['path'][$parameter->wireName])) { $rules['enum'] = $resolved['enumValues']; }
                    if ($rules !== []) { $validation[$parameter->wireName] = $rules; }
                }
                continue;
            }
            if ($objectType !== null) {
                $format = \SDKGenerator\Generator\Parsing\QueryObjectSupport::format($parameter->serialization, $parameter->location, $parameter, $this->formModels);
                if ($format === null) { throw new InvalidArgumentException("Unsupported object parameter at $operation->operationId.$parameter->wireName."); }
                if ($parameter->location === 'query') {
                    $querySerialization[$parameter->wireName] = $format;
                } elseif ($parameter->location === 'path') {
                    $pathSerialization[$parameter->wireName] = $format;
                } else {
                    $headerSerialization[$parameter->wireName] = $format;
                }
                continue;
            }
            if ($parameter->location === 'query') {
                $resolved = PhpParameterTypeResolver::resolve($parameter->schema, $operation->operationId . '.' . $parameter->wireName, true, $this->formModels);
                if ($resolved['type'] === 'array') {
                    $format = \SDKGenerator\Generator\Parsing\QueryArraySupport::format($parameter->serialization);
                    if ($format === null || $parameter->content !== []) {
                        throw new InvalidArgumentException("Unsupported query array serialization at $operation->operationId.$parameter->wireName.");
                    }
                    $querySerialization[$parameter->wireName] = $format;
                }
            }
            if (!in_array($parameter->location, ['path', 'header'], true)) {
                continue;
            }
            $resolved = PhpParameterTypeResolver::resolve(
                $parameter->schema, $operation->operationId . '.' . $parameter->wireName, true, $this->formModels,
            );
            if ($resolved['type'] === 'array') {
                if ($parameter->location === 'path') {
                    $pathSerialization[$parameter->wireName] = \SDKGenerator\Generator\Parsing\QueryArraySupport::format($parameter->serialization, 'path')
                        ?? throw new InvalidArgumentException('Unsupported path list style.');
                } else {
                    $headerSerialization[$parameter->wireName] = \SDKGenerator\Generator\Parsing\QueryArraySupport::format($parameter->serialization, 'header')
                        ?? throw new InvalidArgumentException('Unsupported header list format.');
                }
            }
            if ($parameter->location !== 'path') {
                continue;
            }
            if ($resolved['type'] !== 'array') {
                $pathFormat = \SDKGenerator\Generator\Parsing\QueryArraySupport::pathFormat($parameter->serialization, 'scalar');
                if ($pathFormat !== null) {
                    $pathSerialization[$parameter->wireName] = $pathFormat;
                }
            }
            $rules = $resolved['validation'] ?? $parameter->schema->validation;
            if ($resolved['enumValues'] !== [] && !isset($this->parameterTypes->enums[$operation->operationId][$parameter->location][$parameter->wireName])) {
                $rules['enum'] = $resolved['enumValues'];
            }
            if ($rules !== []) {
                $validation[$parameter->wireName] = $rules;
            }
        }
        $successStatuses = array_values(array_map(
            static fn ($response): int|string => ctype_digit($response->status) ? (int) $response->status : $response->status,
            array_filter($operation->responses, static fn ($response): bool =>
                $response->status === 'default' || preg_match('/^2(?:[0-9]{2}|XX)$/', $response->status) === 1),
        ));
        $metadata = [
            'method' => strtoupper($operation->method),
            'path' => $operation->path,
            'security' => $operation->securityRequirements,
            'success' => $successStatuses,
            'errors' => $this->errorTypes[$operation->operationId] ?? [],
            'errorResponses' => $this->errorResponses[$operation->operationId] ?? [],
            'responseType' => isset($success['byStatus']) ? null : $success['type'],
            'responseTypes' => $success['byStatus'] ?? [],
            'responseValidation' => $success['rules'] ?? [],
            'responseMediaType' => $success['mediaType'] ?? 'application/json',
            'responseEncoding' => $success['encoding'] ?? 'json',
            'responseHeaders' => \SDKGenerator\Generator\Parsing\ResponseHeaderSupport::forResponses($operation->responses),
            'schemaNullable' => $success['schemaNullable'],
            'noContentAllowed' => $success['noContentAllowed'],
            'validation' => $validation,
            'serverUrl' => $serverUrl,
            'servers' => $servers,
            'querySerialization' => $querySerialization,
            'queryAllowReserved' => $queryAllowReserved,
            'pathAllowReserved' => $pathAllowReserved,
            'parameterContent' => $parameterContent,
            'pathSerialization' => $pathSerialization,
            'headerSerialization' => $headerSerialization,
            'requestMediaType' => in_array($operation->requestBody?->mediaType, [\SDKGenerator\Generator\Parsing\FormSupport::MEDIA, \SDKGenerator\Generator\Parsing\FormSupport::MULTIPART], true)
                ? $operation->requestBody->mediaType : 'application/json',
            'bodySerialization' => $bodySerialization,
            'bodyParts' => $bodyParts,
        ];
        if ($nativeBody) {
            $body = $operation->requestBody;
            $schema = \SDKGenerator\Generator\Parsing\SchemaReferences::resolve($body->schema, $this->formModels);
            $rules = $schema->validation;
            if ($schema->pattern !== null) { $rules['pattern'] = $schema->pattern; }
            if ($schema->enumValues !== []) { $rules['enum'] = $schema->enumValues; }
            $bodyType = $payload['kind'] === 'body' ? $payload['type'] : null;
            // Combined parameter DTOs expose the generated type on their body property.
            if ($bodyType === null) {
                $bodyType = $signature['bodyType'] ?? throw new InvalidArgumentException('Missing native body type.');
            }
            $nullable = $schema->nullable || $schema->kind === SchemaKind::Null || str_contains($bodyType, '|null') || $bodyType === 'mixed';
            $metadata['requestBody'] = ['type' => ltrim($bodyType, '?'), 'nullable' => $nullable, 'required' => $body->required, 'rules' => $rules];
            $metadata['requestMediaType'] = $body->mediaType;
            if (\SDKGenerator\Generator\Parsing\RawMediaSupport::rawMedia($body->mediaType)) {
                $binaryBody = $schema->format === 'binary';
                $metadata['requestBody']['encoding'] = $binaryBody ? 'binary' : 'text';
                if ($binaryBody) { $metadata['requestBody']['type'] = 'stream'; }
            }
        }
        foreach (self::OPERATION_DEFAULTS as $key => $default) {
            if (($metadata[$key] ?? $default) === $default) {
                unset($metadata[$key]);
            }
        }
        $constant = strtoupper(preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $method));
        $source = '    private const array ' . $constant . ' = ' . PhpLiteral::export($metadata, 1) . ";\n\n";
        $path = $identifier === null ? null : ($identifier['kind'] === 'scalar'
            ? 'path: [' . var_export($identifier['wireName'], true) . ' => $' . $identifier['name'] . ']'
            : 'path: $' . $identifier['name']);
        $built = 'self::operation(self::' . $constant . ')'; // built once per class and route by the runtime
        if ($nativeBody && $payload !== null && $payload['kind'] === 'body') {
            $call = '$this->executeBody(' . implode(', ', array_filter([$built, '$payload', $path])) . ')';
            if (!$operation->requestBody->required) {
                // An optional body is left out when the caller passes no argument for it.
                $omitted = '$this->executeArguments(' . implode(', ', array_filter([$built, $path])) . ')';
                $call = 'func_num_args() > ' . ($identifier === null ? '0' : '1') . ' ? ' . $call . ' : ' . $omitted;
            }
        } elseif ($identifier === null && $payload === null) {
            $call = '$this->executeOperation(' . $built . ')';
        } else {
            $parts = array_filter([$built, $path]);
            if ($payload !== null) {
                $parts[] = $payload['kind'] === 'body' ? 'body: $payload' : 'parameters: $params';
            }
            $call = '$this->executeArguments(' . implode(', ', $parts) . ')';
        }
        $docTags = [];
        if ($streamed) { $docTags[] = '@return ' . self::streamDoc($success); }
        elseif (PhpDoc::hasArray($returnType)) { $docTags[] = '@return ' . PhpDoc::type($returnType); }
        if ($payload !== null && PhpDoc::hasArray($payload['type'])) { $docTags[] = '@param ' . PhpDoc::type(PhpParameterTypeResolver::nullableType($payload['type'], !$payload['required'])) . ' $payload'; }
        $source .= PhpDoc::render($operation->annotations, $docTags);
        $source .= "    public function $method(" . implode(', ', $arguments) . "): $returnType\n    {\n";
        $resultType = $streamed ? self::streamDoc($success) : (ltrim($returnType, '?') === 'array' ? 'list<mixed>' . (str_starts_with($returnType, '?') ? '|null' : '') : $returnType);
        $source .= !$returns
            ? "        $call;\n        return;\n"
            : "        /** @var $resultType \$result */\n        \$result = $call;\n        return \$result;\n";
        return $source . "    }\n\n";
    }

    /**
     * What a streamed response yields: the declared item type, or a ServerSentEvent for event streams (which carry the item in `item`).
     *
     * @param array{type: ?string, encoding?: string} $success
     */
    private static function streamDoc(array $success): string
    {
        $event = '\\' . PhpContractEmitter::RUNTIME_NAMESPACE . '\\Streaming\\ServerSentEvent';
        return '\\Generator<int, ' . (($success['encoding'] ?? '') === 'sse' || $success['type'] === null ? $event : PhpDoc::type($success['type'])) . '>';
    }

    private function header(string $namespace): string
    {
        return "<?php\n"
            . "declare(strict_types=1);\n\n"
            . "namespace $namespace;\n\n";
    }
}
