<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Parsing;

use InvalidArgumentException;

/**
 * Reads an HTTP Archive (HAR 1.2: what a browser's developer tools, a proxy such as mitmproxy or Charles, or Playwright
 * record) and writes the Postman collection it shows, which {@see PostmanCollection} turns into OpenAPI. A capture is a
 * list of calls that happened, so it is read as examples, like a collection:
 * - what is not an API call (pages, scripts, styles, images, fonts, CORS preflights, failed calls) is left out;
 * - only the API's host and its sibling hosts (`api.example.com` and `auth.example.com`) are kept; others are listed;
 * - a path segment that is a number, a UUID or a long identifier (`/books/42`) is a path parameter (`/books/{bookId}`);
 * - every call of one method and path is one operation: their queries are united and their answers are its examples;
 * - credentials are read only for their kind (`Authorization: Bearer` is a bearer token); no value is copied.
 * Each inference is reported by {@see notes()} and documented in docs/HAR.md.
 */
final class HarArchive
{
    /** @var array<string, array<int, true>> for each call path (see key()), the indexes of its word segments that are values */
    private array $wordValues = [];
    /** @var array<string, true> every called path, with its identifiers and values blurred (see mask()) */
    private array $called = [];
    /** What a browser fetches to show a page, not to call an API. */
    private const array PAGE_RESOURCES = ['document', 'stylesheet', 'image', 'media', 'font', 'script', 'manifest', 'texttrack', 'websocket', 'ping', 'preflight', 'eventsource'];
    /** Headers the client (a browser, an HTTP library) writes on its own: not parameters of the API. */
    private const array CLIENT_HEADERS = ['accept-encoding', 'accept-language', 'connection', 'referer', 'origin', 'pragma', 'cache-control', 'dnt',
        'upgrade-insecure-requests', 'priority', 'te', 'if-none-match', 'if-modified-since', 'keep-alive', 'x-requested-with', 'cookie'];
    /** Header names that carry an API key. */
    private const array KEY_HEADERS = ['x-api-key', 'api-key', 'apikey', 'x-apikey', 'x-auth-token', 'ocp-apim-subscription-key'];

    /** @var list<string> */
    private array $notes = [];

    public static function matches(mixed $document): bool
    {
        return is_array($document) && is_array($document['log'] ?? null) && is_array($document['log']['entries'] ?? null);
    }

    /**
     * What the reading had to infer or leave out, one sentence each.
     * @return list<string>
     */
    public function notes(): array
    {
        return array_values(array_unique($this->notes));
    }

