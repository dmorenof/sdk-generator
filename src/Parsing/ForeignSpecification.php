<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Parsing;

/**
 * Recognises a specification that is not OpenAPI or Swagger and converts it to the OpenAPI 3.1 document it describes:
 * a Postman collection, an HTTP Archive (HAR, read through the Postman conversion) or a RAML document. What a conversion
 * had to infer or leave out comes back as notes, which the generator reports as warnings with the format's code.
 */
final class ForeignSpecification
{
    /**
     * @param string $source the file's text
     * @param string|null $path where it was read from (RAML reads its `!include` and `uses` files next to it)
     * @param array<string, mixed>|null $postmanEnvironment a Postman environment whose values resolve the collection's variables
     * @return array{format: string, code: string, document: array<string, mixed>, notes: list<string>}|null null for OpenAPI or Swagger
     */
    public static function convert(string $source, ?string $path = null, ?array $postmanEnvironment = null): ?array
    {
        if (RamlDocument::matches($source)) {
            $raml = new RamlDocument();
            $document = $raml->toOpenApi($source, $path);
            return ['format' => 'RAML', 'code' => 'raml_conversion', 'document' => $document, 'notes' => $raml->notes()];
        }
        $trimmed = ltrim($source, "\xEF\xBB\xBF \t\r\n");
        if (!str_starts_with($trimmed, '{')) {
            return null;
        }
        $decoded = json_decode($trimmed, true);
        if (PostmanCollection::matches($decoded)) {
            $postman = new PostmanCollection();
            $document = $postman->toOpenApi($decoded, $postmanEnvironment);
            return ['format' => 'Postman collection', 'code' => 'postman_inference', 'document' => $document, 'notes' => $postman->notes()];
        }
        if (HarArchive::matches($decoded)) {
            $har = new HarArchive();
            $collection = $har->toPostman($decoded);
            $postman = new PostmanCollection();
            $document = $postman->toOpenApi($collection, $postmanEnvironment);
            return ['format' => 'HTTP Archive', 'code' => 'har_inference', 'document' => $document, 'notes' => [...$har->notes(), ...$postman->notes()]];
        }
        return null;
    }
}
