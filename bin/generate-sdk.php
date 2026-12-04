#!/usr/bin/env php
<?php
declare(strict_types=1);

require $_composer_autoload_path ?? __DIR__ . '/../vendor/autoload.php';

use SDKGenerator\Generator\Generation\PhpExecutableEmitter;
use SDKGenerator\Generator\Generation\PhpApiNameResolver;
use SDKGenerator\Generator\Parsing\SpecificationNormalizer;

$arguments = [];
$inspect = false;
$strict = false;
$resolveLocal = false;
$validateFormats = false;
$unionSchemas = false;
$skipUnsupported = false;
$server = null;
$referenceRoot = null;
$postmanEnvironment = null;
foreach (array_slice($argv, 1) as $argument) {
    if (in_array($argument, ['--inspect', '--dry-run'], true)) {
        $inspect = true;
    } elseif ($argument === '--skip-unsupported') {
        $skipUnsupported = true;
    } elseif ($argument === '--strict') {
        $strict = true;
    } elseif ($argument === '--validate-formats') {
        $validateFormats = true;
    } elseif ($argument === '--union-schemas') {
        $unionSchemas = true;
    } elseif ($argument === '--resolve-local-references') {
        $resolveLocal = true;
    } elseif (str_starts_with($argument, '--server=')) {
        $server = substr($argument, strlen('--server='));
    } elseif (str_starts_with($argument, '--postman-environment=')) {
        $postmanEnvironment = substr($argument, strlen('--postman-environment='));
    } elseif (str_starts_with($argument, '--reference-root=')) {
        $referenceRoot = substr($argument, strlen('--reference-root='));
    } else {
        $arguments[] = $argument;
    }
}
if (($referenceRoot !== null && !$resolveLocal) || ($inspect && count($arguments) !== 1) || (!$inspect && !in_array(count($arguments), [3, 4], true))) {
    fwrite(STDERR, "Usage: generate-sdk.php [--strict] [--skip-unsupported] [--validate-formats] <spec.json|yaml|raml|postman_collection.json|har> <output-directory> [Php\\Namespace] <vendor/package>\n"
        . "       generate-sdk.php --inspect|--dry-run <spec.json|yaml|raml|postman_collection.json|har>\n"
        . "       Add --server=https://host[:port] for a document that does not name its server (Swagger without host, OpenAPI without servers).\n"
        . "       Add --skip-unsupported to leave out, and list, the operations this generator cannot execute instead of refusing the whole API.\n"
        . "       Add --validate-formats to assert declared string/integer formats (date-time, uuid, email, ...) at runtime.\n"
        . "       Add --union-schemas to check an anyOf/oneOf value against each branch's whole schema (larger SDK) instead of its marks.\n"
        . "       Add --resolve-local-references [--reference-root=directory] for confined local JSON/YAML files.\n"
        . "       Add --postman-environment=env.json to resolve a Postman collection's (or HAR's) variables with an exported environment.\n");
    exit(2);
}
$input = $arguments[0];
if (!$inspect) {
    $output = $arguments[1];
    $namespace = count($arguments) === 4 ? $arguments[2] : null;
    $packageName = $arguments[count($arguments) - 1];
}

