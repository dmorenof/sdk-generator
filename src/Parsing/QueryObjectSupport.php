<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Parsing;

use SDKGenerator\Generator\Contract\ModelDefinition;
use SDKGenerator\Generator\Contract\SchemaDefinition;
use SDKGenerator\Generator\Contract\SchemaKind;
use SDKGenerator\Generator\Contract\ParameterDefinition;
use SDKGenerator\Generator\Contract\ParameterSerialization;

/** Flat scalar OpenAPI parameter objects share schemas across deepObject/form/simple. */
final class QueryObjectSupport
{
    /** @param list<ModelDefinition> $models */
    public static function nullable(SchemaDefinition $schema, array $models): bool
    {
        return SchemaReferences::resolve($schema, $models)->nullable;
    }

    /**
     * The wire format of an object parameter. A `deepObject` whose data is not a flat object of scalars is `nested` when the
     * parameter and its models are given.
     *
     * @param list<ModelDefinition> $models
     */
    public static function format(ParameterSerialization $options, string $location, ?ParameterDefinition $parameter = null, array $models = []): ?string
    {
        $format = self::plainFormat($options, $location);
        return $format === 'deepObject' && $parameter !== null && self::nested($parameter, $models) ? 'nested' : $format;
    }

    private static function plainFormat(ParameterSerialization $options, string $location): ?string
    {
        if ($options->collectionFormat !== null || $options->collectionFormatDefault !== null) {
            return null;
        }
        if ($location === 'query') {
            if ($options->style === 'deepObject') {
                return $options->explode === true ? 'deepObject' : null;
            }
            return in_array($options->style, [null, 'form'], true)
                ? ($options->explode === false ? 'form-object' : 'form-object-explode') : null;
        }
        if ($location === 'path' && QueryArraySupport::pathFormat($options, 'object') !== null) {
            return QueryArraySupport::pathFormat($options, 'object');
        }
        return in_array($location, ['path', 'header'], true) && in_array($options->style, [null, 'simple'], true)
            ? ($options->explode === true ? 'object-explode' : 'object') : null;
    }

    /** @param list<ModelDefinition> $models */
    public static function supported(ParameterDefinition $parameter, array $models): bool
    {
        return self::flat($parameter, $models) || self::nested($parameter, $models);
    }

    /**
     * A query `deepObject` whose data is more than one level of scalars: objects, lists and unions, at any depth.
     *
     * @param list<ModelDefinition> $models
     */
    public static function nested(ParameterDefinition $parameter, array $models): bool
    {
        if ($parameter->location !== 'query' || self::plainFormat($parameter->serialization, 'query') !== 'deepObject'
            || $parameter->content !== [] || $parameter->serialization->allowEmptyValue === true || $parameter->serialization->allowReserved === true
            || !self::key($parameter->wireName, true) || self::flat($parameter, $models)
            || !NestedSupport::schema($parameter->schema, $models)) {
            return false;
        }
        try { $kind = SchemaReferences::resolve($parameter->schema, $models)->kind; }
        catch (\InvalidArgumentException) { return false; }
        return !in_array($kind, [SchemaKind::String, SchemaKind::Integer, SchemaKind::Number, SchemaKind::Boolean], true);
    }

    /** @param list<ModelDefinition> $models */
    private static function flat(ParameterDefinition $parameter, array $models): bool
    {
        $format = self::plainFormat($parameter->serialization, $parameter->location);
        if ($format === null || $parameter->content !== []
            || ($parameter->location !== 'query' && ($parameter->serialization->allowReserved === true || $parameter->serialization->allowEmptyValue === true))
            || !self::key($parameter->wireName, $format === 'deepObject')) {
            return false;
        }
        try { $schema = SchemaReferences::resolve($parameter->schema, $models); }
        catch (\InvalidArgumentException) { return false; }
        if ($schema === null || $schema->kind !== SchemaKind::Object || $schema->discriminator !== null
            || ($parameter->location !== 'query' && $schema->nullable) || $schema->enumValues !== []
            || ($schema->additionalProperties !== false && !($schema->additionalProperties instanceof SchemaDefinition))) {
            return false;
        }
        foreach ($schema->properties as $property) {
            if (!self::key($property->wireName, $format === 'deepObject') || !self::scalar($property->schema, $models)) {
                return false;
            }
        }
        return !($schema->additionalProperties instanceof SchemaDefinition) || self::scalar($schema->additionalProperties, $models);
    }

