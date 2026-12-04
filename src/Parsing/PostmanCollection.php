<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Parsing;

use InvalidArgumentException;

/**
 * Reads a Postman collection (v2.1, and v2.0, which differs only in how auth is written) and writes the OpenAPI 3.1
 * document it describes, so the rest of the generator (audit, repairs, normalization, emission) runs unchanged.
 *
 * A collection is a list of example requests, not a contract, so some things have to be inferred. Each inference is
 * reported by {@see notes()} and documented in docs/POSTMAN.md:
 * - schemas come from the example bodies (saved responses and request bodies), and no property is required;
 * - query and header parameters are optional, path parameters (`:id`, `{{id}}`) are required;
 * - the type of a parameter comes from its example value (`10` is an integer, `true` a boolean, anything else a string);
 * - the server comes from the request URLs, resolving collection variables (`{{baseUrl}}`);
 * - folders become tags; pre-request and test scripts are ignored.
 */
final class PostmanCollection
{
    /** Headers a request carries for its body, its answer or its credentials: not parameters. */
    /** Property names through which APIs wrap their payload in an envelope. */
    private const array ENVELOPE_KEYS = ['data', 'result', 'results', 'items', 'payload', 'response', 'record', 'records', 'content', 'body', 'value', 'values', 'entries', 'rows'];

    private const array MANAGED_HEADERS = ['content-type', 'accept', 'authorization', 'content-length', 'host', 'user-agent', 'cookie'];

    /** @var array<string, string> */
    private array $variables = [];
    /** @var list<string> */
    private array $notes = [];
    /** @var array<string, array<string, mixed>> */
    private array $paths = [];
    /** @var array<string, string> template with anonymous placeholders => path as first written */
    private array $templates = [];
    /** @var array<string, mixed> */
    private array $schemes = [];
    /** @var array<string, int> */
    private array $origins = [];
    /** @var array<string, true> paths (`location`) a request of the collection follows with a list of numbers (`3,21`) */
    private array $listed = [];
    /** @var array<string, true> */
    private array $operationIds = [];
    /** @var array<string, true> */
    private array $tags = [];
    /** @var array<string, array{members: list<array<string, mixed>>, names: array<string, int>}> property names of an object => where it was seen */
    private array $shapes = [];
    /** @var array<string, string> property names of an object => its schema name */
    private array $shared = [];

    public static function matches(mixed $document): bool
    {
        if (!is_array($document) || !is_array($document['info'] ?? null)) {
            return false;
        }
        $schema = $document['info']['schema'] ?? null;
        return is_string($schema) && str_contains($schema, 'schema.getpostman.com');
    }

    /**
     * The enabled values of a Postman environment or globals export (`{"values": [{"key", "value", "enabled"}]}`).
     * @param array<string, mixed> $environment
     * @return array<string, string>
     */
    public static function environmentValues(array $environment): array
    {
        if (!is_array($environment['values'] ?? null) || !array_is_list($environment['values'])) {
            throw new InvalidArgumentException('Not a Postman environment: it has no `values` list.');
        }
        $values = [];
        foreach ($environment['values'] as $variable) {
            if (!is_array($variable) || !is_string($variable['key'] ?? null) || $variable['key'] === '' || ($variable['enabled'] ?? true) === false) {
                continue;
            }
            $values[$variable['key']] = is_scalar($variable['value'] ?? null) ? (string) $variable['value'] : '';
        }
        return $values;
    }

    /**
     * What the conversion had to infer or leave out, one sentence each.
     * @return list<string>
     */
    public function notes(): array
    {
        return $this->notes;
    }

    /**
     * @param array<string, mixed> $collection the collection decoded as associative arrays
     * @param array<string, mixed>|null $environment a Postman environment (or globals) export: its enabled values fill and
     *        override the collection's variables, as they do when Postman runs the collection with that environment
     * @return array<string, mixed> an OpenAPI 3.1 document
     */
    public function toOpenApi(array $collection, ?array $environment = null): array
    {
        if (!self::matches($collection)) {
            throw new InvalidArgumentException('Not a Postman collection: info.schema does not name a schema.getpostman.com schema.');
        }
        $schema = (string) $collection['info']['schema'];
        if (preg_match('#/v(2\.[01])\.\d+/#', $schema, $match) !== 1) {
            throw new InvalidArgumentException("Unsupported Postman collection format ($schema): export it as Collection v2.1.");
        }
        $this->variables = [];
        $this->notes = [];
        $this->paths = [];
        $this->templates = [];
        $this->schemes = [];
        $this->origins = [];
        $this->operationIds = [];
        $this->tags = [];
        $this->shapes = [];
        $this->shared = [];
        $this->listed = [];
        $this->collectLists($collection['item'] ?? []);
        foreach ($collection['variable'] ?? [] as $variable) {
            if (is_array($variable) && is_string($variable['key'] ?? null) && !($variable['disabled'] ?? false)) {
                $this->variables[$variable['key']] = is_scalar($variable['value'] ?? null) ? (string) $variable['value'] : '';
            }
        }
        if ($environment !== null) {
            // A variable the environment leaves empty keeps the collection's value, so the server can still be resolved.
            foreach (self::environmentValues($environment) as $key => $value) {
                if ($value !== '' || !isset($this->variables[$key])) {
                    $this->variables[$key] = $value;
                }
            }
        }
        $title = trim((string) ($collection['info']['name'] ?? ''));
        $items = $collection['item'] ?? [];
        if (!is_array($items)) {
            throw new InvalidArgumentException('Postman collection item must be a list.');
        }
        $this->items($items, [], $collection['auth'] ?? null);

        $info = ['title' => $title !== '' ? $title : 'Postman collection', 'version' => (string) ($collection['info']['version'] ?? '1.0.0')];
        if (is_array($collection['info']['version'] ?? null)) {
            $version = $collection['info']['version'];
            $info['version'] = implode('.', [$version['major'] ?? 1, $version['minor'] ?? 0, $version['patch'] ?? 0]);
        }
        $description = self::description($collection['info']['description'] ?? null);
        if ($description !== null) {
            $info['description'] = $description;
        }
        $document = ['openapi' => '3.1.0', 'info' => $info];
        arsort($this->origins);
        $servers = array_keys($this->origins);
        if ($servers !== []) {
            $document['servers'] = [['url' => $servers[0]]];
            foreach ($this->paths as $path => $operations) {
                foreach ($operations as $method => $operation) {
                    $origin = $operation['x-postman-origin'] ?? null;
                    unset($this->paths[$path][$method]['x-postman-origin']);
                    if ($origin !== null && $origin !== $servers[0]) {
                        $this->paths[$path][$method]['servers'] = [['url' => $origin]];
                    }
                }
            }
        }
        if ($this->tags !== []) {
            $document['tags'] = array_map(static fn (string $tag): array => ['name' => $tag], array_keys($this->tags));
        }
        $this->typePathParameters();
        $schemas = $this->shareModels();
        // An answer that is one item or a list of them is a named union (`CharacterOrList`), so the SDK has a class for it.
        foreach ($this->paths as $path => $operations) {
            foreach ($operations as $method => $operation) {
                foreach ($operation['responses'] ?? [] as $status => $response) {
                    foreach ($response['content'] ?? [] as $media => $content) {
                        $schema = $content['schema'] ?? null;
                        if (is_array($schema) && isset($schema['oneOf']) && is_string($schema['title'] ?? null) && str_ends_with($schema['title'], 'OrList')) {
                            $name = $schema['title'];
                            for ($base = $name, $counter = 2; isset($schemas[$name]) && $schemas[$name] !== $schema; $counter++) {
                                $name = $base . $counter;
                            }
                            $schemas[$name] = $schema;
                            $this->paths[$path][$method]['responses'][$status]['content'][$media]['schema'] = ['$ref' => '#/components/schemas/' . $name];
                        }
                    }
                }
            }
        }
        $document['paths'] = $this->paths === [] ? new \stdClass() : $this->paths;
        if ($schemas !== []) {
            ksort($schemas);
            $document['components']['schemas'] = $schemas;
        }
        if ($this->schemes !== []) {
            ksort($this->schemes);
            $document['components']['securitySchemes'] = $this->schemes;
        }
        return $document;
    }