    /**
     * @param array<string, mixed> $archive the HAR decoded as associative arrays
     * @return array<string, mixed> a Postman v2.1 collection
     */
    public function toPostman(array $archive): array
    {
        if (!self::matches($archive)) {
            throw new InvalidArgumentException('Not an HTTP Archive: it has no log.entries.');
        }
        $this->notes = [];
        $calls = [];
        $skipped = 0;
        $cookies = false;
        foreach ($archive['log']['entries'] as $entry) {
            $call = is_array($entry) ? $this->call($entry) : null;
            if ($call === null) {
                $skipped++;
                continue;
            }
            $cookies = $cookies || $call['cookies'];
            $calls[] = $call;
        }
        if ($skipped > 0) {
            $this->notes[] = "$skipped recorded requests are not API calls (pages, scripts, styles, images, fonts, CORS preflights, failed calls) and are left out.";
        }
        if ($calls === []) {
            throw new InvalidArgumentException('The HTTP Archive records no API call: only pages, scripts, styles, images, fonts or failed requests.');
        }

        // The API is the host most calls went to, with its sibling hosts (same last two labels).
        $hosts = array_count_values(array_column($calls, 'host'));
        arsort($hosts);
        $main = (string) array_key_first($hosts);
        $site = self::site($main);
        $others = [];
        $calls = array_values(array_filter($calls, static function (array $call) use ($site, &$others): bool {
            if (self::site($call['host']) === $site) {
                return true;
            }
            $others[$call['host']] = true;
            return false;
        }));
        if ($others !== []) {
            ksort($others);
            $this->notes[] = 'Calls to other sites are left out: ' . implode(', ', array_keys($others)) . '. Record only the API, or keep its calls, to read them.';
        }
        if ($cookies) {
            $this->notes[] = 'Some calls sent cookies: a session cookie is the browser\'s, not a parameter, so it is not part of the SDK.';
        }

        $origin = (string) array_values(array_filter($calls, static fn (array $call): bool => $call['host'] === $main))[0]['origin'];
        $base = $this->basePath(array_values(array_filter($calls, static fn (array $call): bool => $call['origin'] === $origin)));
        $this->detectValues($calls);
        $operations = [];
        foreach ($calls as $call) {
            [$template, $variables] = $this->template($call['segments'], $call['origin'] === $origin ? count($base) : 0, $call);
            $key = $call['method'] . ' ' . $call['origin'] . $template;
            if (!isset($operations[$key])) {
                $operations[$key] = ['call' => $call, 'template' => $template, 'variables' => $variables, 'query' => [], 'responses' => [], 'body' => null];
            }
            $operation = &$operations[$key];
            // A key repeated in one call (`tag=a&tag=b`) stays repeated, so it is read as a list; keys of other calls are added.
            $counts = array_count_values(array_column($call['query'], 'key'));
            $known = array_count_values(array_column($operation['query'], 'key'));
            foreach ($call['query'] as $pair) {
                if (($known[$pair['key']] ?? 0) < ($counts[$pair['key']] ?? 0)) {
                    $operation['query'][] = $pair;
                    $known[$pair['key']] = ($known[$pair['key']] ?? 0) + 1;
                }
            }
            $operation['body'] ??= $call['body'];
            $operation['responses'][] = $call['response'];
            unset($operation);
        }

        $items = [];
        $variables = [];
        foreach ($operations as $operation) {
            $call = $operation['call'];
            $local = $call['origin'] === $origin && $base !== [];
            $prefix = $local ? '{{baseUrl}}' : $call['origin'];
            $path = $operation['template'];
            $raw = $prefix . $path;
            $request = [
                'method' => $call['method'],
                'header' => $call['headers'],
                'url' => [
                    'raw' => $raw,
                    'host' => [$prefix],
                    'path' => array_values(array_filter(explode('/', $path), static fn (string $part): bool => $part !== '')),
                    'query' => $operation['query'],
                    'variable' => $operation['variables'],
                ],
            ];
            if ($call['auth'] !== null) {
                $request['auth'] = $call['auth'];
            }
            if ($operation['body'] !== null) {
                $request['body'] = $operation['body'];
            }
            $items[] = ['name' => $call['method'] . ' ' . preg_replace('/:([A-Za-z0-9_]+)/', '{$1}', $path), 'request' => $request, 'response' => $operation['responses']];
        }
        if ($base !== []) {
            $variables[] = ['key' => 'baseUrl', 'value' => $origin . '/' . implode('/', $base)];
        }
        return [
            'info' => ['name' => (string) preg_replace('/^www\./', '', $main), 'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json'],
            'item' => $items,
            'variable' => $variables,
        ];
    }

