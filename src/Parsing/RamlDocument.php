<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Parsing;

use InvalidArgumentException;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads a RAML document (1.0, and 0.8) and writes the OpenAPI 3.1 document it describes, so the rest of the generator
 * runs unchanged. RAML is a contract, like OpenAPI, so most of it maps one to one; what has no equivalent or had to be
 * read in a particular way is reported by {@see notes()} and documented in docs/RAML.md:
 * - `!include` reads files next to the document (never outside its folder); `uses` reads libraries;
 * - traits and resource types are applied (with their parameters and `<<name | !function>>`) before the conversion;
 * - RAML types become JSON Schema: named types are components, `Book[]` an array, `A | nil` nullable, `type: Parent` with
 *   properties an `allOf`, and a property is required unless its name ends in `?` or it says `required: false`;
 * - JSON schemas (inline or included) are kept, with their `definitions` moved to the components; XML schemas are text;
 * - security schemes become OpenAPI ones where OpenAPI has them (OAuth 2.0, Basic, an API key described by one header
 *   or query parameter); OAuth 1.0 and Digest have none: the operations are generated without them.
 */
final class RamlDocument
{
    private const array METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];
    private const array SCALARS = ['string', 'number', 'integer', 'boolean', 'date-only', 'time-only', 'datetime-only', 'datetime', 'date', 'file', 'nil', 'any', 'object', 'array'];
    /** Keys of a type declaration that only document it. */
    private const array DOCUMENTATION = ['displayName', 'description', 'example', 'examples', 'usage', 'xml', 'facets', 'required', 'repeat'];

    private string $root = '';
    private string $version = '1.0';
    /** @var list<string> */
    private array $notes = [];
    /** @var array<string, array{decl: mixed, scope: string}> qualified name => declaration */
    private array $types = [];
    /** @var array<string, array{decl: mixed, scope: string}> */
    private array $traits = [];
    /** @var array<string, array{decl: mixed, scope: string}> */
    private array $resourceTypes = [];
    /** @var array<string, array{decl: mixed, scope: string}> */
    private array $securitySchemes = [];
    /** @var array<string, string> qualified type name => component name */
    private array $componentNames = [];
    /** @var array<string, mixed> component name => schema */
    private array $components = [];
    /** @var array<string, true> */
    private array $converting = [];
    /** @var array<string, mixed> scheme name => OpenAPI security scheme, or false when it has no equivalent */
    private array $schemes = [];
    /** @var list<string> */
    private array $mediaTypes = ['application/json'];
    /** @var array<string, array<string, mixed>> */
    private array $paths = [];
    /** @var array<mixed> the JSON schema being read */
    private array $jsonRoot = [];
    private string $jsonOwner = '';
    /** @var array<string, true> pointers a `$ref` of that JSON schema names */
    private array $jsonTargets = [];
    /** @var array<string, string> pointer => component, for that JSON schema */
    private array $jsonLifted = [];
    /** @var array<string, string> converted schema (JSON) => component, for every JSON schema of the document */
    /** @var list<array{property: string, decl: array<mixed>}> type declarations with a `discriminator` */
    private array $discriminated = [];
    /** @var array<string, true> components made from a place a JSON schema `$ref` points to */
    private array $lifted = [];
    /** @var array<string, string> a lifted component found equal to another one => that one */
    private array $renamed = [];

    public static function matches(string $source): bool
    {
        return preg_match('/^\xEF?\xBB?\xBF?\s*#%RAML[ \t]+(0\.8|1\.0)\b/', $source) === 1;
    }

    /**
     * What the conversion had to read in a particular way or leave out, one sentence each.
     * @return list<string>
     */
    public function notes(): array
    {
        return array_values(array_unique($this->notes));
    }

    /**
     * @param string $source the RAML text
     * @param string|null $path where it was read from: `!include` and `uses` are read relative to it, and never outside its folder
     * @return array<string, mixed> an OpenAPI 3.1 document
     */
    public function toOpenApi(string $source, ?string $path = null): array
    {
        if (preg_match('/^\xEF?\xBB?\xBF?\s*#%RAML[ \t]+(0\.8|1\.0)[ \t]*(\S*)/', $source, $match) !== 1) {
            throw new InvalidArgumentException('Not a RAML document: the first line must be `#%RAML 1.0` or `#%RAML 0.8`.');
        }
        if ($match[2] !== '' && $match[2] !== 'Overlay' && $match[2] !== 'Extension') {
            throw new InvalidArgumentException("A RAML $match[2] fragment is not an API: pass the document that includes it.");
        }
        $this->version = $match[1];
        $this->root = $path !== null ? (string) realpath(dirname($path)) : '';
        $this->notes = $this->types = $this->traits = $this->resourceTypes = $this->securitySchemes = [];
        $this->componentNames = $this->components = $this->converting = $this->schemes = $this->paths = [];
        $this->lifted = $this->renamed = $this->discriminated = [];

        $api = $this->load($source, $this->root);
        if (!is_array($api)) {
            throw new InvalidArgumentException('A RAML document must be a map.');
        }
        // An overlay or extension is the API it extends with its own nodes on top.
        for ($depth = 0; is_string($api['extends'] ?? null) && $depth < 10; $depth++) {
            $master = $this->include($api['extends'], $this->root);
            unset($api['extends']);
            $api = is_array($master) ? self::override($master, $api) : $api;
        }
        $this->declarations($api, '', $this->root);
        $media = $api['mediaType'] ?? null;
        if (is_string($media) || is_array($media)) {
            $this->mediaTypes = array_values(array_map('strval', (array) $media));
        }

        $info = ['title' => self::text($api['title'] ?? null) ?? 'RAML API', 'version' => self::text($api['version'] ?? null) ?? '1.0.0'];
        $description = self::text($api['description'] ?? null);
        if ($description !== null) {
            $info['description'] = $description;
        }
        $document = ['openapi' => '3.1.0', 'info' => $info];
        $server = $this->server($api);
        if ($server !== null) {
            $document['servers'] = [$server];
        }
        foreach (array_keys($this->securitySchemes) as $name) {
            $this->scheme($name);
        }
        $security = $this->securedBy($api['securedBy'] ?? null);
        if ($security !== null && $security !== []) {
            $document['security'] = $security;
        }
        $this->resources($api, '', [], '');

        $document['paths'] = $this->paths === [] ? new \stdClass() : $this->paths;
        $schemes = array_filter($this->schemes, static fn (mixed $scheme): bool => $scheme !== false);
        // Every named type is converted, so a type only the examples use still documents the API.
        foreach (array_keys($this->types) as $name) {
            $this->reference($name);
        }
        $this->discriminators();
        $this->mergeLifted();
        if ($this->renamed !== []) {
            $document = $this->renameReferences($document);
            $this->components = $this->renameReferences($this->components);
        }
        if ($this->components !== []) {
            ksort($this->components);
            $document['components']['schemas'] = $this->components;
        }
        if ($schemes !== []) {
            ksort($schemes);
            $document['components']['securitySchemes'] = $schemes;
        }
        return $document;
    }

    // ---------------------------------------------------------------- files

    /** Parse YAML, then read every `!include` relative to $directory. */
    private function load(string $source, string $directory): mixed
    {
        try {
            $value = Yaml::parse($source, Yaml::PARSE_CUSTOM_TAGS);
        } catch (\Symfony\Component\Yaml\Exception\ParseException $exception) {
            // A fragment whose body is indented under its `#%RAML` line is read as if it were not, as RAML tools do.
            $lines = preg_split('/\R/', $source) ?: [];
            preg_match_all('/^( +)\S/m', implode("\n", array_slice($lines, 1)), $indents);
            $indent = $indents[1] === [] ? 0 : min(array_map('strlen', $indents[1]));
            $dedented = $indent === 0 ? null : preg_replace('/^ {1,' . $indent . '}/m', '', $source);
            try {
                $value = $dedented === null ? throw $exception : Yaml::parse($dedented, Yaml::PARSE_CUSTOM_TAGS);
            } catch (\Symfony\Component\Yaml\Exception\ParseException) {
                throw new InvalidArgumentException('RAML is not valid YAML: ' . $exception->getMessage(), 0, $exception);
            }
        }
        return $this->includes($value, $directory);
    }

    private function includes(mixed $value, string $directory): mixed
    {
        if ($value instanceof TaggedValue) {
            if ($value->getTag() !== 'include') {
                return $this->includes($value->getValue(), $directory);
            }
            return $this->include(trim((string) $value->getValue()), $directory);
        }
        if (is_array($value)) {
            foreach ($value as $key => $child) {
                $value[$key] = $this->includes($child, $directory);
            }
        }
        return $value;
    }

    private function include(string $file, string $directory): mixed
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $file) === 1) {
            $this->notes[] = "`!include $file` is remote and is not read; save it next to the document.";
            return null;
        }
        if ($this->root === '') {
            throw new InvalidArgumentException("`!include $file` needs the document's path to be read.");
        }
        $path = realpath($directory . '/' . preg_replace('/#.*$/', '', $file)); // `schema.xsd#City`: the whole file
        if ($path === false || !is_file($path)) {
            throw new InvalidArgumentException("`!include $file`: the file does not exist.");
        }
        if (!str_starts_with($path, $this->root . DIRECTORY_SEPARATOR)) {
            throw new InvalidArgumentException("`!include $file` is outside the document's folder.");
        }
        $text = (string) file_get_contents($path);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($extension, ['raml', 'yaml', 'yml'], true)) {
            $value = $this->load($text, dirname($path));
            if (is_array($value)) {
                unset($value['usage']);
                // A trait or resource type fragment may use libraries of its own, named as it names them.
                if (isset($value['uses']) && preg_match('/^\xEF?\xBB?\xBF?\s*#%RAML[ \t]+1\.0[ \t]+Library\b/', $text) !== 1) {
                    $this->declarations(['uses' => $value['uses']], '', dirname($path));
                    unset($value['uses']);
                }
            }
            return $value;
        }
        return $text;
    }

    /**
     * Register the types, traits, resource types and security schemes of the document or of a library (`uses`), by
     * their qualified name (`Book`, `shapes.Book`).
     * @param array<mixed> $api
     */
    private function declarations(array $api, string $scope, string $directory): void
    {
        foreach (self::entries($api['uses'] ?? []) as $alias => $file) {
            $library = is_array($file) ? $file : $this->include((string) $file, $directory);
            if (is_array($library)) {
                $this->declarations($library, $scope . $alias . '.', is_array($file) ? $directory : dirname((string) realpath($directory . '/' . $file)));
            }
        }
        foreach ([...self::entries($api['schemas'] ?? []), ...self::entries($api['types'] ?? [])] as $name => $decl) {
            $this->types[$scope . $name] = ['decl' => $decl, 'scope' => $scope];
        }
        foreach (self::entries($api['traits'] ?? []) as $name => $decl) {
            $this->traits[$scope . $name] = ['decl' => $decl, 'scope' => $scope];
        }
        foreach (self::entries($api['resourceTypes'] ?? []) as $name => $decl) {
            $this->resourceTypes[$scope . $name] = ['decl' => $decl, 'scope' => $scope];
        }
        foreach (self::entries($api['securitySchemes'] ?? []) as $name => $decl) {
            $this->securitySchemes[$scope . $name] = ['decl' => $decl, 'scope' => $scope];
        }
    }

    /**
     * A RAML map, or the list of one-entry maps RAML 0.8 writes, as one map.
     * @return array<string, mixed>
     */
    private static function entries(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        if (!array_is_list($value)) {
            return array_combine(array_map('strval', array_keys($value)), array_values($value));
        }
        $entries = [];
        foreach ($value as $entry) {
            if (is_array($entry)) {
                foreach ($entry as $key => $child) {
                    $entries[(string) $key] = $child;
                }
            }
        }
        return $entries;
    }

    /** @param array<string, array{decl: mixed, scope: string}> $registry */
    private static function find(array $registry, string $name, string $scope): ?string
    {
        foreach ([$scope . $name, $name] as $candidate) {
            if (isset($registry[$candidate])) {
                return $candidate;
            }
        }
        // A trait or resource type from a library names its library's types as that library does (`typ.Book`), even once
        // applied to a resource of the document: find the declaration through any library.
        $matches = array_filter(array_keys($registry), static fn (string $key): bool => str_ends_with($key, '.' . $name));
        usort($matches, static fn (string $left, string $right): int => strlen($left) <=> strlen($right));
        return $matches[0] ?? null;
    }

    // ---------------------------------------------------------------- servers and security

    /**
     * @param array<mixed> $api
     * @return array<string, mixed>|null
     */
    private function server(array $api): ?array
    {
        $base = $api['baseUri'] ?? null;
        if (is_array($base)) {
            $base = $base['value'] ?? null;
        }
        if (!is_string($base) || trim($base) === '') {
            $this->notes[] = 'The document has no baseUri; pass --server=https://host.';
            return null;
        }
        $url = str_replace('{version}', (string) (self::text($api['version'] ?? null) ?? ''), trim($base));
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) !== 1) {
            $protocols = array_map('strtolower', array_map('strval', (array) ($api['protocols'] ?? ['HTTPS'])));
            $url = (in_array('https', $protocols, true) ? 'https' : ($protocols[0] ?? 'https')) . '://' . ltrim($url, '/');
        } elseif (str_starts_with(strtolower($url), 'http://') && in_array('HTTPS', array_map('strtoupper', array_map('strval', (array) ($api['protocols'] ?? []))), true)) {
            $url = 'https://' . substr($url, 7);
        }
        $server = ['url' => rtrim($url, '/')];
        $parameters = self::entries($api['baseUriParameters'] ?? []);
        preg_match_all('/\{([^{}]+)}/', $url, $names);
        foreach ($names[1] as $name) {
            $decl = is_array($parameters[$name] ?? null) ? $parameters[$name] : [];
            $variable = [];
            $enum = is_array($decl['enum'] ?? null) ? array_map('strval', $decl['enum']) : [];
            $default = $decl['default'] ?? ($enum[0] ?? null);
            if ($default === null) {
                $this->notes[] = "The server variable `$name` has no default; pass --server=https://host.";
                return null;
            }
            $variable['default'] = (string) $default;
            if ($enum !== []) {
                $variable['enum'] = $enum;
            }
            $description = self::text($decl['description'] ?? null);
            if ($description !== null) {
                $variable['description'] = $description;
            }
            $server['variables'][$name] = $variable;
        }
        return $server;
    }

    /** Convert one security scheme, once; false when OpenAPI has no equivalent. */
    private function scheme(string $name): mixed
    {
        if (array_key_exists($name, $this->schemes)) {
            return $this->schemes[$name];
        }
        $decl = $this->securitySchemes[$name]['decl'] ?? [];
        $decl = is_array($decl) ? $decl : [];
        $type = (string) ($decl['type'] ?? '');
        $settings = is_array($decl['settings'] ?? null) ? $decl['settings'] : [];
        $described = is_array($decl['describedBy'] ?? null) ? $decl['describedBy'] : [];
        $scheme = false;
        switch ($type) {
            case 'OAuth 2.0':
                $scopes = [];
                foreach ((array) ($settings['scopes'] ?? []) as $scope) {
                    $scopes[(string) $scope] = '';
                }
                $scopes = $scopes === [] ? new \stdClass() : $scopes;
                $flows = [];
                $authorization = is_string($settings['authorizationUri'] ?? null) ? $settings['authorizationUri'] : null;
                $token = is_string($settings['accessTokenUri'] ?? null) ? $settings['accessTokenUri'] : null;
                foreach ((array) ($settings['authorizationGrants'] ?? []) as $grant) {
                    $grant = (string) $grant;
                    if (in_array($grant, ['authorization_code', 'code'], true) && $authorization !== null && $token !== null) {
                        $flows['authorizationCode'] = ['authorizationUrl' => $authorization, 'tokenUrl' => $token, 'scopes' => $scopes];
                    } elseif ($grant === 'client_credentials' && $token !== null) {
                        $flows['clientCredentials'] = ['tokenUrl' => $token, 'scopes' => $scopes];
                    } elseif ($grant === 'password' && $token !== null) {
                        $flows['password'] = ['tokenUrl' => $token, 'scopes' => $scopes];
                    } elseif (in_array($grant, ['implicit', 'token'], true) && $authorization !== null) {
                        $flows['implicit'] = ['authorizationUrl' => $authorization, 'scopes' => $scopes];
                    }
                }
                if ($flows === []) {
                    $this->notes[] = "Security scheme `$name`: no OAuth 2.0 grant OpenAPI describes; it is declared as a bearer token you supply.";
                    $scheme = ['type' => 'http', 'scheme' => 'bearer'];
                } else {
                    $scheme = ['type' => 'oauth2', 'flows' => $flows];
                }
                break;
            case 'Basic Authentication':
                $scheme = ['type' => 'http', 'scheme' => 'basic'];
                break;
            default:
                $headers = self::entries($described['headers'] ?? []);
                $query = self::entries($described['queryParameters'] ?? []);
                if (count($headers) + count($query) === 1) {
                    $parameter = (string) array_key_first($headers !== [] ? $headers : $query);
                    $parameter = rtrim($parameter, '?');
                    $scheme = strtolower($parameter) === 'authorization' && $headers !== []
                        ? ['type' => 'http', 'scheme' => 'bearer']
                        : ['type' => 'apiKey', 'in' => $headers !== [] ? 'header' : 'query', 'name' => $parameter];
                } else {
                    $this->notes[] = "Security scheme `$name` ($type) has no OpenAPI equivalent; the operations that use it are generated without it.";
                }
        }
        if ($scheme !== false) {
            $description = self::text($decl['description'] ?? null);
            if ($description !== null) {
                $scheme['description'] = $description;
            }
        }
        return $this->schemes[$name] = $scheme;
    }

    /** @return list<array<string, list<string>>|\stdClass>|null null when nothing is said */
    private function securedBy(mixed $securedBy, string $scope = ''): ?array
    {
        if ($securedBy === null) {
            return null;
        }
        $requirements = [];
        foreach (is_array($securedBy) && array_is_list($securedBy) ? $securedBy : [$securedBy] as $entry) {
            if ($entry === null) {
                $requirements[] = new \stdClass(); // anonymous access allowed
                continue;
            }
            $scopes = [];
            if (is_array($entry)) {
                $name = (string) array_key_first($entry);
                $scopes = array_map('strval', (array) ($entry[$name]['scopes'] ?? []));
            } else {
                $name = (string) $entry;
            }
            $qualified = self::find($this->securitySchemes, $name, $scope);
            if ($qualified === null) {
                $this->notes[] = "securedBy names `$name`, which is not a declared security scheme; it is left out.";
                continue;
            }
            if ($this->scheme($qualified) !== false) {
                $requirements[] = [$qualified => $scopes];
            }
        }
        return $requirements;
    }

    // ---------------------------------------------------------------- resources

    /**
     * @param array<mixed> $node the document or a resource
     * @param array<string, mixed> $uriParameters declared by the enclosing resources
     */
    private function resources(array $node, string $prefix, array $uriParameters, string $scope): void
    {
        foreach ($node as $key => $resource) {
            $key = (string) $key;
            if (!str_starts_with($key, '/')) {
                continue;
            }
            $path = $prefix . str_replace('{mediaTypeExtension}', '', $key);
            $resource = is_array($resource) ? $resource : [];
            $resource = $this->applyResourceType($resource, $path, $scope);
            $parameters = $uriParameters;
            foreach (self::entries($resource['uriParameters'] ?? []) as $name => $decl) {
                $parameters[rtrim($name, '?')] = $decl;
            }
            foreach (self::METHODS as $method) {
                if (array_key_exists($method, $resource)) {
                    $this->operation($method, is_array($resource[$method]) ? $resource[$method] : [], $resource, $path, $parameters, $scope);
                }
            }
            $this->resources($resource, $path, $parameters, $scope);
        }
    }

    /**
     * @param array<mixed> $resource
     * @return array<mixed> the resource with its type (and that type's own type) merged in
     */
    private function applyResourceType(array $resource, string $path, string $scope, int $depth = 0): array
    {
        $type = $resource['type'] ?? null;
        if ($type === null || $depth > 10) {
            return $resource;
        }
        unset($resource['type']);
        [$name, $parameters] = is_array($type) ? [(string) array_key_first($type), (array) ($type[array_key_first($type)] ?? [])] : [(string) $type, []];
        $qualified = self::find($this->resourceTypes, $name, $scope);
        if ($qualified === null) {
            $this->notes[] = "$path: resource type `$name` is not declared; it is ignored.";
            return $resource;
        }
        $parameters += ['resourcePath' => $path, 'resourcePathName' => self::resourcePathName($path)];
        $decl = $this->substitute($this->resourceTypes[$qualified]['decl'], $parameters);
        $decl = is_array($decl) ? $this->applyResourceType($decl, $path, $this->resourceTypes[$qualified]['scope'], $depth + 1) : [];
        // `<<methodName>>` is only known per method.
        foreach (self::METHODS as $method) {
            foreach ([$method, $method . '?'] as $key) {
                if (array_key_exists($key, $decl)) {
                    $decl[$key] = $this->substitute($decl[$key], ['methodName' => $method]);
                }
            }
        }
        return self::merge($decl, $resource);
    }

    /**
     * @param array<mixed> $decl
     * @param array<mixed> $resource
     * @param array<string, mixed> $uriParameters
     */
    private function operation(string $method, array $decl, array $resource, string $path, array $uriParameters, string $scope): void
    {
        // Traits of the resource apply to each of its methods; the method's own keys win.
        $traits = [...(array) ($resource['is'] ?? []), ...(array) ($decl['is'] ?? [])];
        unset($decl['is']);
        foreach ($traits as $trait) {
            [$name, $parameters] = is_array($trait) ? [(string) array_key_first($trait), (array) ($trait[array_key_first($trait)] ?? [])] : [(string) $trait, []];
            $qualified = self::find($this->traits, $name, $scope);
            if ($qualified === null) {
                $this->notes[] = strtoupper($method) . " $path: trait `$name` is not declared; it is ignored.";
                continue;
            }
            $parameters += ['resourcePath' => $path, 'resourcePathName' => self::resourcePathName($path), 'methodName' => $method];
            $body = $this->substitute($this->traits[$qualified]['decl'], $parameters);
            if (is_array($body)) {
                unset($body['usage']);
                $decl = self::merge($body, $decl);
            }
        }

        $operation = [];
        foreach (['displayName' => 'summary', 'description' => 'description'] as $from => $to) {
            $text = self::text($decl[$from] ?? null);
            if ($text !== null) {
                $operation[$to] = $text;
            }
        }
        $parameters = [];
        preg_match_all('/\{([^{}]+)}/', $path, $names);
        foreach ($names[1] as $name) {
            $parameter = $this->parameter($name, $uriParameters[$name] ?? null, 'path', true, $scope);
            $parameter['required'] = true;
            $parameters[] = $parameter;
        }
        $required = $this->version === '1.0';
        foreach (self::entries($decl['queryParameters'] ?? []) as $name => $parameter) {
            $parameters[] = $this->parameter($name, $parameter, 'query', $required, $scope);
        }
        if (isset($decl['queryString'])) {
            $schema = $this->schema($decl['queryString'], $scope);
            $resolved = isset($schema['$ref']) ? ($this->components[substr($schema['$ref'], strlen('#/components/schemas/'))] ?? []) : $schema;
            if (is_array($resolved) && is_array($resolved['properties'] ?? null)) {
                foreach ($resolved['properties'] as $name => $property) {
                    $parameters[] = ['name' => (string) $name, 'in' => 'query', 'required' => in_array($name, $resolved['required'] ?? [], true), 'schema' => $property];
                }
            } else {
                $this->notes[] = strtoupper($method) . " $path: its queryString is not an object with properties; it is left out.";
            }
        }
        foreach (self::entries($decl['headers'] ?? []) as $name => $parameter) {
            if (in_array(strtolower(rtrim($name, '?')), ['accept', 'content-type', 'authorization'], true)) {
                continue;
            }
            $parameters[] = $this->parameter($name, $parameter, 'header', $required, $scope);
        }
        if ($parameters !== []) {
            $operation['parameters'] = $parameters;
        }
        if (array_key_exists('body', $decl) && $decl['body'] !== null && !in_array($method, ['get', 'head'], true)) {
            $content = $this->content($decl['body'], $scope, strtoupper($method) . " $path");
            if ($content !== []) {
                $operation['requestBody'] = ['required' => true, 'content' => $content];
            }
        }
        $responses = [];
        foreach (is_array($decl['responses'] ?? null) ? $decl['responses'] : [] as $code => $response) {
            $response = is_array($response) ? $response : [];
            $entry = ['description' => self::text($response['description'] ?? null) ?? 'Response ' . $code];
            foreach (self::entries($response['headers'] ?? []) as $name => $header) {
                $parameter = $this->parameter($name, $header, 'header', false, $scope);
                $entry['headers'][$parameter['name']] = array_diff_key($parameter, ['name' => true, 'in' => true]);
            }
            if (isset($response['body'])) {
                $content = $this->content($response['body'], $scope, strtoupper($method) . " $path $code");
                if ($content !== []) {
                    $entry['content'] = $content;
                }
            }
            $responses[(string) $code] = $entry;
        }
        if ($responses === []) {
            $responses['200'] = ['description' => 'Successful response'];
        }
        ksort($responses);
        $operation['responses'] = $responses;
        $security = $this->securedBy($decl['securedBy'] ?? $resource['securedBy'] ?? null, $scope);
        if ($security !== null) {
            $operation['security'] = $security;
        }
        $this->paths[$path][$method] = $operation;
    }

    /** @return array<string, mixed> an OpenAPI parameter */
    private function parameter(string $name, mixed $decl, string $in, bool $required, string $scope): array
    {
        if ($this->version === '1.0' && str_ends_with($name, '?')) {
            $name = substr($name, 0, -1);
            $required = false;
        }
        $parameter = ['name' => $name, 'in' => $in];
        if (is_array($decl) && is_bool($decl['required'] ?? null)) {
            $required = $decl['required'];
        }
        $parameter['required'] = $required;
        $description = is_array($decl) ? self::text($decl['description'] ?? null) : null;
        if ($description !== null) {
            $parameter['description'] = $description;
        }
        $schema = $this->schema($decl ?? 'string', $scope);
        if (is_array($schema) && isset($parameter['description']) && ($schema['description'] ?? null) === $parameter['description']) {
            unset($schema['description']);
        }
        if (is_array($decl) && ($decl['repeat'] ?? false) === true) {
            $schema = ['type' => 'array', 'items' => $schema];
        }
        $parameter['schema'] = $schema;
        if ($in === 'query' && is_array($schema) && ($schema['type'] ?? null) === 'array') {
            $parameter['style'] = 'form';
            $parameter['explode'] = true;
        }
        return $parameter;
    }

    /** @return array<string, array<string, mixed>> media type => {schema} */
    private function content(mixed $body, string $scope, string $where): array
    {
        $byMedia = is_array($body) && !array_is_list($body) && array_filter(array_keys($body), static fn (mixed $key): bool => str_contains((string) $key, '/')) !== []
            ? $body
            : array_fill_keys($this->mediaTypes, $body);
        $content = [];
        foreach ($byMedia as $media => $decl) {
            $media = (string) $media;
            if (str_starts_with($media, '(')) {
                continue;
            }
            if (in_array($media, ['application/x-www-form-urlencoded', 'multipart/form-data'], true) && is_array($decl) && isset($decl['formParameters'])) {
                $properties = [];
                $required = [];
                foreach (self::entries($decl['formParameters']) as $name => $field) {
                    $parameter = $this->parameter($name, $field, 'form', false, $scope);
                    $properties[$parameter['name']] = $parameter['schema'];
                    if ($parameter['required']) {
                        $required[] = $parameter['name'];
                    }
                }
                $schema = ['type' => 'object', 'properties' => $properties === [] ? new \stdClass() : $properties];
                if ($required !== []) {
                    $schema['required'] = $required;
                }
            } elseif (is_string($decl) && str_starts_with(ltrim($decl), '<')) {
                $schema = ['type' => 'string'];
                $this->notes[] = "$where: an XML schema is read as text; the body is a string.";
            } elseif ($decl === null || (is_array($decl) && array_diff(array_keys($decl), self::DOCUMENTATION) === [])) {
                $schema = new \stdClass(); // only an example: any value
            } else {
                $schema = $this->schema($decl, $scope);
            }
            $content[$media] = ['schema' => $schema];
        }
        return $content;
    }

    // ---------------------------------------------------------------- types

    /**
     * The JSON Schema of a RAML type declaration: a type expression (`Book[] | nil`), a map, a list (several parents),
     * an inline JSON schema or an XML schema.
     * @return array<string, mixed>|\stdClass
     */
    private function schema(mixed $decl, string $scope): array|\stdClass
    {
        if ($decl === null) {
            return ['type' => 'string'];
        }
        if (is_bool($decl) || is_int($decl) || is_float($decl)) {
            $decl = (string) $decl;
        }
        if (is_string($decl)) {
            $text = trim($decl);
            if (str_starts_with($text, '{')) {
                return $this->jsonSchema($text, '');
            }
            if (str_starts_with($text, '<')) {
                return ['type' => 'string'];
            }
            return $this->expression($text, $scope);
        }
        if (!is_array($decl)) {
            return new \stdClass();
        }
        if (array_is_list($decl)) {
            $parents = array_map(fn (mixed $parent): array|\stdClass => $this->schema($parent, $scope), $decl);
            // Several scalar parents (`[CustomDate1, CustomDate2]`) are one scalar with the facets of all.
            $scalars = array_map(fn (array|\stdClass $parent): ?array => $this->scalarOf($parent), $parents);
            if (!in_array(null, $scalars, true)) {
                return array_merge(...$scalars);
            }
            return ['allOf' => $parents];
        }
        $base = $decl['type'] ?? $decl['schema'] ?? null;
        if ($base === null) {
            $base = match (true) {
                isset($decl['properties']) => 'object',
                isset($decl['items']) => 'array',
                isset($decl['fileTypes']) => 'file',
                isset($decl['enum']) || isset($decl['pattern']) || isset($decl['minLength']) || isset($decl['maxLength']) => 'string',
                isset($decl['minimum']) || isset($decl['maximum']) => 'number',
                default => 'string',
            };
        }
        $schema = is_string($base) && in_array(trim($base), self::SCALARS, true) ? self::scalar(trim($base)) : $this->schema($base, $scope);
        $facets = $this->facets($decl, $scope);
        if ($facets === []) {
            return $schema;
        }
        if ($schema instanceof \stdClass) {
            return $facets;
        }
        if (isset($schema['$ref']) || isset($schema['allOf']) || isset($schema['anyOf'])) {
            if (isset($facets['properties']) || isset($facets['additionalProperties'])) {
                $inherited = $this->objectOf($schema);
                $own = is_array($facets['properties'] ?? null) ? $facets['properties'] : [];
                // A property redeclared as it already is (commercetools' `CategoryReference.typeId`, the same enum with
                // another description) narrows nothing: it is inherited, so the subtype stays a subtype.
                if ($inherited !== null) {
                    foreach (array_intersect_key($own, $inherited['properties']) as $name => $property) {
                        $requiredHere = in_array($name, is_array($facets['required'] ?? null) ? $facets['required'] : [], true);
                        if ($requiredHere === in_array($name, $inherited['required'], true)
                            && self::withoutDocumentation($property) == self::withoutDocumentation($inherited['properties'][$name])) {
                            unset($own[$name]);
                        }
                    }
                    if ($own === []) {
                        unset($facets['properties']);
                    } else {
                        $facets['properties'] = $own;
                    }
                    if (isset($facets['required'])) {
                        $facets['required'] = array_values(array_diff($facets['required'], array_diff($inherited['required'], array_keys($own))));
                        if ($facets['required'] === []) {
                            unset($facets['required']);
                        }
                    }
                    if (!isset($facets['properties']) && !isset($facets['additionalProperties'])) {
                        $facets['properties'] = new \stdClass();
                    }
                }
                if ($inherited !== null && array_intersect_key($own, $inherited['properties']) !== []) {
                    // A subtype that redeclares a property narrows it (RAML), which allOf cannot say: one flat object.
                    $required = array_values(array_unique([
                        ...array_diff($inherited['required'], array_keys($own)),
                        ...($facets['required'] ?? []),
                    ]));
                    $flat = ['type' => 'object', ...$facets, 'properties' => [...$inherited['properties'], ...$own]];
                    unset($flat['required']);
                    return $required === [] ? $flat : [...$flat, 'required' => $required];
                }
                unset($facets['additionalProperties']); // a closed extension cannot be extended again by the generator
                return ['allOf' => [...($schema['allOf'] ?? [$schema]), ['type' => 'object', ...$facets]]];
            }
            if (array_keys($facets) === ['description']) {
                return $schema;
            }
            // A scalar facet on a named type (`type: Name, maxLength: 10`) restricts that type: inline it.
            $target = isset($schema['$ref']) ? ($this->components[substr($schema['$ref'], strlen('#/components/schemas/'))] ?? null) : null;
            if (is_array($target) && !isset($target['properties']) && isset($target['type'])) {
                return [...$target, ...$facets];
            }
            return $schema;
        }
        if (isset($facets['items']) && ($schema['type'] ?? null) !== 'array') {
            $schema = ['type' => 'array'];
        }
        if (isset($facets['properties']) && ($schema['type'] ?? null) !== 'object') {
            $schema = ['type' => 'object'];
        }
        return [...$schema, ...$facets];
    }

    /** A schema without what only documents it, to compare two declarations of one property. */
    private static function withoutDocumentation(mixed $schema): mixed
    {
        if (!is_array($schema)) {
            return $schema;
        }
        unset($schema['description'], $schema['title'], $schema['example'], $schema['examples']);
        return array_map(static fn (mixed $child): mixed => self::withoutDocumentation($child), $schema);
    }

    /**
     * @param array<mixed>|\stdClass $schema
     * @return array<mixed>|\stdClass|null the schema behind a reference
     */
    private function target(array|\stdClass $schema): array|\stdClass|null
    {
        for ($depth = 0; is_array($schema) && isset($schema['$ref']) && $depth < 10; $depth++) {
            $schema = $this->components[substr((string) $schema['$ref'], strlen('#/components/schemas/'))] ?? null;
            if ($schema === null) {
                return null;
            }
        }
        return $schema;
    }

    /**
     * @param array<mixed>|\stdClass $schema
     * @return array<mixed>|null a scalar schema (behind references), or null for anything else
     */
    private function scalarOf(array|\stdClass $schema): ?array
    {
        $schema = $this->target($schema);
        return is_array($schema) && is_string($schema['type'] ?? null) && !in_array($schema['type'], ['object', 'array'], true)
            && !isset($schema['properties']) && !isset($schema['allOf']) && !isset($schema['anyOf']) ? $schema : null;
    }

    /**
     * Every property of an object type, its parents' included, or null when it is not an object.
     * @param array<mixed>|\stdClass $schema
     * @return array{properties: array<string, mixed>, required: list<string>}|null
     */
    private function objectOf(array|\stdClass $schema, int $depth = 0): ?array
    {
        $schema = $this->target($schema);
        if (!is_array($schema) || $depth > 10) {
            return null;
        }
        $properties = [];
        $required = [];
        foreach ($schema['allOf'] ?? [] as $parent) {
            $object = $this->objectOf($parent, $depth + 1);
            if ($object === null) {
                return null;
            }
            $properties = [...$properties, ...$object['properties']];
            $required = [...$required, ...$object['required']];
        }
        if (isset($schema['properties']) || ($schema['type'] ?? null) === 'object') {
            $properties = [...$properties, ...(is_array($schema['properties'] ?? null) ? $schema['properties'] : [])];
            $required = [...$required, ...($schema['required'] ?? [])];
        } elseif (!isset($schema['allOf'])) {
            return null;
        }
        return ['properties' => $properties, 'required' => array_values(array_unique($required))];
    }

    /**
     * @param array<mixed> $decl
     * @return array<string, mixed> the facets of a declaration as JSON Schema keywords
     */
    private function facets(array $decl, string $scope): array
    {
        $facets = [];
        $description = self::text($decl['description'] ?? null);
        if ($description !== null) {
            $facets['description'] = $description;
        }
        foreach (['minLength', 'maxLength', 'minimum', 'maximum', 'multipleOf', 'minItems', 'maxItems', 'uniqueItems', 'minProperties', 'maxProperties'] as $key) {
            if (isset($decl[$key]) && (is_int($decl[$key]) || is_float($decl[$key]) || is_bool($decl[$key]))) {
                $facets[$key] = $decl[$key];
            }
        }
        if (is_string($decl['pattern'] ?? null)) {
            $facets['pattern'] = $decl['pattern'];
        }
        if (is_array($decl['enum'] ?? null)) {
            $facets['enum'] = array_values($decl['enum']);
        }
        if (array_key_exists('default', $decl) && is_scalar($decl['default'])) {
            $facets['default'] = $decl['default'];
        }
        $format = $decl['format'] ?? null;
        if (is_string($format)) {
            $facets += match ($format) {
                'int8', 'int16', 'int32', 'int' => ['type' => 'integer', 'format' => 'int32'],
                'int64', 'long' => ['type' => 'integer', 'format' => 'int64'],
                'float', 'double' => ['format' => $format],
                default => [],
            };
        }
        if (isset($decl['items'])) {
            $facets['items'] = $this->schema($decl['items'], $scope);
        }
        if (is_array($decl['properties'] ?? null)) {
            $properties = [];
            $required = [];
            $additional = null;
            foreach ($decl['properties'] as $name => $property) {
                $name = (string) $name;
                if (str_starts_with($name, '(')) {
                    continue;
                }
                if (str_starts_with($name, '/') && str_ends_with($name, '/') && strlen($name) >= 2) {
                    $additional = $this->schema($property, $scope); // a pattern property: any other key
                    continue;
                }
                $optional = $this->version === '1.0' && str_ends_with($name, '?');
                $name = $optional ? substr($name, 0, -1) : $name;
                $isRequired = is_array($property) && is_bool($property['required'] ?? null) ? $property['required'] : !$optional;
                $properties[$name] = $this->schema($property, $scope);
                if ($isRequired) {
                    $required[] = $name;
                }
            }
            $facets['properties'] = $properties === [] ? new \stdClass() : $properties;
            if ($required !== []) {
                $facets['required'] = $required;
            }
            if ($additional !== null) {
                $facets['additionalProperties'] = $additional;
            }
        }
        if (($decl['additionalProperties'] ?? null) === false) {
            $facets['additionalProperties'] = false;
        }
        if (isset($decl['discriminator']) && is_string($decl['discriminator'])) {
            $this->discriminated[] = ['property' => $decl['discriminator'], 'decl' => $decl];
        }
        return $facets;
    }

    /** @return array<string, mixed> */
    private static function scalar(string $type): array|\stdClass
    {
        return match ($type) {
            'string', 'time-only', 'datetime-only' => ['type' => 'string'],
            'date-only', 'date' => ['type' => 'string', 'format' => 'date'],
            'datetime' => ['type' => 'string', 'format' => 'date-time'],
            'number' => ['type' => 'number'],
            'integer' => ['type' => 'integer'],
            'boolean' => ['type' => 'boolean'],
            'file' => ['type' => 'string', 'format' => 'binary'],
            'nil' => ['type' => 'null'],
            'object' => ['type' => 'object'],
            'array' => ['type' => 'array', 'items' => new \stdClass()],
            default => new \stdClass(),
        };
    }

    /**
     * A RAML type expression: names, `[]`, `|` and parentheses (`(Book | Author)[] | nil`).
     * @return array<string, mixed>|\stdClass
     */
    private function expression(string $text, string $scope): array|\stdClass
    {
        preg_match_all('/\(|\)|\[]|\||[^\s()|\[\]]+/', $text, $tokens);
        $tokens = $tokens[0];
        $position = 0;
        $schema = $this->union($tokens, $position, $scope);
        if ($position < count($tokens)) {
            $this->notes[] = "The type expression `$text` is not understood; it is left open.";
            return new \stdClass();
        }
        return $schema;
    }

    /**
     * @param list<string> $tokens
     * @return array<string, mixed>|\stdClass
     */
    private function union(array $tokens, int &$position, string $scope): array|\stdClass
    {
        $members = [$this->postfix($tokens, $position, $scope)];
        while (($tokens[$position] ?? null) === '|') {
            $position++;
            $members[] = $this->postfix($tokens, $position, $scope);
        }
        if (count($members) === 1) {
            return $members[0];
        }
        $nullable = false;
        $others = [];
        foreach ($members as $member) {
            if (is_array($member) && ($member['type'] ?? null) === 'null') {
                $nullable = true;
            } else {
                $others[] = $member;
            }
        }
        if (count($others) === 1 && is_array($others[0]) && isset($others[0]['type']) && is_string($others[0]['type']) && !isset($others[0]['$ref'])) {
            return [...$others[0], 'type' => [$others[0]['type'], 'null']];
        }
        // Scalars of different types: one schema with a list of types.
        $scalars = array_filter($others, static fn (mixed $member): bool => is_array($member) && count($member) === 1 && is_string($member['type'] ?? null) && !in_array($member['type'], ['object', 'array'], true));
        if (count($scalars) === count($others)) {
            return ['type' => array_values(array_unique([...array_map(static fn (array $member): string => $member['type'], $others), ...($nullable ? ['null'] : [])]))];
        }
        if ($nullable) {
            $others[] = ['type' => 'null'];
        }
        return ['anyOf' => $others];
    }

    /**
     * @param list<string> $tokens
     * @return array<string, mixed>|\stdClass
     */
    private function postfix(array $tokens, int &$position, string $scope): array|\stdClass
    {
        $token = $tokens[$position] ?? '';
        $position++;
        if ($token === '(') {
            $schema = $this->union($tokens, $position, $scope);
            if (($tokens[$position] ?? null) === ')') {
                $position++;
            }
        } else {
            // `string?` is `string | nil`.
            $nullable = str_ends_with($token, '?');
            $name = $nullable ? substr($token, 0, -1) : $token;
            $schema = in_array($name, self::SCALARS, true) ? self::scalar($name) : $this->named($name, $scope);
            if ($nullable) {
                $schema = is_array($schema) && is_string($schema['type'] ?? null) && !isset($schema['$ref'])
                    ? [...$schema, 'type' => [$schema['type'], 'null']]
                    : ['anyOf' => [$schema, ['type' => 'null']]];
            }
        }
        while (($tokens[$position] ?? null) === '[]') {
            $position++;
            $schema = ['type' => 'array', 'items' => $schema];
        }
        return $schema;
    }

    /** @return array<string, mixed>|\stdClass a reference to a named type */
    private function named(string $name, string $scope): array|\stdClass
    {
        $qualified = self::find($this->types, $name, $scope);
        if ($qualified === null) {
            $this->notes[] = "The type `$name` is not declared; it is left open.";
            return new \stdClass();
        }
        return $this->reference($qualified);
    }

    /** @return array<string, mixed> `$ref` to the component of a named type, converting it on first use */
    private function reference(string $qualified): array
    {
        $component = $this->componentName($qualified);
        if (!isset($this->components[$component]) && !isset($this->converting[$qualified])) {
            $this->converting[$qualified] = true;
            $this->components[$component] = new \stdClass(); // a placeholder, so a type that refers to itself finds it
            $declaration = $this->types[$qualified];
            $decl = $declaration['decl'];
            $schema = is_string($decl) && str_starts_with(trim($decl), '{')
                ? $this->jsonSchema(trim($decl), $component)
                : $this->schema($decl, $declaration['scope']);
            $this->components[$component] = $schema;
            unset($this->converting[$qualified]);
        }
        return ['$ref' => '#/components/schemas/' . $component];
    }

    /**
     * RAML's `discriminator: kind` on a type, with `discriminatorValue` (else the type's own name) on each type that
     * inherits from it, is OpenAPI's discriminator on the base with a mapping to every descendant.
     */
    private function discriminators(): void
    {
        if ($this->discriminated === []) {
            return;
        }
        // Each named type's component, and the component of the type it inherits from.
        $parents = [];
        $values = [];
        $components = [];
        foreach ($this->types as $qualified => $declaration) {
            $component = $this->componentName($qualified);
            $components[$component] = $declaration['decl'];
            $decl = $declaration['decl'];
            $parent = is_array($decl) ? ($decl['type'] ?? $decl['schema'] ?? null) : null;
            if (is_string($parent) && preg_match('/^[A-Za-z0-9_.-]+$/', trim($parent)) === 1) {
                $target = $this->expression(trim($parent), $declaration['scope']);
                if (is_array($target) && is_string($target['$ref'] ?? null)) {
                    $parents[$component] = substr($target['$ref'], strlen('#/components/schemas/'));
                }
            }
            $values[$component] = is_array($decl) && is_scalar($decl['discriminatorValue'] ?? null)
                ? (string) $decl['discriminatorValue']
                : (string) (strrchr('.' . $qualified, '.') === false ? $qualified : substr((string) strrchr('.' . $qualified, '.'), 1));
        }
        foreach ($this->types as $qualified => $declaration) {
            $decl = $declaration['decl'];
            if (!is_array($decl) || !is_string($decl['discriminator'] ?? null)) {
                continue;
            }
            $base = $this->componentName($qualified);
            if (!is_array($this->components[$base] ?? null)) {
                continue;
            }
            $mapping = [];
            foreach ($parents as $component => $parent) {
                for ($ancestor = $parent, $depth = 0; $ancestor !== null && $depth < 32; $ancestor = $parents[$ancestor] ?? null, $depth++) {
                    if ($ancestor === $base) {
                        $mapping[$values[$component]] ??= '#/components/schemas/' . $component;
                        break;
                    }
                }
            }
            if ($mapping === []) {
                continue;
            }
            ksort($mapping);
            $this->components[$base]['discriminator'] = ['propertyName' => $decl['discriminator'], 'mapping' => $mapping];
        }
    }

    /**
     * The same JSON schema, included by several files of the document (eLife's `Content` in every article model), is
     * lifted once per file. Components that are equal, references to each other included, are merged into one: the
     * classes are refined until two members of a class only differ by references to members of the same class.
     */
    private function mergeLifted(): void
    {
        $names = array_keys($this->lifted);
        if (count($names) < 2) {
            return;
        }
        $class = array_fill_keys($names, 0);
        for ($round = 0; $round < 64; $round++) {
            $signatures = [];
            foreach ($names as $name) {
                $signatures[$name] = $class[$name] . '|' . json_encode($this->classified($this->components[$name], $class), JSON_THROW_ON_ERROR);
            }
            $ids = array_flip(array_values(array_unique($signatures)));
            $next = [];
            foreach ($names as $name) {
                $next[$name] = $ids[$signatures[$name]];
            }
            $stable = count($ids) === count(array_unique($class));
            $class = $next;
            if ($stable) {
                break;
            }
        }
        $representative = [];
        $ordered = $names;
        usort($ordered, static fn (string $a, string $b): int => [strlen($a), $a] <=> [strlen($b), $b]);
        foreach ($ordered as $name) {
            $representative[$class[$name]] ??= $name;
            if ($representative[$class[$name]] !== $name) {
                $this->renamed[$name] = $representative[$class[$name]];
                unset($this->components[$name]);
            }
        }
    }

    /**
     * @param array<string, int> $class
     */
    private function classified(mixed $node, array $class): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        foreach ($node as $key => $child) {
            if ($key === '$ref' && is_string($child) && isset($class[$name = substr($child, strlen('#/components/schemas/'))])) {
                $node[$key] = '@' . $class[$name];
            } elseif (is_array($child)) {
                $node[$key] = $this->classified($child, $class);
            }
        }
        return $node;
    }

    /**
     * References to a lifted component that turned out equal to an earlier one, pointed at that one.
     * @template T
     * @param T $node
     * @return T
     */
    private function renameReferences(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        foreach ($node as $key => $child) {
            if ($key === '$ref' && is_string($child) && str_starts_with($child, '#/components/schemas/')) {
                $name = substr($child, strlen('#/components/schemas/'));
                for ($seen = 0; isset($this->renamed[$name]) && $seen < 64; $seen++) {
                    $name = $this->renamed[$name];
                }
                $node[$key] = '#/components/schemas/' . $name;
            } elseif (is_array($child)) {
                $node[$key] = $this->renameReferences($child);
            }
        }
        return $node;
    }

    /** `Book` stays `Book`; a library's `shapes.Book` is `Book` unless another `Book` came first, then `ShapesBook`. */
    private function componentName(string $qualified): string
    {
        if (isset($this->componentNames[$qualified])) {
            return $this->componentNames[$qualified];
        }
        $parts = explode('.', $qualified);
        $name = (string) end($parts);
        $taken = array_flip(array_map('strtolower', $this->componentNames));
        if (isset($taken[strtolower($name)])) {
            $name = implode('', array_map('ucfirst', $parts));
        }
        for ($base = $name, $counter = 2; isset($taken[strtolower($name)]); $counter++) {
            $name = $base . $counter;
        }
        return $this->componentNames[$qualified] = $name;
    }

    /**
     * A JSON schema (draft 3 or 4, as RAML documents write them) as an OpenAPI 3.1 schema: its `definitions` become
     * components, draft 3's `required: true` on a property goes to its object's `required` list, draft 4's
     * `dependencies` becomes `dependentRequired` / `dependentSchemas`, and a `$ref` to any place of the same schema
     * (`#`, `#/properties/author`, as bundlers write them) makes that place a component, shared by every schema of
     * the document that has the same one.
     * @return array<string, mixed>|\stdClass
     */
    private function jsonSchema(string $text, string $owner): array|\stdClass
    {
        try {
            $value = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->notes[] = 'A JSON schema is not valid JSON; it is left open.';
            return new \stdClass();
        }
        if (!is_array($value)) {
            return new \stdClass();
        }
        $saved = [$this->jsonRoot, $this->jsonOwner, $this->jsonTargets, $this->jsonLifted];
        $this->jsonRoot = $value;
        $this->jsonOwner = $owner;
        $this->jsonTargets = [];
        $this->jsonLifted = [];
        $definitions = [];
        foreach (['definitions', '$defs'] as $key) {
            foreach (is_array($value[$key] ?? null) ? $value[$key] : [] as $name => $definition) {
                $component = $this->componentName(($owner !== '' ? $owner . '.' : '') . ucfirst((string) $name));
                $definitions['#/' . $key . '/' . $name] = $component;
            }
        }
        $this->collectTargets($value, $definitions);
        foreach (['definitions', '$defs'] as $key) {
            foreach (is_array($value[$key] ?? null) ? $value[$key] : [] as $name => $definition) {
                $this->components[$definitions['#/' . $key . '/' . $name]] = $this->draft(is_array($definition) ? $definition : [], $definitions, '#/' . $key . '/' . self::pointerToken((string) $name));
            }
            unset($value[$key]);
        }
        $schema = $this->draft($value, $definitions, '#');
        [$this->jsonRoot, $this->jsonOwner, $this->jsonTargets, $this->jsonLifted] = $saved;
        return $schema === [] ? new \stdClass() : $schema;
    }

    /**
     * The places of the schema that a `$ref` points to (other than its `definitions`).
     * @param array<string, string> $definitions
     */
    private function collectTargets(mixed $node, array $definitions): void
    {
        if (!is_array($node)) {
            return;
        }
        foreach ($node as $key => $child) {
            if ($key === '$ref' && is_string($child) && !isset($definitions[$child]) && ($child === '#' || str_starts_with($child, '#/'))) {
                $this->jsonTargets[rtrim($child, '/') === '' ? '#' : $child] = true;
            } elseif (!in_array($key, ['enum', 'const', 'default', 'example', 'examples'], true)) {
                $this->collectTargets($child, $definitions);
            }
        }
    }

    private static function pointerToken(string $name): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $name);
    }

    /** The value a local JSON pointer (`#/properties/a`) names in the schema being read, or null. */
    private function resolvePointer(string $pointer): mixed
    {
        $node = $this->jsonRoot;
        $path = substr($pointer, 2);
        foreach ($path === false || $path === '' ? [] : explode('/', $path) as $token) {
            $token = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($token));
            if (!is_array($node) || !array_key_exists($token, $node)) {
                return null;
            }
            $node = $node[$token];
        }
        return $node;
    }

    /**
     * The component of a place of the schema a `$ref` points to, converting it on first use. Its name is the place's
     * `title` (`Article snippet` is `ArticleSnippet`), else the last name in the pointer. Two places that convert to
     * the same schema, in this JSON schema or another one of the document, are one component.
     * @param array<string, string> $definitions
     * @return array<string, mixed>|\stdClass
     */
    private function lift(string $pointer, array $definitions): array|\stdClass
    {
        if (isset($this->jsonLifted[$pointer])) {
            return ['$ref' => '#/components/schemas/' . $this->jsonLifted[$pointer]];
        }
        $target = $pointer === '#' ? $this->jsonRoot : $this->resolvePointer($pointer);
        if (!is_array($target)) {
            $this->notes[] = "The JSON schema reference `$pointer` names nothing in the schema; it is left open.";
            return new \stdClass();
        }
        $title = is_string($target['title'] ?? null) ? $target['title'] : '';
        $base = preg_replace('/[^A-Za-z0-9]+/', ' ', $title) ?? '';
        if (trim($base) === '') {
            $tokens = array_reverse($pointer === '#' ? [] : explode('/', substr($pointer, 2)));
            $keywords = ['properties', 'items', 'allOf', 'anyOf', 'oneOf', 'not', 'additionalProperties', 'patternProperties', 'definitions', '$defs'];
            foreach ($tokens as $token) {
                if (!ctype_digit($token) && !in_array($token, $keywords, true)) {
                    $base = preg_replace('/[^A-Za-z0-9]+/', ' ', $token) ?? '';
                    break;
                }
            }
        }
        $name = str_replace(' ', '', ucwords(trim($base)));
        if ($name === '' || ctype_digit($name[0])) {
            $name = ($this->jsonOwner !== '' ? $this->jsonOwner : 'Schema') . $name;
        }
        $qualified = 'json:' . $pointer . ':' . count($this->componentNames);
        $component = $this->componentNameFor($qualified, $name);
        $this->jsonLifted[$pointer] = $component;
        $this->components[$component] = new \stdClass();
        $definition = $target;
        if ($pointer === '#') {
            unset($definition['definitions'], $definition['$defs']);
        }
        $schema = $this->draft($definition, $definitions, $pointer, true);
        $this->lifted[$component] = true;
        $this->components[$component] = $schema;
        return ['$ref' => '#/components/schemas/' . $component];
    }

    /** A component name for a schema that has no RAML name, unique among all components. */
    private function componentNameFor(string $qualified, string $name): string
    {
        $taken = array_flip(array_map('strtolower', $this->componentNames));
        for ($base = $name, $counter = 2; isset($taken[strtolower($name)]) || isset($this->components[$name]); $counter++) {
            $name = $base . $counter;
        }
        return $this->componentNames[$qualified] = $name;
    }

    /**
     * @param array<mixed> $schema
     * @param array<string, string> $definitions local pointer => component
     * @param string $pointer where the schema is, in the JSON schema being read
     * @param bool $lifting the schema is the one a `$ref` points to, being made a component
     * @return array<mixed>|\stdClass
     */
    private function draft(array $schema, array $definitions, string $pointer = '', bool $lifting = false): array|\stdClass
    {
        if (!$lifting && $pointer !== '' && isset($this->jsonTargets[$pointer])) {
            return $this->lift($pointer, $definitions);
        }
        // An object with a title (`"title": "Box"`) inside the schema is a model of its own, named after it, rather than
        // a class named after where it is (`ContentVariant3`).
        if (!$lifting && $pointer !== '' && $pointer !== '#' && is_string($schema['title'] ?? null) && trim($schema['title']) !== ''
            && !isset($schema['$ref']) && (($schema['type'] ?? null) === 'object' || (!isset($schema['type']) && isset($schema['properties'])))
            && !preg_match('~/(definitions|\$defs)/[^/]+$~', $pointer)) {
            return $this->lift($pointer, $definitions);
        }
        unset($schema['$schema'], $schema['id'], $schema['$id']);
        if (($schema['type'] ?? null) === 'any') {
            unset($schema['type']);
        }
        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $ref = $schema['$ref'];
            if (isset($definitions[$ref])) {
                return ['$ref' => '#/components/schemas/' . $definitions[$ref]];
            }
            if ($ref === '#' || $ref === '#/' || str_starts_with($ref, '#/')) {
                return $this->lift(rtrim($ref, '/') === '#' ? '#' : $ref, $definitions);
            }
            $this->notes[] = "The JSON schema reference `$ref` is outside the schema; it is left open.";
            return new \stdClass();
        }
        // Draft 4: `dependencies` is `dependentRequired` (a list of names) or `dependentSchemas` (a schema).
        if (is_array($schema['dependencies'] ?? null)) {
            foreach ($schema['dependencies'] as $name => $dependency) {
                if (is_array($dependency) && array_is_list($dependency)) {
                    $schema['dependentRequired'][$name] = array_values(array_filter($dependency, 'is_string'));
                } elseif (is_string($dependency)) {
                    $schema['dependentRequired'][$name] = [$dependency];
                } elseif (is_array($dependency)) {
                    $schema['dependentSchemas'][$name] = $dependency;
                }
            }
            unset($schema['dependencies']);
        }
        // Draft 4: a list of `items` is a tuple, `additionalItems` what follows it.
        $renamedItems = false;
        $tupleOfOne = false;
        if (is_array($schema['items'] ?? null) && array_is_list($schema['items']) && count($schema['items']) === 1
            && !array_key_exists('additionalItems', $schema) && is_array($schema['items'][0])) {
            // `items: [X]` with nothing after it is how schemas often write a list of X (eLife's article versions); read
            // strictly, only the first item would be an X.
            $this->notes[] = 'A list whose `items` is a list of one schema (draft 4\'s tuple) is read as a list of that schema.';
            $schema['items'] = $schema['items'][0];
            $tupleOfOne = true;
        }
        if (is_array($schema['items'] ?? null) && array_is_list($schema['items']) && $schema['items'] !== []) {
            $renamedItems = array_key_exists('additionalItems', $schema);
            $schema['prefixItems'] = $schema['items'];
            unset($schema['items']);
            if (array_key_exists('additionalItems', $schema)) {
                $schema['items'] = $schema['additionalItems'];
            }
        }
        unset($schema['additionalItems']);
        // `definitions` below the root are only places to point to; what points there is converted on its own.
        if ($pointer !== '#') {
            unset($schema['definitions'], $schema['$defs']);
        }
        $base = $pointer === '' ? '' : ($pointer === '#' ? '#' : $pointer);
        foreach ($schema as $key => $child) {
            if (in_array($key, ['enum', 'const', 'default', 'example', 'examples', 'required', 'dependentRequired'], true) || !is_array($child)) {
                continue;
            }
            // Where the keyword was in the schema as written, before draft 4's keywords were renamed.
            $written = match ($key) { 'prefixItems' => 'items', 'dependentSchemas' => 'dependencies', default => (string) $key };
            if ($key === 'items' && $renamedItems) {
                $written = 'additionalItems';
            } elseif ($key === 'items' && $tupleOfOne) {
                $written = 'items/0';
            }
            $here = $base === '' ? '' : $base . '/' . ($written === 'items/0' ? $written : self::pointerToken($written));
            if (in_array($key, ['properties', 'patternProperties', 'dependentSchemas'], true)) {
                $required = $key === 'properties' && is_array($schema['required'] ?? null) ? $schema['required'] : [];
                foreach ($child as $name => $property) {
                    if ($key === 'properties' && is_array($property) && is_bool($property['required'] ?? null)) {
                        if ($property['required']) {
                            $required[] = (string) $name;
                        }
                        unset($property['required']);
                    }
                    $child[$name] = is_array($property)
                        ? $this->draft($property, $definitions, $here === '' ? '' : $here . '/' . self::pointerToken((string) $name))
                        : $property;
                }
                $schema[$key] = $child === [] ? new \stdClass() : $child;
                if ($key === 'properties') {
                    if ($required !== []) {
                        $schema['required'] = array_values(array_unique($required));
                    } else {
                        unset($schema['required']);
                    }
                }
                continue;
            }
            if (array_is_list($child)) {
                $items = [];
                foreach ($child as $index => $item) {
                    $items[] = is_array($item) ? $this->draft($item, $definitions, $here === '' ? '' : $here . '/' . $index) : $item;
                }
                $schema[$key] = $items;
            } else {
                $schema[$key] = $this->draft($child, $definitions, $here);
            }
        }
        if (is_bool($schema['required'] ?? null)) {
            unset($schema['required']);
        }
        return $schema === [] ? new \stdClass() : $schema;
    }

    // ---------------------------------------------------------------- traits and resource types

    /**
     * Replace `<<name>>` and `<<name | !function>>` in keys and values. A value that is only one parameter takes the
     * parameter's value as it is, even a map (an example).
     * @param array<string, mixed> $parameters
     */
    private function substitute(mixed $value, array $parameters): mixed
    {
        if (is_string($value)) {
            if (preg_match('/^<<\s*([A-Za-z0-9_-]+)\s*>>$/', trim($value), $match) === 1 && array_key_exists($match[1], $parameters) && !is_string($parameters[$match[1]])) {
                return $parameters[$match[1]];
            }
            return preg_replace_callback('/<<\s*([A-Za-z0-9_-]+)((?:\s*\|\s*!\s*[A-Za-z]+)*)\s*>>/', function (array $match) use ($parameters): string {
                if (!array_key_exists($match[1], $parameters)) {
                    return $match[0];
                }
                $text = is_scalar($parameters[$match[1]]) ? (string) $parameters[$match[1]] : '';
                preg_match_all('/!\s*([A-Za-z]+)/', $match[2], $functions);
                foreach ($functions[1] as $function) {
                    $text = self::transform($text, $function);
                }
                return $text;
            }, $value);
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $child) {
                $key = is_string($key) ? (string) $this->substitute($key, array_filter($parameters, 'is_scalar')) : $key;
                $result[$key] = $this->substitute($child, $parameters);
            }
            return $result;
        }
        return $value;
    }

    private static function transform(string $text, string $function): string
    {
        $words = preg_split('/[^A-Za-z0-9]+|(?<=[a-z0-9])(?=[A-Z])/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return match (strtolower($function)) {
            'singularize' => PostmanCollection::singular($text),
            'pluralize' => preg_match('/[^aeiou]y$/i', $text) === 1 ? substr($text, 0, -1) . 'ies' : (preg_match('/(s|x|sh|ch)$/i', $text) === 1 ? $text . 'es' : $text . 's'),
            'uppercase' => strtoupper($text),
            'lowercase' => strtolower($text),
            'lowercamelcase' => lcfirst(implode('', array_map(static fn (string $word): string => ucfirst(strtolower($word)), $words))),
            'uppercamelcase' => implode('', array_map(static fn (string $word): string => ucfirst(strtolower($word)), $words)),
            'lowerunderscorecase' => strtolower(implode('_', $words)),
            'upperunderscorecase' => strtoupper(implode('_', $words)),
            'lowerhyphencase' => strtolower(implode('-', $words)),
            'upperhyphencase' => strtoupper(implode('-', $words)),
            default => $text,
        };
    }

    /** The last segment of a path that is not a URI parameter: `/users/{id}` is `users`. */
    private static function resourcePathName(string $path): string
    {
        $segments = array_values(array_filter(explode('/', $path), static fn (string $part): bool => $part !== '' && !str_contains($part, '{')));
        return (string) (end($segments) ?: '');
    }

    /**
     * Merge a trait or resource type ($base) under a method or resource ($own): $own wins; a key that ends in `?` in
     * $base (`post?`) applies only when $own has it; `is` lists are joined.
     * @param array<mixed> $base
     * @param array<mixed> $own
     * @return array<mixed>
     */
    private static function merge(array $base, array $own): array
    {
        foreach ($base as $key => $value) {
            $optional = is_string($key) && str_ends_with($key, '?') && in_array(substr($key, 0, -1), self::METHODS, true);
            $target = $optional ? substr($key, 0, -1) : $key;
            if ($optional && !array_key_exists($target, $own)) {
                continue;
            }
            if (!array_key_exists($target, $own) || $own[$target] === null) {
                $own[$target] = $value;
            } elseif ($target === 'is') {
                $own['is'] = [...(array) $value, ...(array) $own['is']];
            } elseif (is_array($value) && is_array($own[$target]) && !array_is_list($value) && !array_is_list($own[$target])) {
                $own[$target] = self::merge($value, $own[$target]);
            }
        }
        return $own;
    }

    /**
     * An extension or overlay over the API it extends: its values win, maps are merged.
     * @param array<mixed> $base
     * @param array<mixed> $top
     * @return array<mixed>
     */
    private static function override(array $base, array $top): array
    {
        foreach ($top as $key => $value) {
            $base[$key] = is_array($value) && is_array($base[$key] ?? null) && !array_is_list($value) ? self::override($base[$key], $value) : $value;
        }
        return $base;
    }

    private static function text(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            $value = $value['value'] ?? null;
        }
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
