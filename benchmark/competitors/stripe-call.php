<?php
declare(strict_types=1);
// One fresh process: build the Stripe client, GET /v1/customers/{id} twice against the same canned answer; one JSON line.
// Usage: php stripe-call.php <ours|oag> <vendor/autoload.php of that SDK>   (run-stripe.sh builds the loop)
$started = hrtime(true);
$tool = $argv[1] ?? throw new RuntimeException('Pass ours or oag.');
require $argv[2] ?? throw new RuntimeException('Pass the autoloader of the SDK.');
$body = '{"id":"cus_1","object":"customer","created":1700000000,"livemode":false,"email":"ada@example.test","name":"Ada","metadata":{"a":"b"},"balance":0}';
$handler = static fn ($request, $options) => GuzzleHttp\Promise\Create::promiseFor(new GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], $body));
$http = new GuzzleHttp\Client(['handler' => GuzzleHttp\HandlerStack::create($handler)]);
$memBefore = memory_get_usage();
$t0 = hrtime(true);
if ($tool === 'ours') {
    $c = new StripeSDK\Configuration(); $c->baseUrl = 'https://api.stripe.test'; $c->httpClient = $http;
    $c->securityCredentials = new SDKGenerator\Runtime\Security\SecurityCredentials(['bearerAuth' => 'sk_test_x']);
    $api = StripeSDK\Client::connect($c)->resource(StripeSDK\Resources\V1\Customers::class);
    $call = static fn () => $api->getByCustomer('cus_1');
} else {
    $api = new OpenAPI\Client\Api\DefaultApi($http, OpenAPI\Client\Configuration::getDefaultConfiguration()->setAccessToken('sk_test_x'));
    $call = static fn () => $api->getCustomersCustomer('cus_1');
}
$initMs = (hrtime(true) - $t0) / 1e6;
$t1 = hrtime(true); $first = $call(); $firstMs = (hrtime(true) - $t1) / 1e6;
$t2 = hrtime(true); $call(); $secondMs = (hrtime(true) - $t2) / 1e6;
$email = $tool === 'ours' ? $first->matchedVariants()[0]->email : (method_exists($first, 'getEmail') ? $first->getEmail() : $first->getActualInstance()?->getEmail());
if ($email !== 'ada@example.test') { throw new RuntimeException('bad answer: ' . get_class($first)); }
echo json_encode(['tool' => $tool, 'init_ms' => round($initMs, 3), 'first_ms' => round($firstMs, 3), 'second_ms' => round($secondMs, 3),
  'process_ms' => round((hrtime(true) - $started) / 1e6, 3), 'mem_kb' => intdiv(memory_get_usage() - $memBefore, 1024), 'peak_kb' => intdiv(memory_get_peak_usage(), 1024),
  'files' => count(get_included_files())]), "\n";