    /**
     * One recorded call, or null when it is not an API call.
     * @param array<string, mixed> $entry
     * @return array<string, mixed>|null
     */
    private function call(array $entry): ?array
    {
        $request = is_array($entry['request'] ?? null) ? $entry['request'] : [];
        $response = is_array($entry['response'] ?? null) ? $entry['response'] : [];
        $method = strtoupper((string) ($request['method'] ?? 'GET'));
        $parts = parse_url((string) ($request['url'] ?? ''));
        $status = (int) ($response['status'] ?? 0);
        $type = strtolower((string) ($entry['_resourceType'] ?? ''));
        $media = self::media(self::header($response['headers'] ?? [], 'content-type') ?? (string) ($response['content']['mimeType'] ?? ''));
        if ($parts === false || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || !isset($parts['host'])
            || $status === 0 || $method === 'OPTIONS' || in_array($type, self::PAGE_RESOURCES, true)
            || preg_match('#^(image|font|audio|video)/|^text/(css|javascript)$|javascript$|^application/wasm$#', $media) === 1
            || ($method === 'GET' && $media === 'text/html')) {
            return null;
        }
        $headers = [];
        $auth = null;
        $cookies = false;
        foreach (is_array($request['headers'] ?? null) ? $request['headers'] : [] as $header) {
            $name = trim((string) ($header['name'] ?? ''));
            $lower = strtolower($name);
            if ($name === '' || str_starts_with($name, ':') || str_starts_with($lower, 'sec-')) {
                continue;
            }
            $value = (string) ($header['value'] ?? '');
            if ($lower === 'cookie') {
                $cookies = true;
                continue;
            }
            if ($lower === 'authorization') {
                $scheme = strtolower(explode(' ', trim($value))[0]);
                $auth = match ($scheme) {
                    'bearer' => ['type' => 'bearer'],
                    'basic' => ['type' => 'basic'],
                    default => null,
                };
                if ($auth === null) {
                    $this->notes[] = "$method {$parts['path']}: the `Authorization: $scheme` scheme is not known; the call is generated without it.";
                }
                continue;
            }
            if (in_array($lower, self::KEY_HEADERS, true)) {
                $auth = ['type' => 'apikey', 'apikey' => [['key' => 'key', 'value' => $name], ['key' => 'in', 'value' => 'header']]];
                continue;
            }
            if (in_array($lower, self::CLIENT_HEADERS, true)) {
                continue;
            }
            // The value is an example of its type only; it is not copied into the SDK.
            $headers[] = ['key' => $name, 'value' => $value];
        }
        $query = [];
        foreach (is_array($request['queryString'] ?? null) ? $request['queryString'] : [] as $pair) {
            if (is_array($pair) && (string) ($pair['name'] ?? '') !== '') {
                $query[] = ['key' => (string) $pair['name'], 'value' => (string) ($pair['value'] ?? '')];
            }
        }
        if ($query === [] && isset($parts['query'])) {
            foreach (explode('&', $parts['query']) as $pair) {
                [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
                if ($key !== '') {
                    $query[] = ['key' => urldecode($key), 'value' => urldecode($value)];
                }
            }
        }
        $origin = $parts['scheme'] . '://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $segments = array_values(array_filter(explode('/', $parts['path'] ?? ''), static fn (string $part): bool => $part !== ''));
        return [
            'method' => $method,
            'host' => strtolower($parts['host']),
            'origin' => $origin,
            'segments' => array_map('rawurldecode', $segments),
            'query' => $query,
            'headers' => $headers,
            'auth' => $auth,
            'cookies' => $cookies,
            'body' => self::body($request['postData'] ?? null),
            'response' => self::response($response, $status, $media),
        ];
    }

    /**
     * @param mixed $data the request's postData
     * @return array<string, mixed>|null a Postman body
     */
    private static function body(mixed $data): ?array
    {
        if (!is_array($data)) {
            return null;
        }
        $media = self::media((string) ($data['mimeType'] ?? ''));
        $params = is_array($data['params'] ?? null) ? $data['params'] : [];
        $text = (string) ($data['text'] ?? '');
        if ($media === 'application/x-www-form-urlencoded') {
            $fields = [];
            foreach ($params as $param) {
                $fields[] = ['key' => (string) ($param['name'] ?? ''), 'value' => (string) ($param['value'] ?? '')];
            }
            if ($fields === []) {
                parse_str($text, $parsed);
                foreach ($parsed as $key => $value) {
                    $fields[] = ['key' => (string) $key, 'value' => is_scalar($value) ? (string) $value : ''];
                }
            }
            return ['mode' => 'urlencoded', 'urlencoded' => $fields];
        }
        if ($media === 'multipart/form-data') {
            $fields = [];
            foreach ($params as $param) {
                $file = isset($param['fileName']) && $param['fileName'] !== '';
                $fields[] = ['key' => (string) ($param['name'] ?? ''), 'type' => $file ? 'file' : 'text', 'value' => $file ? '' : (string) ($param['value'] ?? '')];
            }
            return ['mode' => 'formdata', 'formdata' => $fields];
        }
        if (trim($text) === '') {
            return null;
        }
        if ($media === 'application/octet-stream') {
            return ['mode' => 'file', 'file' => []];
        }
        $language = match (true) {
            $media === 'application/json' || str_ends_with($media, '+json') => 'json',
            str_ends_with($media, 'xml') => 'xml',
            $media === 'text/html' => 'html',
            default => 'text',
        };
        return ['mode' => 'raw', 'raw' => $text, 'options' => ['raw' => ['language' => $language]]];
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed> a Postman saved example
     */
    private static function response(array $response, int $status, string $media): array
    {
        $content = is_array($response['content'] ?? null) ? $response['content'] : [];
        $text = (string) ($content['text'] ?? '');
        if (($content['encoding'] ?? '') === 'base64') {
            $text = (string) base64_decode($text, true);
        }
        $example = ['code' => $status, 'status' => (string) ($response['statusText'] ?? ''), 'body' => $text];
        if ($media !== '') {
            $example['header'] = [['key' => 'Content-Type', 'value' => $media]];
        }
        return $example;
    }

    /**
     * The path with identifiers turned into Postman path variables (`/books/42` is `/books/:bookId`).
     * @param list<string> $segments
     * @return array{0: string, 1: list<array{key: string, value: string}>}
     */
    private function template(array $segments, int $skip, array $call = []): array
    {
        $written = [];
        $variables = [];
        $names = [];
        $previousName = null;
        foreach ($segments as $index => $segment) {
            if ($index < $skip) {
                continue;
            }
            $values = $call === [] ? [] : ($this->wordValues[self::key($call)] ?? []);
            if (isset($values[$index])) {
                // A value right after another value is the one below it (`/breed/:breed/:subBreed`).
                $words = preg_split('/[^A-Za-z0-9]+/', $segments[$index - 1], -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $name = isset($values[$index - 1]) && $previousName !== null ? 'sub' . ucfirst($previousName)
                    : ($words === [] || preg_match('/^[A-Za-z]/', $words[0]) !== 1 ? 'value'
                    : lcfirst(implode('', array_map(static fn (string $word): string => ucfirst(strtolower($word)), [...array_slice($words, 0, -1), PostmanCollection::singular(end($words))]))));
                $unique = $name;
                for ($counter = 2; isset($names[$unique]); $counter++) {
                    $unique = $name . $counter;
                }
                $names[$unique] = true;
                $written[] = ':' . $unique;
                $variables[] = ['key' => $unique, 'value' => $segment];
                $previousName = $unique;
                continue;
            }
            $previousName = null;
            if (!self::identifier($segment)) {
                $written[] = $segment;
                continue;
            }
            $previous = $index > 0 && !self::identifier($segments[$index - 1]) ? $segments[$index - 1] : '';
            $words = preg_split('/[^A-Za-z0-9]+/', $previous, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            // A small number after a singular word that is also called on its own (`/image/random` and `/image/random/3`)
            // says how many, not which one.
            $count = $call !== [] && $previous !== '' && preg_match('/^[0-9]{1,3}$/', $segment) === 1
                && PostmanCollection::singular($previous) === $previous && !str_ends_with(strtolower($previous), 's')
                && isset($this->called[self::mask($call, -1, $values, $index)]);
            $name = $count ? 'count' : ($words === [] || preg_match('/^[A-Za-z]/', $words[0]) !== 1 ? 'id'
                : lcfirst(implode('', array_map(static fn (string $word): string => ucfirst(strtolower($word)), [...array_slice($words, 0, -1), PostmanCollection::singular(end($words))]))) . 'Id');
            $unique = $name;
            for ($counter = 2; isset($names[$unique]); $counter++) {
                $unique = $name . $counter;
            }
            $names[$unique] = true;
            $written[] = ':' . $unique;
            $variables[] = ['key' => $unique, 'value' => $segment];
        }
        return ['/' . implode('/', $written), $variables];
    }

    /**
     * The path segments every call of the API's main host starts with (`/api/v2`), which are its server's base path.
     * @param list<array<string, mixed>> $calls
     * @return list<string>
     */
    private function basePath(array $calls): array
    {
        $common = null;
        foreach ($calls as $call) {
            $segments = $call['segments'];
            if ($common === null) {
                $common = $segments;
                continue;
            }
            $length = 0;
            while ($length < count($common) && $length < count($segments) && $common[$length] === $segments[$length]) {
                $length++;
            }
            $common = array_slice($common, 0, $length);
        }
        $common ??= [];
        // The base path stops before an identifier, and keeps at least one segment for every call.
        $base = [];
        foreach ($common as $index => $segment) {
            // A short number right after a version that every call has (TheMealDB's test key: `/api/json/v1/1`) is part
            // of the address, not an identifier.
            $keyAfterVersion = $index > 0 && preg_match('/^v[0-9]+$/', $common[$index - 1]) === 1 && preg_match('/^[0-9]{1,3}$/', $segment) === 1;
            if (self::identifier($segment) && !$keyAfterVersion) {
                break;
            }
            $base[] = $segment;
        }
        $shortest = min(array_map(static fn (array $call): int => count($call['segments']), $calls));
        return count($calls) < 2 ? [] : array_slice($base, 0, max(0, min(count($base), $shortest - 1)));
    }

    /**
     * The call's method and path with one segment left out and identifiers blurred (`GET /name/*`): calls with the same
     * mask differ at most in that segment.
     * @param array<string, mixed> $call
     */
    private static function mask(array $call, int $index, array $values = [], ?int $length = null): string
    {
        $parts = [];
        foreach (array_slice($call['segments'], 0, $length) as $position => $segment) {
            $parts[] = $position === $index ? '*' : (self::identifier($segment) || isset($values[$position]) ? '#' : $segment);
        }
        return $call['method'] . ' ' . $call['origin'] . '/' . implode('/', $parts);
    }

    /**
     * A segment that cannot be a word value: the first one, an identifier, one after an identifier, or a collection
     * named right before an identifier (`/books/1`).
     * @param list<string> $segments
     * @param array<int, true> $values
     */
    private static function fixed(array $segments, int $index, array $values): bool
    {
        return $index === 0 || isset($values[$index]) || self::identifier($segments[$index])
            || self::identifier($segments[$index - 1])
            || (isset($segments[$index + 1]) && self::identifier($segments[$index + 1]));
    }

    /** @param array<string, mixed> $call */
    private static function key(array $call): string
    {
        return $call['method'] . ' ' . $call['origin'] . '/' . implode('/', $call['segments']);
    }

    /**
     * The word segments that are values. A word that changes between calls whose path is otherwise the same
     * (`/name/spain`, `/name/peru`) is a value, unless the words are ones the archive also uses at another place in a path
     * (`/breed/hound/images` and `/breed/hound/list` are two resources). Once a place holds values, another word there that
     * is used nowhere else is one too (`/breed/bulldog/french/images`), which in turn lets the place below it be compared.
     * @param list<array<string, mixed>> $calls
     */
    private function detectValues(array $calls): void
    {
        $this->wordValues = [];
        $this->called = [];
        $places = [];
        foreach ($calls as $call) {
            foreach ($call['segments'] as $index => $segment) {
                $places[$segment][$index] = true;
            }
        }
        $established = [];
        $noted = [];
        do {
            $changed = false;
            $seen = [];
            foreach ($calls as $call) {
                $values = $this->wordValues[self::key($call)] ?? [];
                foreach ($call['segments'] as $index => $segment) {
                    if (self::fixed($call['segments'], $index, $values)) {
                        continue;
                    }
                    $seen[self::mask($call, $index, $values)][$segment] = true;
                }
            }
            foreach ($calls as $call) {
                $key = self::key($call);
                $values = $this->wordValues[$key] ?? [];
                foreach ($call['segments'] as $index => $segment) {
                    if (self::fixed($call['segments'], $index, $values)) {
                        continue;
                    }
                    $mask = self::mask($call, $index, $values);
                    $words = array_keys($seen[$mask] ?? []);
                    $alone = static fn (string $word): bool => count($places[$word] ?? []) === 1;
                    $prefix = self::mask($call, $index, $values, $index + 1);
                    $compared = count($words) >= 2 && count(array_filter($words, $alone)) === count($words);
                    if (!$compared && !(isset($established[$prefix]) && $alone($segment))) {
                        continue;
                    }
                    $this->wordValues[$key][$index] = true;
                    $values[$index] = true;
                    $established[$prefix] = true;
                    $changed = true;
                    if ($compared && !isset($noted[$mask])) {
                        $noted[$mask] = true;
                        $this->notes[] = 'The path segment that changes between calls to ' . $mask . ' (' . implode(', ', array_slice($words, 0, 3)) . ') is read as a parameter.';
                    }
                }
            }
        } while ($changed);
        foreach ($calls as $call) {
            $this->called[self::mask($call, -1, $this->wordValues[self::key($call)] ?? [])] = true;
        }
    }

    /** A number, a UUID, a long hexadecimal or a long mixed identifier (`cus_9s6XKzkNRiz8i3`), not a word. */
    private static function identifier(string $segment): bool
    {
        return preg_match('/^-?[0-9]+$/', $segment) === 1
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $segment) === 1
            || preg_match('/^[0-9a-f]{16,}$/i', $segment) === 1
            || (strlen($segment) >= 10 && preg_match('/^[A-Za-z0-9_.:-]+$/', $segment) === 1 && preg_match('/[0-9]/', $segment) === 1
                && preg_match('/[A-Za-z]/', $segment) === 1 && preg_match('/^v[0-9]+(\.[0-9]+)*$/', $segment) !== 1);
    }

    /** The last two labels of a host (`api.example.com` is `example.com`), or the host itself for an address. */
    private static function site(string $host): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false || !str_contains($host, '.')) {
            return $host;
        }
        return implode('.', array_slice(explode('.', $host), -2));
    }

    private static function media(string $type): string
    {
        return strtolower(trim(explode(';', $type)[0]));
    }

    private static function header(mixed $headers, string $name): ?string
    {
        foreach (is_array($headers) ? $headers : [] as $header) {
            if (is_array($header) && strtolower((string) ($header['name'] ?? '')) === $name) {
                return (string) ($header['value'] ?? '');
            }
        }
        return null;
    }
}
