# sdk-generator against the commercial SDK generators

How **sdk-generator + sdk-runtime** compare with the generators people pay for when they want a PHP SDK: **Fern**, **Speakeasy** and **APIMatic**, with **OpenAPI Generator** as the open-source reference. Every row says whether it was **measured** (same contract, same machine, same answer) or **taken from the vendor's documentation**. Where we lose, it says so.

Measured on **2026-12-04**. Versions: sdk-generator 1.19.0 with sdk-runtime 1.16.0, OpenAPI Generator 7.26.0 (`php`, Guzzle, `modern=true`), Fern CLI 5.238.1 with `fernapi/fern-php-sdk` 2.31.5 (generated locally in Docker). PHP 8.4 (Docker image `thecodingmachine/php:8.4-v4-cli`) without OPcache unless a row says so, 4 vCPU Xeon 2.1 GHz, one clean process per sample, median of 7 (Stripe: 9). The first measurement (2026-12-03, sdk-generator 1.17.0 and sdk-runtime 1.14.2) gave the same ranking; its numbers are in the history of this file. Scripts, raw results and how to repeat everything: [benchmark/README.md](../benchmark/README.md).

## In one minute

| | **sdk-generator** | Fern | Speakeasy | APIMatic | OpenAPI Generator |
| --- | --- | --- | --- | --- | --- |
| Reads OpenAPI 3.x | ✅ (3.0–3.2, and Swagger 2.0) | ✅ | ✅ | ✅ (and Swagger 2.0) | ✅ (and Swagger 2.0) |
| Reads RAML, Postman, HAR | ✅ all three | ❌ | ❌ | ✅ all three | ❌ |
| Other inputs | none yet | AsyncAPI, OpenRPC, gRPC, Fern definition | Arazzo (tests only) | Insomnia, API Blueprint, WSDL, WADL, Google Discovery, I/O Docs | none |
| Validates contract rules on your models | ✅ on assignment | ❌ (measured) | not documented | not checked | ✅ in setters (measured) |
| One call, a 350 KB answer (measured) | **5.2 ms** | 12.5 ms | — | — | 12.8 ms |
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
| Time per call | **5.20 ms** | 12.54 ms (2.4×) | 12.80 ms (2.5×) |
| CPU per call | **5.20 ms** | 12.48 ms | 12.76 ms |
| Peak PHP memory | **9.7 MB** | 10.3 MB | 14.4 MB |
| Peak process RSS | **38.8 MB** | 39.1 MB | 43.4 MB |
| Memory growth over the calls | 4 KiB | 4 KiB | 4 KiB |

**A list of 20, 2,000 calls per process:**

| | sdk-generator | Fern | OpenAPI Generator |
| --- | ---: | ---: | ---: |
| Time per call | **63.8 µs** | 92.1 µs (1.4×) | 86.0 µs (1.3×) |
| Peak PHP memory | **2.4 MB** | 2.8 MB | 4.6 MB |
| Memory growth over 2,000 calls | **4 KiB** | **4 KiB** | 1,575 KiB |

**Fresh process, no OPcache (the "first call"):**

| | sdk-generator | Fern | OpenAPI Generator |
| --- | ---: | ---: | ---: |
| Building the client | **1.1 ms** | 3.7 ms | 4.7 ms |
| First call, list of 20 | 4.2 ms | **2.6 ms** | 3.6 ms |
| Client + first call, list of 20 | **5.3 ms** | 6.4 ms | 8.2 ms |
| Client + first call, one Pokémon | **12.6 ms** | 20.6 ms | 23.7 ms |
| PHP files loaded, list of 20 | 49 | 58 | 29 |

**Where we lose:** the first call on its own is still the slowest of the three on a small answer (4.2 ms against Fern's 2.6 ms, 1.6×), because more of the runtime is compiled on that call. Fern and OpenAPI Generator pay that cost earlier, when the client is built (Fern builds all eleven sub-clients up front), so counting client plus first call we come out ahead. With OPcache in production this difference shrinks to fractions of a millisecond (see the runtime's audit).

