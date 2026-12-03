# sdk-generator against the commercial SDK generators

How **sdk-generator + sdk-runtime** compare with the generators people pay for when they want a PHP SDK: **Fern**, **Speakeasy** and **APIMatic**, with **OpenAPI Generator** as the open-source reference. Every row says whether it was **measured** (same contract, same machine, same answer) or **taken from the vendor's documentation**. Where we lose, it says so.

Measured on 2026-12-03. Versions: sdk-generator 1.17.0 with sdk-runtime 1.14.2 (1.19.0 generates the same PokeAPI code; the Stripe rows use 1.19.0 with sdk-runtime 1.16.0), OpenAPI Generator 7.26.0 (`php`, Guzzle, `modern=true`), Fern CLI 5.238.1 with `fernapi/fern-php-sdk` 2.31.5 (generated locally in Docker). PHP 8.4.7 without OPcache, 4 vCPU Xeon 2.3 GHz, one clean process per sample, median of 7.

## In one minute

| | **sdk-generator** | Fern | Speakeasy | APIMatic | OpenAPI Generator |
| --- | --- | --- | --- | --- | --- |
| Reads OpenAPI 3.x | ✅ (3.0–3.2, and Swagger 2.0) | ✅ | ✅ | ✅ (and Swagger 2.0) | ✅ (and Swagger 2.0) |
| Reads RAML, Postman, HAR | ✅ all three | ❌ | ❌ | ✅ all three | ❌ |
| Other inputs | none yet | AsyncAPI, OpenRPC, gRPC, Fern definition | Arazzo (tests only) | Insomnia, API Blueprint, WSDL, WADL, Google Discovery, I/O Docs | none |
| Validates contract rules on your models | ✅ on assignment | ❌ (measured) | not documented | not checked | ✅ in setters (measured) |
| One call, a 350 KB answer (measured) | **5.8 ms** | 13.0 ms | — | — | 11.6 ms |
| Peak memory, same call (measured) | **9.7 MB** | 10.3 MB | — | — | 14.4 MB |
| PHPStan max on the generated code (measured) | 0 errors | 0 errors | — | — | 9,141 errors |
| Minimum PHP | 8.4 | 8.1 | 8.1 | not stated | 8.1 |
| License / price | MIT, free | Generator open source (Apache-2.0, repository marked unmaintained); PHP listed as an Enterprise feature in its docs | Free: one SDK up to 50 methods; paid by quote | 14-day trial, then from $300/month per language | Apache-2.0, free |