try {
    if (!is_file($input) || !is_readable($input)) {
        throw new RuntimeException("Specification is missing or unreadable: $input");
    }
    $bundle = null;
    if ($resolveLocal) {
        try {
            $bundle = (new \SDKGenerator\Generator\Parsing\LocalFileBundler())->bundle($input, $referenceRoot);
        } catch (\SDKGenerator\Generator\Parsing\FileReferenceException $exception) {
            if ($inspect) {
                echo json_encode((new \SDKGenerator\Generator\Diagnostics\DocumentInspector())->inspectFile($input, $referenceRoot), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
                exit(1);
            }
            throw $exception;
        }
    }
    $source = $bundle === null ? file_get_contents($input) : json_encode($bundle->document, JSON_THROW_ON_ERROR);
    if ($source === false) {
        throw new RuntimeException("Unable to read specification: $input");
    }

    $extension = strtolower(pathinfo($input, PATHINFO_EXTENSION));
    $format = $bundle === null && in_array($extension, ['yaml', 'yml'], true) ? 'yaml' : 'json';
    // A Postman collection, an HTTP Archive or a RAML document is read as the OpenAPI document it describes; what had to
    // be inferred or left out is reported as a warning.
    $conversionNotes = [];
    $conversionCode = '';
    if ($bundle === null) {
        $environment = null;
        if ($postmanEnvironment !== null) {
            $environmentSource = is_file($postmanEnvironment) && is_readable($postmanEnvironment) ? file_get_contents($postmanEnvironment) : false;
            if ($environmentSource === false) {
                throw new RuntimeException("Postman environment is missing or unreadable: $postmanEnvironment");
            }
            $environment = json_decode($environmentSource, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($environment)) {
                throw new RuntimeException("Not a Postman environment: $postmanEnvironment");
            }
        }
        $converted = \SDKGenerator\Generator\Parsing\ForeignSpecification::convert($source, $input, $environment);
        if ($converted !== null) {
            $source = json_encode($converted['document'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $format = 'json';
            $conversionNotes = $converted['notes'];
            $conversionCode = $converted['code'];
        }
        if ($postmanEnvironment !== null && !in_array($conversionCode, ['postman_inference', 'har_inference'], true)) {
            throw new RuntimeException('--postman-environment applies only to a Postman collection or an HTTP Archive.');
        }
    }
    $inspector = new \SDKGenerator\Generator\Diagnostics\DocumentInspector();
    $report = $bundle === null ? $inspector->inspect($source, $format, $input) : $inspector->inspectBundle($bundle);
    foreach ($conversionNotes as $note) {
        $report['diagnostics'][] = new \SDKGenerator\Generator\Diagnostics\Diagnostic($conversionCode, 'warning', '', $note, $input);
    }
    if ($inspect) {
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
        exit($report['strictlyAccepted'] ? 0 : 1);
    }
    foreach ($report['diagnostics'] as $diagnostic) {
        fwrite(STDERR, "Compatibility {$diagnostic->severity} [{$diagnostic->code}] {$diagnostic->source}#{$diagnostic->pointer}: {$diagnostic->message}\n");
    }
    if ($strict && !$report['strictlyAccepted']) {
        throw new RuntimeException('Strict compatibility inspection rejected this document; no files were generated.');
    }
    if (file_exists($output)) {
        if (!is_dir($output)) {
            throw new RuntimeException("Destination exists but is not a directory: $output");
        }
        if ((new FilesystemIterator($output))->valid()) {
            throw new RuntimeException("Destination must be empty to avoid overwriting files: $output");
        }
    }

    // Build and validate all files before writing anything to disk.
    $normalizer = new SpecificationNormalizer($validateFormats, $skipUnsupported, $server, !$strict);
    $contract = $format === 'yaml'
        ? $normalizer->fromYaml($source)
        : $normalizer->fromJson($source);
    foreach ($normalizer->skippedOperations() as $operation => $reason) {
        fwrite(STDERR, "Skipped (unsupported) $operation: $reason\n");
    }
    $namespace ??= PhpApiNameResolver::fromTitle($contract->title);
    $emitter = new PhpExecutableEmitter($namespace, $packageName, unionSchemas: $unionSchemas);
    $files = $emitter->emit($contract);
    foreach ($emitter->unionWarnings() as $warning) {
        fwrite(STDERR, "Union warning {$warning['where']}: {$warning['message']}\n");
    }

    foreach ($files as $relative => $content) {
        if (str_starts_with($relative, '/') || str_contains($relative, '..')) {
            throw new RuntimeException("Unsafe generated output path: $relative");
        }
    }

    if (!is_dir($output) && !mkdir($output, 0775, true) && !is_dir($output)) {
        throw new RuntimeException("Unable to create output directory: $output");
    }
    foreach ($files as $relative => $content) {
        $destination = rtrim($output, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
        $directory = dirname($destination);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException("Unable to create directory: $directory");
        }
        if (file_put_contents($destination, $content) === false) {
            throw new RuntimeException("Unable to write: $destination");
        }
    }

    // Formatting is a build-time concern. Generated packages stay tiny and
    // do not depend on PHP-CS-Fixer. Use the same PSR-12 rules as the project.
    $fixerClass = new ReflectionClass(\PhpCsFixer\Config::class);
    $fixerRoot = dirname((string) $fixerClass->getFileName(), 2);
    $fixerBinary = $fixerRoot . '/php-cs-fixer';
    if (!is_file($fixerBinary)) {
        throw new RuntimeException('PHP-CS-Fixer executable is missing from the generator dependencies.');
    }
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixerBinary)
        . ' fix ' . escapeshellarg(rtrim($output, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'src')
        . ' --rules=' . escapeshellarg(json_encode([
            '@PSR12' => true,
            // What PSR-12 leaves alone and a reader notices: arrays indented under their constant, and no blank line inside braces.
            'array_indentation' => true,
            'no_extra_blank_lines' => ['tokens' => ['curly_brace_block', 'extra', 'parenthesis_brace_block', 'square_brace_block']],
            'no_whitespace_in_blank_line' => true,
        ], JSON_THROW_ON_ERROR))
        . ' --using-cache=no --show-progress=none --quiet 2>&1';
    exec($command, $formatterOutput, $formatterCode);
    if ($formatterCode !== 0) {
        throw new RuntimeException("PSR-12 formatter failed:\n" . implode("\n", $formatterOutput));
    }

    fwrite(STDOUT, "Generated " . count($files) . " files in $output\n");
    fwrite(STDOUT, "Source: " . $input . "\n");
    fwrite(STDOUT, "Generated SDK uses Guzzle 7 by default (PSR-18); a custom client or transport can be injected.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Generation failed: ' . $error->getMessage() . "\n");
    exit(1);
}
