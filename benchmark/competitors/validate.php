<?php
declare(strict_types=1);
// What reaches the API when a model breaks a rule of users.yaml. Usage: php validate.php <ours|oag|fern> <case> <dir>
// <dir> is $WORK/val as left by setup.sh; cases: ok age_type age_max age_str name_len email_pattern role_enum tags_max name_missing
[, $tool, $case] = $argv;
require rtrim($argv[3] ?? getenv('VAL_DIR') ?: throw new RuntimeException('Pass the folder of the three SDKs.'), '/') . '/' . ['ours' => 'ours', 'oag' => 'oag', 'fern' => 'sdks/php'][$tool] . '/vendor/autoload.php';
$sent = 0;
$handler = static function ($request) use (&$sent) { $sent++;
    return GuzzleHttp\Promise\Create::promiseFor(new GuzzleHttp\Psr7\Response(201, ['Content-Type' => 'application/json'], '{"id":1,"name":"Ada","role":"admin"}')); };
$http = new GuzzleHttp\Client(['handler' => GuzzleHttp\HandlerStack::create($handler)]);
$valid = ['name' => 'Ada', 'role' => 'admin', 'age' => 30, 'email' => 'a@b.c', 'tags' => ['x']];
$bad = ['ok' => [], 'age_type' => ['age' => 'abc'], 'age_max' => ['age' => 200], 'age_str' => ['age' => '42'], 'name_len' => ['name' => str_repeat('x', 60)],
    'email_pattern' => ['email' => 'nope'], 'role_enum' => ['role' => 'superadmin'], 'tags_max' => ['tags' => ['a','b','c','d','e']], 'name_missing' => ['name' => null]];
$v = array_merge($valid, $bad[$case]);
if ($v['name'] === null) unset($v['name']);
$stage = 'build';
try {
    if ($tool === 'ours') {
        $c = new Val\Configuration(); $c->httpClient = $http; $c->baseUrl = 'https://api.example.test/v1';
        $api = Val\Client::connect($c)->resource(Val\Resources\Users::class);
        $u = new Val\DTOs\NewUser();
        foreach ($v as $k => $x) { $u->{$k} = match ($k) { 'role' => Val\Enums\Role::tryFrom($x) ?? $x, 'tags' => new Val\Collections\StringCollection($x), default => $x }; }
        $stage = 'send'; $api->post($u);
    } elseif ($tool === 'oag') {
        $api = new OpenAPI\Client\Api\UsersApi($http, (new OpenAPI\Client\Configuration())->setHost('https://api.example.test/v1'));
        $u = new OpenAPI\Client\Model\NewUser();
        foreach ($v as $k => $x) { $u->{'set' . ucfirst($k)}($k === 'role' ? (in_array($x, ['admin','user'], true) ? $x : $x) : $x); }
        $stage = 'send'; $api->createUser($u);
    } else {
        $api = (new Bench\Users\BenchClient(['client' => $http, 'baseUrl' => 'https://api.example.test/v1']))->users;
        $u = new Bench\Users\Types\NewUser($v);
        $stage = 'send'; $api->createUser($u);
    }
    echo $sent ? "SENT" : "not sent", "\n";
} catch (Throwable $e) {
    echo "REFUSED at $stage (sent=$sent): ", get_class($e), ': ', substr(str_replace("\n", ' ', $e->getMessage()), 0, 110), "\n";
}