**Stripe, against OpenAPI Generator** (Stripe's published OpenAPI 3.0, 612 operations; `sdk-generator/stripe-sdk` 0.2.0, generated by sdk-generator 1.19.0, on sdk-runtime 1.16.0; OpenAPI Generator 7.26.0 `php` with `modern=true`; `GET /v1/customers/{id}` with the same canned answer; PHP 8.4, one fresh process per sample, median of 9):

| | sdk-generator | OpenAPI Generator |
| --- | ---: | ---: |
| Generated PHP | **13.6 MB** in 13,564 files | 66.8 MB in 3,005 files (one `DefaultApi.php` of 11.3 MB) |
| Building the client, no OPcache | **0.9 ms** | 122 ms |
| Client + first call, no OPcache | **6.2 ms** | 126 ms (20×) |
| Client + first call, OPcache file cache | **1.9 ms** | 16.4 ms (8.6×) |
| Memory the client and call keep | **1.3 MB** | 28 MB |
| Peak PHP memory of the process | **2.3 MB** | 66 MB |

**Where we lose:** once the client exists, OpenAPI Generator's first call (4.3 ms against 5.3 ms) and a warm call (0.19 ms against 0.20 ms) are a little faster, because it loads fewer files (49 against 72 in the whole process). Its cost is the single 11 MB API class that every process compiles before the first call. Our anyOf/oneOf classes no longer embed schemas since 1.19.0: before, the same SDK was 336 MB of PHP and its first call 14.4 ms without OPcache.

## 3. Generating (measured)

| | sdk-generator | Fern | OpenAPI Generator |
| --- | ---: | ---: | ---: |
| Generated code (PokeAPI) | 0.91 MB in 788 files | **0.77 MB** in 372 files | 5.15 MB in 301 files |
| Generated code (Stripe) | **13.6 MB** in 13,564 files | not generated | 66.8 MB in 3,005 files |
| Engine | shared package (`sdk-runtime`) | copied into every SDK (`src/Core`) | copied into every SDK |
| Time to generate (PokeAPI, median of 3) | 4.0 s | 6.6 s (Docker, 2026-12-03) | **2.5 s** |
| Peak memory to generate | **51 MB** | not measured (inside Docker) | 260 MB |

**Where we lose:** OpenAPI Generator generates PokeAPI faster (2.5 s against 4.0 s, at five times the memory), and Fern's generated code is about 15 % smaller than ours and has half the files; ours is one small file per class (parameters, models, collections). What we keep out of the SDK is the engine: a fix to transport, authentication or validation reaches every SDK with `composer update`, while Fern and OpenAPI Generator must regenerate each SDK.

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

PHPStan 2.3.7 at level `max` on the generated PokeAPI code, nothing ignored except what each generator writes itself (measured 2026-12-03; the PokeAPI code generated by 1.19.0 is the same, and the CI of this repository runs PHPStan at `max` on generated SDKs on every change):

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
- **Speed and memory:** fastest of the three measured on both answers, 2.4× faster than Fern and 2.5× faster than OpenAPI Generator on a large answer, with the lowest memory. Slowest on the first call alone with a small answer; ahead once building the client is counted.
- **Safety:** the only one of the three measured that refuses a wrong type and every contract rule on the line where you write it. Fern catches a missing required field and we do not, unless `validate()` is called.
- **Quality:** clean at PHPStan max, like Fern, against 9,141 errors in OpenAPI Generator's code.
- **Cost:** free and MIT, with no endpoint or language limits, where Speakeasy and APIMatic charge per language and cap endpoints.
- **Against us:** PHP 8.4 only (the others 8.1), PHP only (the others 7–10 languages), no async, and Fern's generated code is a little smaller.

## How to reproduce

Everything is in [`benchmark/competitors/`](../benchmark/competitors/) and described in [benchmark/README.md](../benchmark/README.md):

```bash
WORK=/tmp/bench bash benchmark/competitors/setup.sh        # contracts, answers, the SDKs of the three generators, Stripe
WORK=/tmp/bench bash benchmark/competitors/run-pokeapi.sh  # tables of section 2 (PokeAPI)
WORK=/tmp/bench bash benchmark/competitors/run-stripe.sh   # the Stripe table
for c in age_max name_len email_pattern role_enum tags_max age_str name_missing; do
  for t in ours fern oag; do php benchmark/competitors/validate.php $t $c /tmp/bench/val; done
done                                                       # table of section 4
```

It needs PHP 8.4 with intl, Composer, Java 17, Python 3, and Node and Docker for Fern (`SKIP_FERN=1` leaves Fern out). The raw results of the figures above are in `benchmark/competitors/results/`. PokeAPI's answers come from its `api-data` repository with the host added to the URLs, because the live API may refuse automated clients.

## Sources (vendor documentation)

- APIMatic input formats: <https://docs.apimatic.io/api-transformer/overview-transformer/>
- APIMatic pricing: <https://www.apimatic.io/pricing>, <https://app.apimatic.io/pricing-plans>
- Speakeasy CLI and authentication: <https://www.speakeasy.com/docs/speakeasy-reference/cli/getting-started>, <https://www.speakeasy.com/docs/sdks/create-client-sdks>
- Speakeasy PHP design and its comparison with OpenAPI Generator: <https://www.speakeasy.com/docs/sdks/languages/php/methodology-php>, <https://www.speakeasy.com/docs/sdks/languages/php/oss-comparison-php>
- Speakeasy pricing (third-party summaries): <https://apis.io/plans/speakeasy-api/speakeasy-api-plans-pricing/>, <https://buildwithfern.com/post/speakeasy-reviews-pricing-alternatives>
- Fern PHP quickstart: <https://buildwithfern.com/learn/sdks/current/generators/php/quickstart>
- Fern repository and license: <https://github.com/fern-api/fern>
- Postman SDK Generator consolidated into Fern: <https://learning.postman.com/latest-v-12/docs/sdk-generator/use/php-sdk.md>
