<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Contract;

final readonly class PropertyDefinition
{
    public function __construct(
        public string $wireName,
        public SchemaDefinition $schema,
        public bool $required,
    ) {}
}