    /**
     * @param list<mixed> $items
     * @param list<string> $folders
     */
    private function items(array $items, array $folders, mixed $auth): void
    {
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = trim((string) ($item['name'] ?? ''));
            if (isset($item['item']) && is_array($item['item'])) {
                $this->items($item['item'], [...$folders, $name !== '' ? $name : 'Folder'], $item['auth'] ?? $auth);
                continue;
            }
            if (!isset($item['request'])) {
                continue;
            }
            $where = implode(' / ', [...$folders, $name]);
            if (isset($item['event']) && $item['event'] !== []) {
                $this->note("$where: its pre-request and test scripts are ignored.");
            }
            $this->request($item, $where, $folders, $auth);
        }
    }

    /**
     * @param array<string, mixed> $item
     * @param list<string> $folders
     */
    private function request(array $item, string $where, array $folders, mixed $inherited): void
    {
        $request = is_string($item['request']) ? ['url' => $item['request'], 'method' => 'GET'] : $item['request'];
        $method = strtolower((string) ($request['method'] ?? 'GET'));
        if (!in_array($method, ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'], true)) {
            $this->note("$where: method " . strtoupper($method) . ' is not an HTTP method OpenAPI describes; the request is left out.');
            return;
        }
        $url = $this->url($request['url'] ?? null, $where);
        if ($url === null) {
            return;
        }
        [$origin, $path, $pathParameters, $query] = $url;
        $template = preg_replace('/\{[^}]+}/', '{}', $path);
        if (isset($this->templates[$template]) && $this->templates[$template] !== $path) {
            // OpenAPI forbids two paths that differ only in placeholder names: the names first written win.
            $existing = $this->templates[$template];
            preg_match_all('/\{([^}]+)}/', $existing, $names);
            $renamed = [];
            foreach (array_values($pathParameters) as $index => $parameter) {
                $parameter['name'] = $names[1][$index];
                $renamed[$parameter['name']] = $parameter;
            }
            $pathParameters = $renamed;
            $path = $existing;
        }
        $this->templates[$template] = $path;
        if (isset($this->paths[$path][$method])) {
            // Another request to the same method and path (Rick and Morty's "Filter characters" beside "All characters")
            // adds its query parameters and the answers it saved to the operation the first one made.
            $operation = &$this->paths[$path][$method];
            $known = [];
            foreach ($operation['parameters'] ?? [] as $parameter) {
                $known[$parameter['in'] . ' ' . $parameter['name']] = true;
            }
            $auth = array_key_exists('auth', $request) && $request['auth'] !== null ? $request['auth'] : $inherited;
            [, , $authQuery] = $this->security($auth, $where);
            // A path parameter seen with a list of identifiers here and one identifier before is a list.
            foreach ($operation['parameters'] ?? [] as $index => $parameter) {
                $seen = $pathParameters[$parameter['name']] ?? null;
                if ($parameter['in'] === 'path' && $seen !== null && ($seen['schema']['type'] ?? null) === 'array'
                    && (($parameter['schema']['type'] ?? null) !== 'array' || isset($parameter['x-postman-untyped']))) {
                    $operation['parameters'][$index] = [...$parameter, 'schema' => $seen['schema'], 'style' => 'simple', 'explode' => false];
                    unset($operation['parameters'][$index]['x-postman-untyped']);
                }
            }
            $added = [];
            foreach ($this->queryParameters($query, $authQuery) as $parameter) {
                if (!isset($known['query ' . $parameter['name']])) {
                    $operation['parameters'][] = $parameter;
                    $added[] = $parameter['name'];
                }
            }
            foreach ($this->responses($item['response'] ?? [], $where) as $status => $response) {
                if (!isset($operation['responses'][$status]) || ($operation['responses'][$status]['content'] ?? null) === null) {
                    $operation['responses'][$status] = $response;
                    continue;
                }
                // One identifier answers an object, a list of them a list (`/location/3` and `/location/3,21`): either.
                foreach ($response['content'] ?? [] as $media => $representation) {
                    $before = $operation['responses'][$status]['content'][$media]['schema'] ?? null;
                    $after = $representation['schema'] ?? null;
                    if (is_array($before) && is_array($after) && isset($before['type'], $after['type']) && $before['type'] !== $after['type']
                        && in_array('array', [$before['type'], $after['type']], true)) {
                        $literal = array_values(array_filter(explode('/', $path), static fn (string $part): bool => $part !== '' && !str_contains($part, '{')));
                        $resource = self::singular(self::pascal(end($literal) ?: 'Resource', 'Resource'));
                        $operation['responses'][$status]['content'][$media]['schema'] = ['title' => $resource . 'OrList', 'oneOf' => [$before, $after]];
                    } elseif ($before === null && $after !== null) {
                        $operation['responses'][$status]['content'][$media] = $representation;
                    } elseif (($before !== null && $after !== null) && !isset($before['oneOf'])) {
                        // Another answer of the same shape (Rick and Morty's last page, whose `next` is null) is one more example.
                        $operation['responses'][$status]['content'][$media]['schema'] = self::merge($before, $after);
                    }
                }
            }
            unset($operation);
            $this->note("$where: " . strtoupper($method) . " $path is already described by an earlier request; "
                . ($added === [] ? 'it adds nothing to it.' : 'its query parameters (' . implode(', ', $added) . ') are added to it.'));
            return;
        }

        $operation = ['operationId' => $this->operationId($item['name'] ?? '', $method, $path)];
        $name = trim((string) ($item['name'] ?? ''));
        if ($name !== '') {
            $operation['summary'] = $name;
        }
        $description = self::description($request['description'] ?? null);
        if ($description !== null) {
            $operation['description'] = $description;
        }
        if ($folders !== []) {
            $tag = implode(' / ', $folders);
            $operation['tags'] = [$tag];
            $this->tags[$tag] = true;
        }

        $auth = array_key_exists('auth', $request) && $request['auth'] !== null ? $request['auth'] : $inherited;
        [$security, $authHeader, $authQuery] = $this->security($auth, $where);

        $parameters = array_values($pathParameters);
        foreach ($this->queryParameters($query, $authQuery) as $parameter) {
            $parameters[] = $parameter;
        }
        foreach ($this->headerParameters($request['header'] ?? [], $authHeader) as $parameter) {
            $parameters[] = $parameter;
        }
        if ($parameters !== []) {
            $operation['parameters'] = $parameters;
        }
        $body = $this->body($request['body'] ?? null, $where);
        if ($body !== null) {
            $operation['requestBody'] = $body;
        }
        $operation['responses'] = $this->responses($item['response'] ?? [], $where);
        if ($security !== null) {
            $operation['security'] = $security;
        }
        if ($origin !== null) {
            $operation['x-postman-origin'] = $origin;
            $this->origins[$origin] = ($this->origins[$origin] ?? 0) + 1;
        }
        $this->paths[$path][$method] = $operation;
    }

    /**
     * @return array{0: ?string, 1: string, 2: array<string, array<string, mixed>>, 3: list<array<string, mixed>>}|null
     */
    private function url(mixed $url, string $where): ?array
    {
        if (is_string($url)) {
            $url = ['raw' => $url];
        }
        if (!is_array($url)) {
            $this->note("$where: the request has no URL; it is left out.");
            return null;
        }
        $raw = (string) ($url['raw'] ?? '');
        // The structured fields are what Postman sends; `raw` is only read when they are missing.
        if (!isset($url['host']) && !isset($url['path'])) {
            $parsed = self::splitRaw($raw);
            $url += $parsed;
        }
        $host = is_array($url['host'] ?? null) ? implode('.', $url['host']) : (string) ($url['host'] ?? '');
        $segments = is_array($url['path'] ?? null) ? $url['path'] : explode('/', (string) ($url['path'] ?? ''));
        $prefix = (isset($url['protocol']) ? $url['protocol'] . '://' : '') . $host . (isset($url['port']) ? ':' . $url['port'] : '');
        $origin = $this->resolve($prefix);
        $basePath = [];
        if ($origin === null || $origin === '') {
            $origin = null;
            $this->note("$where: the server `$prefix` uses a variable the collection does not define; pass --server=https://host.");
        } else {
            if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $origin)) {
                $origin = 'https://' . $origin;
                $this->note("$where: the URL names no protocol; https is assumed.");
            }
            $parts = parse_url($origin);
            if ($parts === false || !isset($parts['host'])) {
                $this->note("$where: `$origin` is not a URL; pass --server=https://host.");
                $origin = null;
            } else {
                $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
                $basePath = array_values(array_filter(explode('/', $parts['path'] ?? ''), static fn (string $part): bool => $part !== ''));
            }
        }
        if ($basePath !== []) {
            $origin .= '/' . implode('/', $basePath);
        }

        $described = [];
        foreach ($url['variable'] ?? [] as $variable) {
            if (is_array($variable) && is_string($variable['key'] ?? null)) {
                $described[$variable['key']] = $variable;
            }
        }
        $parameters = [];
        $written = [];
        foreach ($segments as $segment) {
            if (is_array($segment)) {
                $segment = (string) ($segment['value'] ?? '');
            }
            $segment = (string) $segment;
            if ($segment === '') {
                continue;
            }
            if (str_starts_with($segment, ':') && strlen($segment) > 1) {
                $segment = '{' . substr($segment, 1) . '}';
            }
            // `*id*` is how some collections (Mollie's) mark a value to fill in: a parameter.
            if (preg_match('/^\*([A-Za-z_][A-Za-z0-9_]*)\*$/', $segment, $star) === 1) {
                $segment = '{' . $star[1] . '}';
            }
            // A pasted identifier with a type prefix (`tr_8bVBhk2qs4`, `cst_tKt44u85MM`) after a word is a parameter too.
            if ($written !== [] && preg_match('/^[A-Za-z][A-Za-z_-]*$/', $written[array_key_last($written)]) === 1
                && preg_match('/^[a-z]{1,8}_[A-Za-z0-9]{6,}$/', $segment) === 1 && preg_match('/[0-9]/', $segment) === 1) {
                $segment = '{' . lcfirst(str_replace(' ', '', ucwords((string) preg_replace('/[^A-Za-z]+/', ' ', self::singular($written[array_key_last($written)]))))) . 'Id}';
            }
            // A number, or a list of numbers (`/location/3,21`, `/character/[1,2,3]`), after a word is an identifier of
            // what the word names: a parameter `{locationId}`, an integer or a list of them.
            // Only where the collection also asks for several at once: elsewhere a number (`/status/404`) is part of the path.
            $previous = $written === [] ? null : $written[array_key_last($written)];
            if ($previous !== null && preg_match('/^[A-Za-z][A-Za-z_-]*$/', $previous) === 1
                && preg_match('/^\[?\d+(?:\s*,\s*\d+)*]?$/', $segment) === 1 && isset($this->listed[strtolower(implode('/', $written))])) {
                $name = lcfirst(str_replace(' ', '', ucwords((string) preg_replace('/[^A-Za-z]+/', ' ', self::singular($previous))))) . 'Id';
                $list = str_contains($segment, ',');
                $parameters[$name] = ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => $list
                    ? ['type' => 'array', 'items' => ['type' => 'integer']]
                    : ['type' => 'integer']] + ($list ? ['style' => 'simple', 'explode' => false] : []);
                $written[] = '{' . $name . '}';
                continue;
            }
            // A collection variable with a value is a constant of the path; one without is a parameter.
            $segment = preg_replace_callback('/\{\{([^{}]+)}}/', function (array $match): string {
                $value = $this->resolve($match[0]);
                return $value !== null ? $value : '{' . trim($match[1]) . '}';
            }, $segment);
            preg_match_all('/\{([^{}]+)}/', $segment, $names);
            foreach ($names[1] as $name) {
                $variable = $described[$name] ?? [];
                $parameter = ['name' => $name, 'in' => 'path', 'required' => true];
                $text = self::description($variable['description'] ?? null);
                if ($text !== null) {
                    $parameter['description'] = $text;
                }
                $example = isset($variable['value']) && is_scalar($variable['value']) ? (string) $variable['value'] : null;
                $parameter['schema'] = self::scalarSchema($example);
                if ($example === null || $example === '' || str_contains($example, '{{')) {
                    $parameter['x-postman-untyped'] = true;
                }
                $parameters[$name] = $parameter;
            }
            $written[] = $segment;
        }
        $query = [];
        foreach (is_array($url['query'] ?? null) ? $url['query'] : [] as $parameter) {
            if (is_array($parameter) && is_string($parameter['key'] ?? null) && $parameter['key'] !== '') {
                $query[] = $parameter;
            }
        }
        return [$origin, '/' . implode('/', $written), $parameters, $query];
    }

    /** @param array<mixed> $items */
    private function collectLists(array $items): void
    {
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (is_array($item['item'] ?? null)) {
                $this->collectLists($item['item']);
                continue;
            }
            $url = is_array($item['request'] ?? null) ? ($item['request']['url'] ?? null) : ($item['request'] ?? null);
            $raw = is_array($url) ? (string) ($url['raw'] ?? '') : (string) $url;
            $segments = is_array($url) && is_array($url['path'] ?? null)
                ? array_map(static fn (mixed $part): string => is_array($part) ? (string) ($part['value'] ?? '') : (string) $part, $url['path'])
                : explode('/', (string) preg_replace('~^[a-z]+://[^/]+|^\{\{[^}]+}}|[?#].*$~i', '', $raw));
            $written = [];
            foreach ($segments as $segment) {
                if ($segment === '') {
                    continue;
                }
                if (preg_match('/^\[?\d+(?:\s*,\s*\d+)+]?$|^\[\d+]$/', $segment) === 1 && $written !== []) {
                    $this->listed[strtolower(implode('/', $written))] = true;
                }
                $written[] = $segment;
            }
        }
    }

    /** @return array<string, mixed> */
    private static function splitRaw(string $raw): array
    {
        $raw = preg_replace('/#.*$/', '', $raw);
        [$location, $search] = array_pad(explode('?', $raw, 2), 2, null);
        $protocol = null;
        if (preg_match('#^([a-z][a-z0-9+.-]*)://(.*)$#i', $location, $match) === 1) {
            [$protocol, $location] = [$match[1], $match[2]];
        }
        $slash = strpos($location, '/');
        $host = $slash === false ? $location : substr($location, 0, $slash);
        $path = $slash === false ? '' : substr($location, $slash + 1);
        $query = [];
        foreach ($search === null || $search === '' ? [] : explode('&', $search) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, null);
            $query[] = ['key' => urldecode($key), 'value' => $value === null ? null : urldecode($value)];
        }
        return ['host' => $host, 'path' => $path, 'query' => $query] + ($protocol !== null ? ['protocol' => $protocol] : []);
    }

    /**
     * @param list<array<string, mixed>> $query
     * @param list<string> $skip
     * @return list<array<string, mixed>>
     */
    private function queryParameters(array $query, array $skip): array
    {
        $grouped = [];
        foreach ($query as $parameter) {
            $key = $parameter['key'];
            if (in_array($key, $skip, true)) {
                continue;
            }
            $grouped[$key][] = $parameter;
        }
        $parameters = [];
        foreach ($grouped as $key => $occurrences) {
            $list = count($occurrences) > 1 || str_ends_with($key, '[]');
            $example = null;
            foreach ($occurrences as $occurrence) {
                $example ??= is_scalar($occurrence['value'] ?? null) ? (string) $occurrence['value'] : null;
            }
            $schema = self::scalarSchema($example);
            $parameter = ['name' => (string) $key, 'in' => 'query', 'required' => false];
            $text = self::description($occurrences[0]['description'] ?? null);
            if ($text !== null) {
                $parameter['description'] = $text;
            }
            $parameter['schema'] = $list ? ['type' => 'array', 'items' => $schema] : $schema;
            if ($list) {
                $parameter['style'] = 'form';
                $parameter['explode'] = true;
            }
            $parameters[] = $parameter;
        }
        return $parameters;
    }

    /**
     * @param list<string> $skip
     * @return list<array<string, mixed>>
     */
    private function headerParameters(mixed $headers, array $skip): array
    {
        if (is_string($headers)) {
            $lines = [];
            foreach (preg_split('/\r?\n/', $headers) ?: [] as $line) {
                if (str_contains($line, ':')) {
                    [$key, $value] = explode(':', $line, 2);
                    $lines[] = ['key' => trim($key), 'value' => trim($value)];
                }
            }
            $headers = $lines;
        }
        $parameters = [];
        $seen = [];
        foreach (is_array($headers) ? $headers : [] as $header) {
            if (!is_array($header) || !is_string($header['key'] ?? null) || trim($header['key']) === '') {
                continue;
            }
            $key = trim($header['key']);
            $lower = strtolower($key);
            if (in_array($lower, self::MANAGED_HEADERS, true) || in_array($lower, $skip, true) || isset($seen[$lower])) {
                continue;
            }
            $seen[$lower] = true;
            $parameter = ['name' => $key, 'in' => 'header', 'required' => false];
            $text = self::description($header['description'] ?? null);
            if ($text !== null) {
                $parameter['description'] = $text;
            }
            $parameter['schema'] = ['type' => 'string'];
            $parameters[] = $parameter;
        }
        return $parameters;
    }

    /** @return array<string, mixed>|null */
    private function body(mixed $body, string $where): ?array
    {
        if (!is_array($body) || ($body['disabled'] ?? false)) {
            return null;
        }
        $mode = (string) ($body['mode'] ?? '');
        switch ($mode) {
            case 'raw':
                $raw = (string) ($body['raw'] ?? '');
                if (trim($raw) === '') {
                    return null;
                }
                $language = strtolower((string) ($body['options']['raw']['language'] ?? ''));
                $value = self::json($raw);
                if ($language === 'json' || ($language === '' && $value !== null)) {
                    if ($value === null) {
                        $this->note("$where: the JSON body is not valid JSON even with its variables removed; its schema is left open.");
                        return ['required' => true, 'content' => ['application/json' => ['schema' => new \stdClass()]]];
                    }
                    return ['required' => true, 'content' => ['application/json' => ['schema' => self::infer($value[0])]]];
                }
                $media = match ($language) {
                    'xml' => 'application/xml',
                    'html' => 'text/html',
                    'javascript' => 'application/javascript',
                    default => 'text/plain',
                };
                return ['required' => true, 'content' => [$media => ['schema' => ['type' => 'string']]]];
            case 'urlencoded':
            case 'formdata':
                $properties = [];
                foreach (is_array($body[$mode] ?? null) ? $body[$mode] : [] as $field) {
                    if (!is_array($field) || !is_string($field['key'] ?? null) || $field['key'] === '') {
                        continue;
                    }
                    if (($field['type'] ?? 'text') === 'file') {
                        $properties[$field['key']] = ['type' => 'string', 'format' => 'binary'];
                        continue;
                    }
                    $properties[$field['key']] = self::scalarSchema(is_scalar($field['value'] ?? null) ? (string) $field['value'] : null);
                }
                $media = $mode === 'urlencoded' ? 'application/x-www-form-urlencoded' : 'multipart/form-data';
                $schema = ['type' => 'object', 'properties' => $properties === [] ? new \stdClass() : $properties];
                return ['required' => true, 'content' => [$media => ['schema' => $schema]]];
            case 'graphql':
                $schema = ['type' => 'object', 'properties' => ['query' => ['type' => 'string'], 'variables' => ['type' => 'object']], 'required' => ['query']];
                return ['required' => true, 'content' => ['application/json' => ['schema' => $schema]]];
            case 'file':
                return ['required' => true, 'content' => ['application/octet-stream' => ['schema' => ['type' => 'string', 'format' => 'binary']]]];
            case '':
                return null;
            default:
                $this->note("$where: body mode `$mode` is not known; the body is left out.");
                return null;
        }
    }

    /** @return array<int|string, mixed> */
    private function responses(mixed $examples, string $where): array
    {
        $responses = [];
        foreach (is_array($examples) ? $examples : [] as $example) {
            if (!is_array($example)) {
                continue;
            }
            $code = (string) ($example['code'] ?? 200);
            $responses[$code] ??= ['description' => trim((string) ($example['status'] ?? '')) ?: (trim((string) ($example['name'] ?? '')) ?: 'Response')];
            $body = $example['body'] ?? null;
            if (!is_string($body) || trim($body) === '') {
                continue;
            }
            $media = null;
            foreach (is_array($example['header'] ?? null) ? $example['header'] : [] as $header) {
                if (is_array($header) && strtolower((string) ($header['key'] ?? '')) === 'content-type') {
                    $media = strtolower(trim(explode(';', (string) ($header['value'] ?? ''))[0]));
                }
            }
            $value = self::json($body);
            $json = $value !== null && ($media === null || $media === 'application/json' || str_ends_with($media, '+json'));
            $media ??= $json ? 'application/json' : (($example['_postman_previewlanguage'] ?? '') === 'html' ? 'text/html' : 'text/plain');
            $schema = $json ? self::infer($value[0]) : ['type' => 'string'];
            $existing = $responses[$code]['content'][$media]['schema'] ?? null;
            $responses[$code]['content'][$media]['schema'] = $existing === null ? $schema : self::merge($existing, $schema);
        }
        if ($responses === []) {
            $this->note("$where: no saved example response; the answer is declared without a body.");
            return ['200' => ['description' => 'Successful response']];
        }
        ksort($responses);
        return $responses;
    }

    /**
     * @return array{0: ?list<array<string, list<string>>>, 1: list<string>, 2: list<string>}
     *   the operation's security (null to inherit nothing), header and query names it fills
     */
    private function security(mixed $auth, string $where): array
    {
        if (!is_array($auth)) {
            return [null, [], []];
        }
        $type = (string) ($auth['type'] ?? '');
        $settings = [];
        $raw = $auth[$type] ?? [];
        if (is_array($raw) && array_is_list($raw)) {
            // v2.1: a list of {key, value}
            foreach ($raw as $entry) {
                if (is_array($entry) && is_string($entry['key'] ?? null)) {
                    $settings[$entry['key']] = $entry['value'] ?? null;
                }
            }
        } elseif (is_array($raw)) {
            $settings = $raw; // v2.0: an object
        }
        switch ($type) {
            case 'noauth':
            case '':
                return [[], [], []];
            case 'bearer':
                $this->schemes['bearerAuth'] = ['type' => 'http', 'scheme' => 'bearer'];
                return [[['bearerAuth' => []]], [], []];
            case 'basic':
                $this->schemes['basicAuth'] = ['type' => 'http', 'scheme' => 'basic'];
                return [[['basicAuth' => []]], [], []];
            case 'apikey':
                $name = (string) ($settings['key'] ?? 'X-API-Key');
                $in = ($settings['in'] ?? 'header') === 'query' ? 'query' : 'header';
                $scheme = 'apiKey' . ucfirst($in) . preg_replace('/[^A-Za-z0-9]/', '', ucwords(strtolower($name), '-_'));
                $this->schemes[$scheme] = ['type' => 'apiKey', 'in' => $in, 'name' => $name];
                return [[[$scheme => []]], $in === 'header' ? [strtolower($name)] : [], $in === 'query' ? [$name] : []];
            case 'oauth2':
                $grant = (string) ($settings['grant_type'] ?? '');
                $tokenUrl = $this->resolve((string) ($settings['accessTokenUrl'] ?? ''));
                if ($grant === 'client_credentials' && $tokenUrl !== null && preg_match('#^https?://#', $tokenUrl) === 1) {
                    $scopes = array_values(array_filter(preg_split('/[\s,]+/', (string) ($settings['scope'] ?? '')) ?: []));
                    $this->schemes['oauth2'] = ['type' => 'oauth2', 'flows' => ['clientCredentials' => [
                        'tokenUrl' => $tokenUrl,
                        'scopes' => $scopes === [] ? new \stdClass() : array_fill_keys($scopes, ''),
                    ]]];
                    return [[['oauth2' => $scopes]], [], []];
                }
                $this->note("$where: OAuth 2.0 grant `$grant` is declared as a bearer token you supply.");
                $this->schemes['bearerAuth'] = ['type' => 'http', 'scheme' => 'bearer'];
                return [[['bearerAuth' => []]], [], []];
            default:
                $this->note("$where: authentication `$type` has no OpenAPI equivalent; the request is generated without it.");
                return [[], [], []];
        }
    }

    /**
     * Objects with the same properties seen in more than one body (the book a list holds, that one request returns and
     * another creates) become one named schema, the union of what every example showed, so the SDK has one class for it.
     * It is named after where it was seen at the top of a body (the resource of its path: `/books/{id}` gives `Book`), else
     * after its property (`author` gives `Author`). Form bodies stay inline: their fields are the form. Last, a value that
     * was only ever `null` is left open.
     * @return array<string, mixed> the named schemas
     */
    private function shareModels(): array
    {
        $this->walkBodies(function (array|\stdClass $schema, string $name): array|\stdClass {
            $this->observe($schema, $name, 1000);
            return $schema;
        });
        $taken = [];
        $members = [];
        foreach ($this->shapes as $signature => $shape) {
            if (count($shape['members']) < 2) {
                continue;
            }
            arsort($shape['names']);
            $base = array_key_first($shape['names']);
            $name = $base;
            for ($counter = 2; isset($taken[strtolower($name)]); $counter++) {
                $name = $base . $counter;
            }
            $taken[strtolower($name)] = true;
            $this->shared[$signature] = $name;
            $members[$name] = array_reduce($shape['members'], static fn (?array $carry, array $member): array => $carry === null ? $member : (array) self::merge($carry, $member));
        }
        $schemas = [];
        foreach ($members as $name => $schema) {
            $schemas[$name] = self::open($this->share($schema, false));
        }
        $this->walkBodies(fn (array|\stdClass $schema): array|\stdClass => self::open($this->share($schema)));
        return $schemas;
    }

    /** @param callable(array<string, mixed>|\stdClass, string): (array<string, mixed>|\stdClass) $visit */
    private function walkBodies(callable $visit): void
    {
        foreach ($this->paths as $path => $operations) {
            $segments = array_values(array_filter(explode('/', $path), static fn (string $part): bool => $part !== '' && !str_contains($part, '{') && !ctype_digit($part)));
            $resource = self::singular(self::pascal(end($segments) ?: 'Resource', 'Resource'));
            foreach ($operations as $method => $operation) {
                foreach ($operation['requestBody']['content'] ?? [] as $media => $content) {
                    if (!in_array($media, ['application/x-www-form-urlencoded', 'multipart/form-data'], true)) {
                        $this->paths[$path][$method]['requestBody']['content'][$media]['schema'] = $visit($content['schema'], $resource);
                    }
                }
                foreach ($operation['responses'] as $code => $response) {
                    foreach ($response['content'] ?? [] as $media => $content) {
                        $this->paths[$path][$method]['responses'][$code]['content'][$media]['schema'] = $visit($content['schema'], $resource);
                    }
                }
            }
        }
    }

    /** A path parameter no example typed takes the type another request of the same path showed (`/books/:id` with `1`). */
    private function typePathParameters(): void
    {
        foreach ($this->paths as $path => $operations) {
            $known = [];
            foreach ($operations as $operation) {
                foreach ($operation['parameters'] ?? [] as $parameter) {
                    if ($parameter['in'] === 'path' && !isset($parameter['x-postman-untyped'])) {
                        $known[$parameter['name']] ??= $parameter['schema'];
                    }
                }
            }
            foreach ($operations as $method => $operation) {
                foreach ($operation['parameters'] ?? [] as $index => $parameter) {
                    if (isset($parameter['x-postman-untyped'])) {
                        unset($parameter['x-postman-untyped']);
                        $parameter['schema'] = $known[$parameter['name']] ?? $parameter['schema'];
                        $this->paths[$path][$method]['parameters'][$index] = $parameter;
                    }
                }
            }
        }
    }

    /**
     * The names of an object's properties, or null for anything that is not an object with properties.
     * @param array<string, mixed>|\stdClass $schema
     */
    private static function signature(array|\stdClass $schema): ?string
    {
        if ($schema instanceof \stdClass || !isset($schema['properties']) || !is_array($schema['properties'])) {
            return null;
        }
        $keys = array_map('strval', array_keys($schema['properties']));
        sort($keys);
        // An envelope (`{"data": {...}, "meta": {...}}`) is told apart by what it wraps: the envelope of a book and the one
        // of a loan are two classes, not one whose `data` mixes the fields of both.
        $payload = self::payloadKey($schema);
        if ($payload !== null) {
            $wrapped = $schema['properties'][$payload];
            $list = is_array($wrapped) && isset($wrapped['items']);
            $keys[] = '<' . self::signature($list ? $wrapped['items'] : $wrapped) . ($list ? '>[]' : '>');
        }
        // A HAL list (`{"count": 2, "_embedded": {"payments": [...]}, "_links": {...}}`) is told apart by what it embeds:
        // the list of payments and the one of refunds are two classes.
        $embedded = self::halCollection($schema);
        if ($embedded !== null) {
            $keys[] = '<_embedded.' . $embedded . '>';
        }
        return implode("\n", $keys);
    }

    /**
     * The property through which an envelope carries its payload: one of the names APIs use for it (`data`, `result`,
     * `items`, ...) holding an object, or a list of objects, with properties of its own. Null when the object is no envelope.
     * @param array<string, mixed> $schema
     */
    private static function payloadKey(array $schema): ?string
    {
        foreach ($schema['properties'] as $key => $property) {
            if (!in_array(strtolower((string) $key), self::ENVELOPE_KEYS, true) || !is_array($property)) {
                continue;
            }
            $wrapped = isset($property['items']) && is_array($property['items']) ? $property['items'] : $property;
            if (is_array($wrapped['properties'] ?? null) && $wrapped['properties'] !== []) {
                return (string) $key;
            }
        }
        return null;
    }

    /**
     * The key of the list a HAL collection embeds (`payments` in `{"_embedded": {"payments": [...]}}`): `_embedded` holding
     * exactly one property, a list of objects. Null for anything else.
     * @param array<string, mixed> $schema
     */
    private static function halCollection(array $schema): ?string
    {
        $embedded = $schema['properties']['_embedded'] ?? null;
        if (!is_array($embedded) || !is_array($embedded['properties'] ?? null) || count($embedded['properties']) !== 1) {
            return null;
        }
        $key = (string) array_key_first($embedded['properties']);
        $list = $embedded['properties'][$key];
        return is_array($list) && isset($list['items']) && is_array($list['items']) && is_array($list['items']['properties'] ?? null) ? $key : null;
    }

    /** @param array<string, mixed>|\stdClass $schema */
    private function observe(array|\stdClass $schema, string $name, int $weight): void
    {
        if ($schema instanceof \stdClass) {
            return;
        }
        foreach (is_array($schema['oneOf'] ?? null) ? $schema['oneOf'] : [] as $branch) {
            $this->observe($branch, $name, $weight);
        }
        if (isset($schema['items'])) {
            $this->observe($schema['items'], $name, $weight);
        }
        $signature = self::signature($schema);
        if ($signature === null) {
            return;
        }
        // What an envelope wraps is named as the envelope would be (`/books/{id}` answering `{"data": {...}}` gives `Book`), and
        // the envelope after it (`BookEnvelope`, or `BookListEnvelope` when it wraps a list), instead of every payload being a `Data`, `Data2`, ...
        $payload = self::payloadKey($schema);
        foreach ($schema['properties'] as $key => $property) {
            if ((string) $key === $payload) {
                $this->observe($property, $name, $weight);
                continue;
            }
            $this->observe($property, self::singular(self::pascal((string) $key, 'Item')), 1);
        }
        if ($payload !== null) {
            $name .= isset($schema['properties'][$payload]['items']) ? 'ListEnvelope' : 'Envelope';
        }
        // A HAL list is named after what it embeds: `PaymentList` for `{"_embedded": {"payments": [...]}}`.
        $embedded = self::halCollection($schema);
        if ($embedded !== null) {
            $name = self::singular(self::pascal($embedded, 'Item')) . 'List';
        }
        $this->shapes[$signature]['members'][] = $schema;
        $this->shapes[$signature]['names'][$name] = ($this->shapes[$signature]['names'][$name] ?? 0) + $weight;
    }

    /**
     * @param array<string, mixed>|\stdClass $schema
     * @return array<string, mixed>|\stdClass
     */
    private function share(array|\stdClass $schema, bool $reference = true): array|\stdClass
    {
        if ($schema instanceof \stdClass) {
            return $schema;
        }
        $signature = self::signature($schema);
        if ($reference && $signature !== null && isset($this->shared[$signature])) {
            $nullable = in_array('null', (array) $schema['type'], true);
            $target = ['$ref' => '#/components/schemas/' . $this->shared[$signature]];
            return $nullable ? ['anyOf' => [$target, ['type' => 'null']]] : $target;
        }
        if (is_array($schema['oneOf'] ?? null)) {
            $schema['oneOf'] = array_map(fn (array|\stdClass $branch): array|\stdClass => $this->share($branch), $schema['oneOf']);
        }
        if (isset($schema['items'])) {
            $schema['items'] = $this->share($schema['items']);
        }
        if ($signature !== null) {
            $schema['properties'] = array_map(fn (array|\stdClass $property): array|\stdClass => $this->share($property), $schema['properties']);
        }
        return $schema;
    }

    /**
     * A PascalCase name hint for a schema, from a path segment or a property key that may be numeric (`/status/404`,
     * `{"2024": ...}`) or have no letters at all: those get the prefix, since a PHP name cannot start with a digit.
     */
    private static function pascal(string $source, string $prefix): string
    {
        $source = (string) preg_replace('/(?<=[A-Za-z0-9])\.(?:php[0-9]?|aspx?|jsp|cgi)$/i', '', $source);
        $words = preg_split('/[^A-Za-z0-9]+/', \SDKGenerator\Generator\Generation\PhpNameTransliterator::latin($source), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $name = implode('', array_map('ucfirst', $words));
        return preg_match('/^[A-Za-z]/', $name) === 1 ? $name : $prefix . $name;
    }

    /** `books` is `book`, `categories` is `category`: the class name of one item of a list. */
    public static function singular(string $word): string
    {
        return match (true) {
            preg_match('/[^aeiou]ies$/i', $word) === 1 => substr($word, 0, -3) . 'y',
            preg_match('/(ss|us|is)$/i', $word) === 1 => $word,
            preg_match('/(sh|ch|x)es$/i', $word) === 1 => substr($word, 0, -2),
            preg_match('/s$/i', $word) === 1 && strlen($word) > 3 => substr($word, 0, -1),
            default => $word,
        };
    }

    private function operationId(mixed $name, string $method, string $path): string
    {
        // `GET /books/{bookId}` is `getBooksBookId`: words split at separators and where a camelCase word changes case.
        $words = preg_split('/[^A-Za-z0-9]+|(?<=[a-z0-9])(?=[A-Z])/', \SDKGenerator\Generator\Generation\PhpNameTransliterator::latin((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            $words = [$method, ...preg_split('/[^A-Za-z0-9]+/', $path, -1, PREG_SPLIT_NO_EMPTY)];
        }
        $id = lcfirst(implode('', array_map(static fn (string $word): string => ucfirst(strtolower($word)), $words)));
        if (preg_match('/^[0-9]/', $id) === 1) {
            $id = $method . ucfirst($id);
        }
        $unique = $id;
        for ($counter = 2; isset($this->operationIds[$unique]); $counter++) {
            $unique = $id . $counter;
        }
        $this->operationIds[$unique] = true;
        return $unique;
    }

    /** Replace `{{name}}` with the collection's value, or null when a variable has none. */
    private function resolve(string $text, int $depth = 0): ?string
    {
        if ($depth > 10) {
            return null;
        }
        $missing = false;
        $resolved = preg_replace_callback('/\{\{([^{}]+)}}/', function (array $match) use (&$missing): string {
            $value = $this->variables[trim($match[1])] ?? '';
            if ($value === '') {
                $missing = true;
            }
            return $value;
        }, $text);
        if ($missing) {
            return null;
        }
        return str_contains($resolved, '{{') ? $this->resolve($resolved, $depth + 1) : $resolved;
    }

    private function note(string $note): void
    {
        $this->notes[] = $note;
    }

    private static function description(mixed $description): ?string
    {
        if (is_array($description)) {
            $description = $description['content'] ?? null;
        }
        return is_string($description) && trim($description) !== '' ? trim($description) : null;
    }

    /** @return array<string, mixed> */
    private static function scalarSchema(?string $example): array
    {
        if ($example === null || $example === '' || str_contains($example, '{{')) {
            return ['type' => 'string'];
        }
        if (preg_match('/^-?(0|[1-9][0-9]{0,17})$/', $example) === 1) {
            return ['type' => 'integer'];
        }
        if (preg_match('/^-?(0|[1-9][0-9]*)\.[0-9]+$/', $example) === 1) {
            return ['type' => 'number'];
        }
        if ($example === 'true' || $example === 'false') {
            return ['type' => 'boolean'];
        }
        return ['type' => 'string'];
    }

    /**
     * Decode an example body. Postman variables outside a string (`"count": {{count}}`) become null, so the rest of
     * the body still tells its shape.
     * @return array{0: mixed}|null the value, wrapped so that a JSON `null` is not mistaken for a failure
     */
    private static function json(string $text): ?array
    {
        foreach ([$text, preg_replace('/(?<!")\{\{[^{}"]+}}(?!")/', 'null', $text)] as $candidate) {
            try {
                return [json_decode((string) $candidate, false, 512, JSON_THROW_ON_ERROR)];
            } catch (\JsonException) {
            }
        }
        return null;
    }

    /**
     * The schema of every example value: a value that was only ever `null` says nothing of its type, so it is left open.
     * @param array<string, mixed>|\stdClass $schema
     * @return array<string, mixed>|\stdClass
     */
    private static function open(array|\stdClass $schema): array|\stdClass
    {
        if ($schema instanceof \stdClass || ($schema['type'] ?? null) === 'null') {
            return new \stdClass();
        }
        if (isset($schema['properties']) && is_array($schema['properties'])) {
            $schema['properties'] = array_map(self::open(...), $schema['properties']);
        }
        if (isset($schema['items'])) {
            $schema['items'] = self::open($schema['items']);
        }
        return $schema;
    }

    /** @return array<string, mixed> the schema of one example value; no property is required */
    private static function infer(mixed $value): array
    {
        return match (true) {
            $value instanceof \stdClass => self::objectSchema($value),
            is_array($value) => ['type' => 'array', 'items' => array_reduce(
                $value,
                static fn (array|\stdClass|null $carry, mixed $item): array|\stdClass => $carry === null ? self::infer($item) : self::merge($carry, self::infer($item)),
            ) ?? new \stdClass()],
            is_int($value) => ['type' => 'integer'],
            is_float($value) => ['type' => 'number'],
            is_bool($value) => ['type' => 'boolean'],
            is_string($value) => ['type' => 'string'],
            default => ['type' => 'null'],
        };
    }

    /** @return array<string, mixed> */
    private static function objectSchema(\stdClass $value): array
    {
        $properties = [];
        foreach (get_object_vars($value) as $key => $child) {
            $properties[(string) $key] = self::infer($child);
        }
        return ['type' => 'object', 'properties' => $properties === [] ? new \stdClass() : $properties];
    }

    /**
     * The schema both examples fit: object properties are united, a null makes the other type nullable, an integer and
     * a number are a number, anything else that disagrees is left open.
     * @param array<string, mixed>|\stdClass $left
     * @param array<string, mixed>|\stdClass $right
     * @return array<string, mixed>|\stdClass
     */
    private static function merge(array|\stdClass $left, array|\stdClass $right): array|\stdClass
    {
        if ($left instanceof \stdClass || $right instanceof \stdClass) {
            return new \stdClass();
        }
        $leftTypes = (array) $left['type'];
        $rightTypes = (array) $right['type'];
        $nullable = in_array('null', $leftTypes, true) || in_array('null', $rightTypes, true);
        $leftTypes = array_values(array_diff($leftTypes, ['null']));
        $rightTypes = array_values(array_diff($rightTypes, ['null']));
        if ($leftTypes === []) {
            $merged = $right;
        } elseif ($rightTypes === []) {
            $merged = $left;
        } elseif ($leftTypes !== $rightTypes) {
            if (array_diff([...$leftTypes, ...$rightTypes], ['integer', 'number']) !== []) {
                return new \stdClass();
            }
            $merged = ['type' => 'number'];
        } elseif ($leftTypes === ['object']) {
            $properties = is_array($left['properties']) ? $left['properties'] : [];
            foreach (is_array($right['properties']) ? $right['properties'] : [] as $key => $schema) {
                $properties[$key] = isset($properties[$key]) ? self::merge($properties[$key], $schema) : $schema;
            }
            $merged = ['type' => 'object', 'properties' => $properties === [] ? new \stdClass() : $properties];
        } elseif ($leftTypes === ['array']) {
            // An empty list in one example says nothing about its items.
            $merged = ['type' => 'array', 'items' => match (true) {
                $left['items'] instanceof \stdClass => $right['items'],
                $right['items'] instanceof \stdClass => $left['items'],
                default => self::merge($left['items'], $right['items']),
            }];
        } else {
            $merged = $left;
        }
        if ($nullable) {
            $types = array_values(array_diff((array) $merged['type'], ['null']));
            $merged['type'] = $types === [] ? 'null' : [...$types, 'null'];
        }
        return $merged;
    }
}
