<?php

declare(strict_types=1);
require ($argv[1] ?? throw new RuntimeException('Missing SDK directory.')) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/Cfg.php'; // the SDK runs on its own vendor tree, which has no test autoloader
if (\Composer\InstalledVersions::isInstalled('sdk-generator/sdk-generator') || (getenv('SDK_RUNTIME_REF') === false && str_contains((string) \Composer\InstalledVersions::getPrettyVersion('sdk-generator/sdk-runtime'), 'dev'))) {
    throw new RuntimeException('Independent stable SDK required.');
}
$process = proc_open([PHP_BINARY, $argv[1] . '/vendor/sdk-generator/sdk-runtime/tests/cookie-http-server.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
if (!is_resource($process)) {
    throw new RuntimeException('Cannot start HTTP server.');
}
try {
    stream_set_timeout($pipes[1], 15);
    $port = trim((string) fgets($pipes[1]));
    if (!ctype_digit($port)) {
        throw new RuntimeException('Missing HTTP port.');
    }
    $client = \Example\CookieSdk\Client::connect(\SDKGenerator\Generator\Tests\Support\Cfg::make('http://127.0.0.1:' . $port, headers: ['COOKIE' => 'default=base'], securityCredentials: new \SDKGenerator\Runtime\Security\SecurityCredentials(['Session' => 'a+/b=='])));
    $resource = $client->resource(\Example\CookieSdk\Resources\Items::class);
    $values = ['theme' => 'a/b,ñ', 'enabled' => false, 'count' => 0, 'empty' => '', 'cookie' => 'caller=ok', 'body' => 'query body'];
    $resource->get(new \Example\CookieSdk\GetParams\Items((object) $values));
    $values['queryBody'] = $values['body'];
    $values['body'] = (object) ['name' => 'body name'];
    $params = new \Example\CookieSdk\PostParams\Items((object) $values);
    $resource->post($params);
    try {
        $params->theme = ''; // the rule of the parameter is checked where the value is assigned
        throw new RuntimeException('Invalid mutation accepted.');
    } catch (UnexpectedValueException) {
    }
} finally {
    foreach ($pipes as $pipe) {
        fclose($pipe);
    } proc_terminate($process);
    proc_close($process);
}
echo 'PUBLISHED_COOKIE_SDK_HTTP_OK', PHP_EOL;
