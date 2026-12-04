<?php
declare(strict_types=1);

namespace SDKGenerator\Generator\Diagnostics;

use SDKGenerator\Generator\Generation\PhpExecutableEmitter;
use SDKGenerator\Generator\Generation\PhpModelNameResolver;
use SDKGenerator\Generator\Parsing\SpecificationNormalizer;
use Symfony\Component\Yaml\Yaml;

/** String inspection stays in memory; explicit file inspection reads a confined local graph. */
final class DocumentInspector
{
    public function inspectFile(string $file, ?string $referenceRoot = null): array
    {
        try {
            return $this->inspectBundle((new \SDKGenerator\Generator\Parsing\LocalFileBundler())->bundle($file, $referenceRoot));
        } catch (\SDKGenerator\Generator\Parsing\FileReferenceException $exception) {
            return [
                'source' => realpath($file) ?: $file,
                'sourceSha256' => null,
                'status' => 'unsupported', 'normalized' => false, 'generatable' => false, 'strictlyAccepted' => false,
                'diagnostics' => [$exception->diagnostic],
            ];
        }
    }

    public function inspectBundle(\SDKGenerator\Generator\Parsing\DocumentBundle $bundle): array
    {
        $json = json_encode($bundle->document, JSON_THROW_ON_ERROR);
        $report = $this->inspect($json, sourceName: $bundle->source);
        $report['sourceSha256'] = $bundle->sourceSha256;
        $report['bundleSha256'] = hash('sha256', $json);
        $report['sources'] = $bundle->sources;
        $report['diagnostics'] = array_map($bundle->mapDiagnostic(...), $report['diagnostics']);
        return $report;
    }

    public function inspect(string $source, string $format = 'json', string $sourceName = '<input>'): array
    {
        $diagnostics = [];
        $normalized = false;
        $generated = false;
        try {
            $document = match ($format) {
                'json' => \SDKGenerator\Generator\Parsing\SpecificationData::json($source),
                'yaml' => \SDKGenerator\Generator\Parsing\SpecificationData::yaml($source),
                default => throw new \InvalidArgumentException("Unsupported input format: $format"),
            };
            if (!is_array($document) || array_is_list($document)) {
                throw new \InvalidArgumentException('API specification must be an object.');
            }
            $diagnostics = (new ContractAuditor())->audit(\SDKGenerator\Generator\Parsing\MediaRanges::resolve(\SDKGenerator\Generator\Parsing\EnumUnions::collapse($document)), $sourceName);
            $normalizer = new SpecificationNormalizer(repair: true);
            $contract = $format === 'yaml' ? $normalizer->fromYaml($source) : $normalizer->fromJson($source);
            $normalized = true;
            // A defect the generator repaired so the SDK can be built is an error for `--strict`, and the report says what it did.
            foreach ($normalizer->repairs() as $repair) {
                $diagnostics[] = new Diagnostic('repaired_defect', 'error', '', "{$repair['where']}: {$repair['message']}", $sourceName);
            }
            $emitter = new PhpExecutableEmitter('Inspection\\Probe', 'example/inspection-probe');
            $files = $emitter->emit($contract);
            foreach ($emitter->repairs() as $repair) {
                $diagnostics[] = new Diagnostic('repaired_defect', 'error', '', "{$repair['where']}: {$repair['message']}", $sourceName);
            }
            $generated = true;
            // A schema whose name PHP reserves is generated under another class name: never silently. An alias of a native
            // type has no class at all, so there is nothing to report for it.
            $schemas = isset($document['swagger']) ? '/definitions' : '/components/schemas';
            $names = new PhpModelNameResolver('Inspection\\Probe', $contract->models, [], ($contract->annotations['x-sdk-repair'] ?? false) === true);
            foreach ($names->renames() as $schema => $rename) {
                if (!isset($files[$names->path($schema)])) {
                    continue;
                }
                $diagnostics[] = new Diagnostic(
                    'renamed_reserved_class',
                    'warning',
                    JsonPointer::append($schemas, $schema),
                    "PHP has no class called {$rename['from']}: the class of the schema '$schema' is {$rename['to']}.",
                    $sourceName,
                );
            }
        } catch (\Throwable $exception) {
            $diagnostics[] = new Diagnostic($normalized ? 'generation_failed' : 'normalization_failed', 'error', '', $exception->getMessage(), $sourceName);
        }
        usort($diagnostics, static fn (Diagnostic $a, Diagnostic $b): int => [$a->pointer, $a->code, $a->operationId] <=> [$b->pointer, $b->code, $b->operationId]);
        $errors = count(array_filter($diagnostics, static fn (Diagnostic $diagnostic): bool => $diagnostic->severity === 'error'));
        return [
            'source' => $sourceName,
            'sourceSha256' => hash('sha256', $source),
            'status' => !$normalized ? 'unsupported' : ($diagnostics !== [] || !$generated ? 'partial' : 'supported'),
            'normalized' => $normalized,
            'generatable' => $generated,
            'strictlyAccepted' => $generated && $errors === 0,
            'diagnostics' => $diagnostics,
        ];
    }
}