Speakeasy and APIMatic were not measured: both need an account to generate (Speakeasy's CLI authenticates with `speakeasy auth login` or `SPEAKEASY_API_KEY`; APIMatic generates in its platform). Their columns come from their own documentation, linked at the end.

## 1. What each one reads

A `?` means neither measured nor found in the vendor's documentation.

| Input | sdk-generator | Fern | Speakeasy | APIMatic | OpenAPI Generator |
| --- | :-: | :-: | :-: | :-: | :-: |
| OpenAPI 3.0 / 3.1 | ✅ | ✅ | ✅ | ✅ | ✅ |
| OpenAPI 3.2 | ✅ (read as 3.1) | ? | ? | ? | ? |
| Swagger 2.0 | ✅ | ? | ? | ✅ | ✅ |
| RAML 1.0 / 0.8 | ✅ | ❌ | ❌ | ✅ | ❌ |
| Postman collection | ✅ v2.1/v2.0, with environment | ❌ | ❌ | ✅ v2.0/v1.0 | ❌ |
| HAR capture | ✅ | ❌ | ❌ | ✅ | ❌ |
| Insomnia, API Blueprint, WSDL, WADL | ❌ (roadmap) | ❌ | ❌ | ✅ | ❌ |
| AsyncAPI, gRPC, OpenRPC | ❌ (roadmap) | ✅ | ❌ | ❌ | ❌ |
| No specification at all (write the client by hand on the same engine) | ✅ runtime as a library | ❌ | ❌ | ❌ | ❌ |

**Honest reading:** in open source for PHP nothing else reads RAML, Postman and HAR. **APIMatic reads more formats than we do** (Insomnia, API Blueprint, WSDL, WADL, Google Discovery), and Fern reads AsyncAPI and gRPC, which we do not. Our extra is the runtime usable without any specification (redsys-sdk is written that way).

APIMatic converts other formats to its own model through its *API Transformer*; whether its PHP SDKs from RAML or Postman keep the same quality as from OpenAPI was not tested here.

## 2. Speed and memory of the generated SDK (measured)

PokeAPI's published contract (OpenAPI 3.1, 102 operations), the same real answers for all three (Pikachu, 350,806 bytes; a page of 20), served by a Guzzle mock handler so no network is involved. Each SDK must return a model carrying what was sent, or the run fails.

**One Pokémon (350 KB answer), 500 calls per process:**

| | sdk-generator | Fern | OpenAPI Generator |
| --- | ---: | ---: | ---: |
| Time per call | **5.77 ms** | 12.96 ms (2.2×) | 11.64 ms (2.0×) |
| CPU per call | **5.74 ms** | 12.88 ms | 11.62 ms |
| Peak PHP memory | **9.7 MB** | 10.3 MB | 14.4 MB |
| Peak process RSS | **37.9 MB** | 38.5 MB | 42.5 MB |
| Memory growth over the calls | 4 KiB | 4 KiB | 4 KiB |

**A list of 20, 2,000 calls per process:**

| | sdk-generator | Fern | OpenAPI Generator |
| --- | ---: | ---: | ---: |
| Time per call | **68.9 µs** | 101.1 µs (1.5×) | 81.6 µs (1.2×) |
| Peak PHP memory | **2.4 MB** | 2.8 MB | 4.6 MB |
| Memory growth over 2,000 calls | **4 KiB** | **4 KiB** | 1,575 KiB |

**Fresh process, no OPcache (the "first call"):**

| | sdk-generator | Fern | OpenAPI Generator |
| --- | ---: | ---: | ---: |
| Building the client | **1.2 ms** | 3.7 ms | 4.5 ms |
| First call, list of 20 | 4.7 ms | **2.8 ms** | 3.2 ms |
| Client + first call, list of 20 | **5.9 ms** | 6.5 ms | 7.7 ms |
| Client + first call, one Pokémon | **14.5 ms** | 22.0 ms | 22.1 ms |
| PHP files loaded, list of 20 | 49 | 58 | 29 |

**Where we lose:** the first call on its own is still the slowest of the three on a small answer (4.7 ms against Fern's 2.8 ms, 1.7×), because more of the runtime is compiled on that call. Fern and OpenAPI Generator pay that cost earlier, when the client is built (Fern builds all eleven sub-clients up front), so counting client plus first call we come out ahead. With OPcache in production this difference shrinks to fractions of a millisecond (see the runtime's audit).

**Stripe, against OpenAPI Generator** (Stripe's published OpenAPI 3.0, 612 operations; sdk-generator 1.19.0 on sdk-runtime 1.16.0, OpenAPI Generator 7.26.0 `php` with `modern=true`; `GET /v1/customers/{id}` with the same canned answer; PHP 8.4, one fresh process per sample, median of 9, measured 2026-12-03):

| | sdk-generator | OpenAPI Generator |
| --- | ---: | ---: |
| Generated PHP | **13.6 MB** in 13,564 files | 66.8 MB in 3,005 files (one `DefaultApi.php` of 11.3 MB) |
| Building the client, no OPcache | **0.9 ms** | 120 ms |
| Client + first call, no OPcache | **5.8 ms** | 124 ms (21×) |
| Client + first call, OPcache file cache | **2.3 ms** | 19.6 ms (8.6×) |
| Memory the client and call keep | **1.2 MB** | 28 MB |
| Peak PHP memory of the process | **3.0 MB** | 66 MB |

**Where we lose:** once the client exists, OpenAPI Generator's first call (4.3 ms against 4.9 ms) and a warm call (0.17 ms against 0.19 ms) are a little faster, because it loads fewer files per call (49 against 74 in the whole process). Its cost is the single 11 MB API class that every process compiles before the first call. Our anyOf/oneOf classes no longer embed schemas since 1.19.0: before, the same SDK was 336 MB of PHP and its first call 14.4 ms without OPcache.

## 3. Generating (measured)

| | sdk-generator | Fern | OpenAPI Generator |
| --- | ---: | ---: | ---: |
| Generated code (PokeAPI) | 0.91 MB in 788 files | **0.81 MB** in 375 files | 5.15 MB in 301 files |
| Generated code (Stripe) | **13.6 MB** in 13,564 files | not generated | 66.8 MB in 3,005 files |
| Engine | shared package (`sdk-runtime`) | copied into every SDK (`src/Core`) | copied into every SDK |
| Time to generate | 3.6 s | 6.6 s (Docker) | 3.5 s |
| Peak memory to generate | **50 MB** | not measured (inside Docker) | 234 MB |

**Where we lose:** Fern's generated code for PokeAPI is about 10 % smaller than ours and has half the files; ours is one small file per class (parameters, models, collections). What we keep out of the SDK is the engine: a fix to transport, authentication or validation reaches every SDK with `composer update`, while Fern and OpenAPI Generator must regenerate each SDK.

## 4. What reaches the API when you make a mistake (measured)

The same small contract given to the three generators: `name` 1–50 characters and required, `age` 0–150, `email` with a `pattern`, `role` an enum, `tags` at most 3 items. Each mistake was made on purpose and the request watched at the mock transport ([script](../benchmark/competitors/validate.php), [contract](../benchmark/competitors/users.yaml)).

| Mistake | sdk-generator | Fern | OpenAPI Generator |
| --- | --- | --- | --- |
| `age = 200` (maximum 150) | refused on the assignment | **sent** | refused in the setter |
| `name` of 60 characters | refused on the assignment | **sent** | refused in the setter |
| `email = 'nope'` (pattern) | refused on the assignment | **sent** | refused in the setter |
| `role = 'superadmin'` (enum) | refused: the property is a PHP enum | **sent** (property is a `string`) | refused when sending |
| 5 `tags` (maximum 3) | refused on the assignment | **sent** | refused in the setter |
| `age = '42'` (string for an integer) | refused (`TypeError`) | converted to 42 and sent | **sent as a string** |
| `name` left out (required) | **sent**, unless you call `$model->validate()` | refused: the constructor demands it | **sent** |

**Where we lose:** a required field left unset is only caught by `$model->validate()`, not automatically when the request is sent; Fern's constructor makes it impossible to forget. Fern validates none of the contract's rules, and Speakeasy documents type checks only (PHP strict types and its JMS serializer), not `maxLength`, `minimum` or `pattern`.

## 5. Static analysis (measured)

PHPStan 2.3.7 at level `max` on the generated PokeAPI code, nothing ignored except what each generator writes itself:

| sdk-generator | Fern | OpenAPI Generator |
| ---: | ---: | ---: |
| **0 errors** | **0 errors** (it ships its own `phpstan.neon` at `max`) | 9,141 errors |

Fern is as clean as we are here. Speakeasy's generated `composer.json` includes PHPStan as a development tool; its level was not checked.

## 6. What the generated SDK gives you

| | sdk-generator | Fern | Speakeasy (docs) | APIMatic | OpenAPI Generator |
| --- | --- | --- | --- | --- | --- |
| Models | typed properties with PHP 8.4 hooks | typed public properties | typed public properties, JMS serializer | not checked | getters and setters over an array |
| Enums | backed PHP enums | `string` with a PHPDoc `value-of<>` | native PHP enums | not checked | string constants |
| Lists | typed collections (`TypedArray<User>`) | PHP arrays with PHPDoc | PHP arrays | not checked | PHP arrays |
| OAuth2 token fetched and renewed | ✅ | not checked | OAuth2 "coming soon" in its PHP comparison page | not checked | ❌ (`setAccessToken`) |
| Async calls | ❌ | ❌ | ❌ | not checked | ✅ (`*Async`) |
| HTTP client | Guzzle or any PSR-18 | any PSR-18 (discovered) | Guzzle | not checked | Guzzle |

## 7. Price and license

| | License | Price (as published on 2026-12-03) |
| --- | --- | --- |
| **sdk-generator + sdk-runtime** | MIT | Free |
| OpenAPI Generator | Apache-2.0 | Free |
| Fern | CLI and generators Apache-2.0; the GitHub repository now says it is no longer maintained and points to buildwithfern.com | Its PHP quickstart says the PHP generator is an Enterprise-plan feature; local generation with Docker worked here without an account |
| Speakeasy | Proprietary | Free account: one SDK with up to 50 methods; then pay-as-you-go or Enterprise by quote (third parties quote $600/month per language) |
| APIMatic | Proprietary | 14-day trial; Basic $300/month per language (up to 30 endpoints per API); Business and Enterprise by quote |

PokeAPI's 102 operations are beyond Speakeasy's free tier and APIMatic's Basic plan (30 endpoints per API); our largest SDK, Infobip, has 1,004.

## Verdict

- **Inputs:** the only open-source PHP generator that reads OpenAPI, Swagger, RAML, Postman and HAR. APIMatic reads more formats, behind a subscription; Fern reads AsyncAPI and gRPC.
- **Speed and memory:** fastest of the three measured on both answers, 2.2× faster than Fern and 2.0× faster than OpenAPI Generator on a large answer, with the lowest memory. Slowest on the first call alone with a small answer; ahead once building the client is counted.
- **Safety:** the only one of the three measured that refuses a wrong type and every contract rule on the line where you write it. Fern catches a missing required field and we do not, unless `validate()` is called.
- **Quality:** clean at PHPStan max, like Fern, against 9,141 errors in OpenAPI Generator's code.
- **Cost:** free and MIT, with no endpoint or language limits, where Speakeasy and APIMatic charge per language and cap endpoints.
- **Against us:** PHP 8.4 only (the others 8.1), PHP only (the others 7–10 languages), no async, and Fern's generated code is a little smaller.

## How to reproduce

Scripts and raw results are in [`benchmark/competitors/`](../benchmark/competitors/): `bench-api.php` (the runtime's `audit/bench-api.php` with Fern added), `run.sh`, `results-*.jsonl`, `validate.php`, `users.yaml` and `fern-generators.yml`; Stripe: `stripe-call.php` and `results-stripe-*.jsonl` (OpenAPI Generator: `java -jar openapi-generator-cli-7.26.0.jar generate -g php -i stripe-spec3.json --additional-properties=modern=true --skip-validate-spec`). Fern: `npm i -g fern-api`, `fern init --openapi openapi.yml`, then `fern generate --local --group php-sdk` with that `generators.yml` (Docker required). PokeAPI's answers come from its `api-data` repository with the host added to the URLs.

## Sources (vendor documentation)

- APIMatic input formats: <https://docs.apimatic.io/api-transformer/overview-transformer/>
- APIMatic pricing: <https://www.apimatic.io/pricing>, <https://app.apimatic.io/pricing-plans>
- Speakeasy CLI and authentication: <https://www.speakeasy.com/docs/speakeasy-reference/cli/getting-started>, <https://www.speakeasy.com/docs/sdks/create-client-sdks>
- Speakeasy PHP design and its comparison with OpenAPI Generator: <https://www.speakeasy.com/docs/sdks/languages/php/methodology-php>, <https://www.speakeasy.com/docs/sdks/languages/php/oss-comparison-php>
- Speakeasy pricing (third-party summaries): <https://apis.io/plans/speakeasy-api/speakeasy-api-plans-pricing/>, <https://buildwithfern.com/post/speakeasy-reviews-pricing-alternatives>
- Fern PHP quickstart: <https://buildwithfern.com/learn/sdks/current/generators/php/quickstart>
- Fern repository and license: <https://github.com/fern-api/fern>
- Postman SDK Generator consolidated into Fern: <https://learning.postman.com/latest-v-12/docs/sdk-generator/use/php-sdk.md>
