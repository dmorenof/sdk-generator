<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Parsing;

/**
 * A `content` key may be a media type range (OpenAPI: "a media type or media type range"): `*\/*` and `application/*` are
 * what Spring and other server frameworks write when they do not narrow what they produce or consume. When a body is
 * described only by ranges, the SDK has to pick one concrete media type to send and to ask for:
 *
 * - a binary schema (`type: string, format: binary`, or Swagger's `type: file`) is `application/octet-stream`;
 * - a string schema under `text/*` is `text/plain`;
 * - anything else under `*\/*`, `application/*` or `application/*+json` is `application/json`.
 *
 * A content map that already names a concrete media type is left as it is: the concrete one is what the SDK speaks.
 * Other ranges (`image/*`, `text/*` with a model) are left alone and keep failing where they did.
 */
final class MediaRanges
{
    /**
     * @param array<mixed> $document
     * @return array<mixed>
     */
    public static function resolve(array $document): array
    {
        $swagger = isset($document['swagger']);
        if (!$swagger) {
            foreach (['requestBodies', 'responses'] as $section) {
                foreach (is_array($document['components'][$section] ?? null) ? $document['components'][$section] : [] as $name => $definition) {
                    if (is_array($definition) && is_array($definition['content'] ?? null)) {
                        $document['components'][$section][$name]['content'] = self::content($definition['content']);
                    }
                }
            }
        }
        foreach (['paths', 'webhooks'] as $root) {
            foreach (is_array($document[$root] ?? null) ? $document[$root] : [] as $path => $item) {
                if (!is_array($item)) {
                    continue;
                }
                foreach ($item as $method => $operation) {
                    if (!is_array($operation) || !in_array($method, ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace', 'query'], true)) {
                        continue;
                    }
                    $document[$root][$path][$method] = $swagger ? self::swaggerOperation($operation, $document) : self::operation($operation);
                }
            }
        }
        // The document's own lists last: each operation has already read them as written.
        foreach ($swagger ? ['consumes', 'produces'] : [] as $key) {
            if (is_array($document[$key] ?? null)) {
                $document[$key] = self::swaggerList($document[$key], false);
            }
        }
        return $document;
    }

    /**
     * @param array<mixed> $operation
     * @return array<mixed>
     */
    private static function operation(array $operation): array
    {
        if (is_array($operation['requestBody']['content'] ?? null)) {
            $operation['requestBody']['content'] = self::content($operation['requestBody']['content']);
        }
        foreach (is_array($operation['responses'] ?? null) ? $operation['responses'] : [] as $status => $response) {
            if (is_array($response) && is_array($response['content'] ?? null)) {
                $operation['responses'][$status]['content'] = self::content($response['content']);
            }
        }
        return $operation;
    }

    /**
     * @param array<mixed> $operation
     * @param array<mixed> $document
     * @return array<mixed>
     */
    private static function swaggerOperation(array $operation, array $document): array
    {
        $consumes = $operation['consumes'] ?? $document['consumes'] ?? null;
        if (is_array($consumes) && self::onlyRanges($consumes)) {
            // Form fields are a form (multipart when one is a file); a body parameter is JSON.
            $form = null;
            foreach (is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [] as $parameter) {
                if (is_array($parameter) && ($parameter['in'] ?? null) === 'formData') {
                    $form = ($parameter['type'] ?? null) === 'file' || $form === 'multipart/form-data' ? 'multipart/form-data' : 'application/x-www-form-urlencoded';
                }
            }
            $resolved = $form !== null ? [$form] : self::swaggerList($consumes, false);
            if ($resolved !== $consumes) {
                $operation['consumes'] = $resolved;
            }
        }
        $produces = $operation['produces'] ?? $document['produces'] ?? null;
        if (!is_array($produces) || !self::onlyRanges($produces)) {
            return $operation;
        }
        // `produces` is for the whole operation: a file answer makes it bytes, anything else JSON.
        $file = false;
        foreach (is_array($operation['responses'] ?? null) ? $operation['responses'] : [] as $response) {
            $file = $file || (is_array($response) && ($response['schema']['type'] ?? null) === 'file');
        }
        $resolved = self::swaggerList($produces, $file);
        if ($resolved !== $produces) {
            $operation['produces'] = $resolved;
        }
        return $operation;
    }

    /**
     * @param array<mixed> $mediaTypes
     * @return array<mixed>
     */
    private static function swaggerList(array $mediaTypes, bool $binary): array
    {
        if (!self::onlyRanges($mediaTypes)) {
            return $mediaTypes;
        }
        foreach ($mediaTypes as $media) {
            if (self::coversJson((string) $media)) {
                return [$binary ? 'application/octet-stream' : 'application/json'];
            }
        }
        return $mediaTypes;
    }

    /**
     * @param array<mixed> $content
     * @return array<mixed>
     */
    private static function content(array $content): array
    {
        if ($content === [] || !self::onlyRanges(array_keys($content))) {
            return $content;
        }
        foreach ($content as $range => $definition) {
            $schema = is_array($definition) ? ($definition['schema'] ?? null) : null;
            $concrete = self::concrete((string) $range, $schema);
            if ($concrete !== null) {
                return [$concrete => $definition];
            }
        }
        return $content;
    }

    private static function concrete(string $range, mixed $schema): ?string
    {
        $binary = is_array($schema) && ($schema['type'] ?? null) === 'string'
            && (($schema['format'] ?? null) === 'binary' || isset($schema['contentMediaType']));
        $type = strtolower(trim(explode(';', $range, 2)[0]));
        if ($type === 'text/*') {
            return is_array($schema) && ($schema['type'] ?? null) === 'string' && !$binary ? 'text/plain' : null;
        }
        if (!self::coversJson($type)) {
            return null;
        }
        return $binary ? 'application/octet-stream' : 'application/json';
    }

    private static function coversJson(string $media): bool
    {
        return in_array(strtolower(trim(explode(';', $media, 2)[0])), ['*/*', 'application/*', 'application/*+json'], true);
    }

    /** @param array<mixed> $mediaTypes */
    private static function onlyRanges(array $mediaTypes): bool
    {
        if ($mediaTypes === []) {
            return false;
        }
        foreach ($mediaTypes as $media) {
            if (!is_string($media) || !str_contains(explode(';', $media, 2)[0], '*')) {
                return false;
            }
        }
        return true;
    }
}