    private static function scalar(SchemaDefinition $schema, array $models): bool
    {
        try { $schema = SchemaReferences::resolve($schema, $models); }
        catch (\InvalidArgumentException) { return false; }
        return !$schema->nullable && in_array($schema->kind, [SchemaKind::String, SchemaKind::Integer, SchemaKind::Number, SchemaKind::Boolean], true)
            && ($schema->enumValues === [] || in_array($schema->kind, [SchemaKind::String, SchemaKind::Integer], true));
    }

    public static function rawSupported(array $parameter, array $document): bool
    {
        $location = $parameter['in'] ?? '';
        if (isset($document['swagger']) || !is_string($location)
            || isset($parameter['content']) || isset($parameter['collectionFormat'])
            || ($location !== 'query' && (($parameter['allowReserved'] ?? false) !== false || ($parameter['allowEmptyValue'] ?? false) !== false))
            || !is_string($parameter['name'] ?? null)
            || (isset($parameter['style']) && !is_string($parameter['style']))
            || (isset($parameter['explode']) && !is_bool($parameter['explode']))
            || self::plainFormat(new ParameterSerialization(style: $parameter['style'] ?? null, explode: $parameter['explode'] ?? null), $location) === null) {
            return false;
        }
        $deep = ($parameter['style'] ?? null) === 'deepObject';
        if (!self::key($parameter['name'], $deep)) { return false; }
        $schema = $parameter['schema'] ?? null;
        if ($deep && $location === 'query' && $schema !== null && self::rawNested($schema, $parameter, $document)) { return true; }
        if (is_array($schema) && isset($schema['$ref'])) {
            try {
                $schema = SchemaReferences::raw($schema, $document);
            } catch (\InvalidArgumentException|\TypeError) {
                return false;
            }
        }
        if (!is_array($schema) || array_key_exists('enum', $schema)
            || ($location !== 'query' && ((is_array($schema['type'] ?? null)) || ($schema['nullable'] ?? false) !== false))
            || !in_array($schema['type'] ?? null, ['object', ['object', 'null'], ['null', 'object'], null], true)
            || isset($schema['discriminator'])
            || isset($schema['allOf']) || isset($schema['oneOf']) || isset($schema['anyOf'])) {
            return false;
        }
        foreach ($schema['properties'] ?? [] as $name => $property) {
            if (!self::key((string) $name, $deep) || !is_array($property) || !self::rawScalar($property, $document)) {
                return false;
            }
        }
        $additional = $schema['additionalProperties'] ?? null;
        return $additional === false || (is_array($additional) && self::rawScalar($additional, $document));
    }

    /** The raw counterpart of {@see nested()}: a `deepObject` query parameter of any depth, never a plain scalar. */
    private static function rawNested(mixed $schema, array $parameter, array $document): bool
    {
        if (($parameter['allowReserved'] ?? false) !== false || ($parameter['allowEmptyValue'] ?? false) !== false) {
            return false;
        }
        $resolved = $schema;
        if (is_array($resolved) && isset($resolved['$ref'])) {
            try { $resolved = SchemaReferences::raw($resolved, $document); }
            catch (\InvalidArgumentException|\TypeError) { return false; }
        }
        return is_array($resolved) && !in_array($resolved['type'] ?? null, ['string', 'integer', 'number', 'boolean'], true)
            && NestedSupport::raw($resolved, $document);
    }

    private static function rawScalar(array $schema, array $document): bool
    {
        try { $schema = SchemaReferences::raw($schema, $document); }
        catch (\InvalidArgumentException|\TypeError) { return false; }
        return in_array($schema['type'] ?? null, ['string', 'integer', 'number', 'boolean'], true)
            && !($schema['nullable'] ?? false)
            && (!array_key_exists('enum', $schema) || ($schema['enum'] !== [] && in_array($schema['type'], ['string', 'integer'], true)));
    }

    private static function key(string $key, bool $deep = true): bool
    {
        return $key !== '' && (!$deep || strpbrk($key, '[]') === false);
    }
}
