# Everything it can do

One page with what **sdk-generator** and **[sdk-runtime](https://github.com/sdk-generator/sdk-runtime)** do today, measured where it can be measured, with a link to the detailed page of each area. What it does not do is at the end, said as plainly as the rest.

- [In one minute](#in-one-minute)
- [1. Read any description of an API](#1-read-any-description-of-an-api)
- [2. Write a typed SDK](#2-write-a-typed-sdk)
- [3. Validation by types](#3-validation-by-types)
- [4. Everything an HTTP call needs](#4-everything-an-http-call-needs)
- [5. Authentication](#5-authentication)
- [6. Contracts as they are published](#6-contracts-as-they-are-published)
- [7. The runtime without a specification](#7-the-runtime-without-a-specification)
- [8. Faster and lighter than OpenAPI Generator](#8-faster-and-lighter-than-openapi-generator)
- [9. Proven on real APIs](#9-proven-on-real-apis)
- [10. What it does not do (yet)](#10-what-it-does-not-do-yet)

## In one minute

```bash
php bin/generate-sdk.php api.yaml build/acme-sdk 'Acme\Sdk' acme/sdk      # or api.raml, collection.json, capture.har
```

```php
AcmeSDK::configure($config);

$user = Users::getById(88);    // a typed model, not an array
echo $user->email;             // ?string

$new = new NewUser();
$new->age = 200;               // refused on this line: the contract says maximum 150
$created = Users::post($new);  // the OAuth2 token is fetched and renewed for you
```

| | |
| --- | --- |
| **Input** | OpenAPI 3.0/3.1/3.2, Swagger 2.0 (JSON or YAML), RAML 1.0/0.8, Postman collections v2.1/v2.0 (with an environment), HTTP Archives (HAR) captured in a browser. And **no specification at all**: the runtime by hand. |
| **Output** | A Composer package: typed models with PHP 8.4 property hooks, backed enums, typed collections and maps, one method per operation, typed errors. |
| **Engine** | One shared runtime: transport (Guzzle or any PSR-18 client), authentication including OAuth2 that renews itself, retries, redirects, streaming, servers. A fix reaches every SDK with `composer update`. |
| **Cost** | Generated code 6× to 7× smaller than OpenAPI Generator's, a call up to 2× faster and with up to 4× less memory on real contracts. |
| **Proven** | 26 SDKs published from real APIs (from OpenAPI, Swagger, RAML, Postman and HAR), about 4,000 operations, from 4 to 1,004 operations each, all clean at PHPStan's maximum level. |

## 1. Read any description of an API

Every input becomes the same internal OpenAPI 3.1 document, so the audit, the repairs, `--strict`, `--inspect`, `--skip-unsupported` and the SDK written are identical whatever the source.

| Input | Recognised by | What is read | Details |
| --- | --- | --- | --- |
| **OpenAPI 3.0.x, 3.1.x, 3.2.x** | `openapi` | The whole supported subset. 3.2 is read as 3.1 (what 3.2 adds is not executed). | [Supported scope](SUPPORTED_SCOPE.md) |
| **Swagger 2.0** | `swagger` | Same path as OpenAPI; a Swagger document and its OpenAPI 3.1 twin give the same SDK (tested on six fixtures). `--server=` supplies a missing `host`. | [Supported scope](SUPPORTED_SCOPE.md) |
| **RAML 1.0 and 0.8** | First line `#%RAML` | `!include` (confined to the document's folder), libraries, traits, resource types with parameters and `<<name \| !function>>`, extensions and overlays. Types become schemas (inheritance becomes class inheritance), JSON schemas keep their definitions, OAuth 2.0 / Basic / API key map to OpenAPI. 30 of 30 official examples and 521 of 532 valid TCK documents strictly accepted. | [RAML](RAML.md) |
| **Postman collections v2.1 / v2.0** | `info.schema` | Servers from URLs and variables, folders as tags, `:id` and `{{id}}` as path parameters, schemas inferred from saved examples and bodies, envelopes named after what they wrap (`Book`, `BookEnvelope`), collection/folder/request auth. `--postman-environment=env.json` resolves variables with an exported environment. Tested on Twitter's API v2 collection (82 requests). | [Postman collections](POSTMAN.md) |
| **HTTP Archives (HAR 1.2)** | `log.entries` | What the browser's developer tools, a proxy or Playwright record: the API calls are kept (pages, assets, preflights and other sites are left out), the common prefix is the base path, identifiers in the path become parameters (`/books/{bookId}`), calls of one operation are merged, `Authorization` / API key headers give the authentication. **No recorded value is copied into the SDK.** | [HTTP Archives](HAR.md) |
| **Local files** | `--resolve-local-references` | `$ref` to other local files, confined to `--reference-root`. | [File references](FILE_REFERENCES.md) |

Every guess a Postman, HAR or RAML conversion makes is printed as a warning (`postman_inference`, `har_inference`, `raml_conversion`), so you know which parts of the SDK come from examples and not from a contract.

## 2. Write a typed SDK

What a contract describes becomes ordinary PHP 8.4, without getters, setters or array plumbing:

| Contract | Generated PHP |
| --- | --- |
| An object schema | A `DTO` with native typed properties (`public ?string $email`), renamed for PHP when the wire name is not a valid identifier |
| `enum` | A backed `enum` |
| An array | A typed collection on [TypedArray](https://github.com/sdk-generator/typed-array) (`/** @extends TypedArray<User> */`, so PHPStan knows the items) |
| `additionalProperties` | A typed `Map` |
| `allOf` with one parent | PHP class inheritance; refinements of the parent are merged |
| `oneOf` / `anyOf` | A union class that recognizes its branch by a declared discriminator, or else by marks computed at generation (JSON type, required members, fixed values); branches nothing tells apart are built as the model they extend. No schema is embedded (`--union-schemas` embeds them for whole-schema checks) |
| Type sets (`[string, integer]`) | Native PHP union types (`int\|string`) |
| `readOnly` / `writeOnly` | Not required or not sent in the direction where they do not apply |
| An operation | A static method on the class of its route (`Users::getById(88)`) and the same method on an instance client (`Client::connect($config)->resource(Users::class)`) |
| Parameters | `GetParams`, `PostParams`, `PathParams`... with hooks, so a parameter is checked like a model property |
| An error body | A typed `ApiException::$error`; identical error bodies across operations are one shared class (Casafari: 79 error classes became 7) |
| Servers and variables | Named servers you choose in `Configuration`, variables validated against their enum |

Names are stable: the same document always gives the same classes, and a name PHP reserves (`List`, `Default`) gets a predictable suffix. Generated code is formatted (PSR-12 plus indentation rules) and passes PHPStan at its maximum level. See [Design and naming](SDK_DESIGN.md), [Responses](RESPONSES.md), [Error payloads](ERROR_PAYLOADS.md) and [Schema aliases](SCHEMA_ALIASES.md).

## 3. Validation by types

Validation is about what **you** put into a model, and it happens on the line where you put it.

- **The PHP type is the first rule.** A property is natively typed, so `$location->id = 'abc'` on an integer is a `TypeError`, not a value stored and sent. OpenAPI Generator's setters take untyped parameters and store it.
- **Every rule of the contract becomes a PHP 8.4 `set` hook** on the property: `minLength`, `maxLength`, `pattern`, `minimum`/`maximum`, `multipleOf`, `enum`, `const`, `minItems`/`maxItems`/`uniqueItems`, property counts, and compositions (`allOf`, `oneOf`, `not`, `if`/`then`/`else`...) through an embedded JSON Schema validator.
- **Checked once.** When you assign, or when a model is built from JSON. Typed collections check on `append` and `$list[] = $x`. `$model->validate()` checks everything on demand.
- **A call only serializes, and an answer is trusted.** Nothing is checked twice: a request is not validated again when sent, and an answer is read as the API sent it. PHP's own type errors still refuse a value that does not fit, as an `InvalidResponseException` carrying the raw response.
- **Formats** (`date-time`, `uuid`, `email`, `ipv4`...) are documentation, as JSON Schema says, and are asserted with `--validate-formats`. `int32` is always asserted, since PHP has no 32-bit integer.

Messages say where and why: `Validation maxLength failed at Acme\Accounts\DTOs\NewUser::name (limit 50).` Details: the runtime's [validation guide](https://github.com/sdk-generator/sdk-runtime/blob/main/docs/validation.md) and [formats](https://github.com/sdk-generator/sdk-runtime/blob/main/docs/FORMATS.md); this repository's [schema rules](SCHEMA_RULES.md).

## 4. Everything an HTTP call needs

| Area | What is supported | Details |
| --- | --- | --- |
| Path parameters | `simple`, `label`, `matrix`, reserved expansion (a placeholder that is the rest of a path keeps its slashes) | [Path styles](PATH_STYLES.md), [Simple parameters](SIMPLE_PARAMETERS.md) |
| Query | `form`, `spaceDelimited`, `pipeDelimited`, `deepObject` at any depth (Stripe's `created[gt]`, `expand[0]`), Swagger collection formats, JSON content parameters | [Query arrays](QUERY_ARRAYS.md), [Query objects](QUERY_OBJECTS.md), [Object parameters](OBJECT_PARAMETERS.md) |
| Headers and cookies | Typed header parameters, cookie parameters and API keys in cookies | [Cookies](COOKIES.md) |
| Bodies | JSON (models, maps, lists, scalars, `null`), URL-encoded and multipart forms nested at any depth, file uploads and lists of files, text and raw bytes, `+json` vendor types | [Request bodies](REQUEST_BODIES.md), [Forms](FORMS.md), [MIME](MIME_MEDIA.md) |
| Empty, omitted, `null` | Three different things on the wire, kept apart | [Empty values](EMPTY_VALUES.md) |
| Responses | Exact, range (`4XX`) and `default` status selection; several media types per status; headers; bodies with no content | [Responses](RESPONSES.md) |
| Files and streams | Downloads as PSR-7 streams, never loaded whole into memory; raw CSV/XML/text kept as bytes | [Downloads](DOWNLOADS.md), [Raw media](RAW_MEDIA.md) |
| Transport | Guzzle by default, any PSR-18 client, or your own; middleware; compression; tests without a network | [Transport](https://github.com/sdk-generator/sdk-runtime/blob/main/docs/transport.md) |
| Policies | Timeouts (30 s by default), retries honouring `Retry-After`, redirects with a browser's safeguards, proxies: one `Configuration`, all opt-in | [Transport](https://github.com/sdk-generator/sdk-runtime/blob/main/docs/transport.md) |
| Servers | Several named servers (live, sandbox), server variables, an operation on another server | [Server routes](SERVER_ROUTES.md) |

## 5. Authentication

Declared once by the contract, chosen per operation, with alternatives (OR) and combinations (AND):

- **API key** in a header, the query or a cookie; **HTTP basic**; **bearer**.
- **OAuth2** with the token **fetched, kept, renewed before it expires and replayed once after a `401`**: client credentials, authorization code with PKCE, password and implicit grants; scope checks; your own token source.
- **OpenID Connect**: discovery (`Client::openIdDiscovery()`) and ID token validation.
- **Mutual TLS**: a client certificate presented in the handshake of the operations that require it.

OpenAPI Generator's PHP client gives you `setAccessToken($token)`; obtaining and renewing the token is your code. Details: [Authentication](https://github.com/sdk-generator/sdk-runtime/blob/main/docs/authentication.md).

## 6. Contracts as they are published

Real contracts break their own specification. The generator handles them in three ways, and always tells you which:

- **Repair what has one obvious reading**, without guessing, and report each repair as a `repaired_defect`: a path placeholder nobody declared, a `type: string` beside a `oneOf` of objects, a multipart body that is one binary string, an enum that lists a value twice, two paths that are the same URL. uDA's contract (24 undeclared placeholders) and Sendbird's generate as published.
- **`--strict`** refuses all of those, and anything it cannot execute, for a contract you control.
- **`--skip-unsupported`** leaves out the operations it cannot execute, lists them, and generates the rest.
- **`--inspect` / `--dry-run`** says what a contract needs, what would be repaired and what is not supported, without writing a file. Usable as a library (`DocumentInspector`). See [Contract inspection](CONTRACT_INSPECTION.md).

Nothing unsupported is silently ignored: it is refused with a message that names where.

## 7. The runtime without a specification

The runtime is a library, not only the base of generated code. For an API with no contract (a payment gateway, an internal service) you write a client class, a few operation arrays and your models, and get the transport, authentication, retries, typed models, validation and errors for free. [redsys-sdk](https://github.com/sdk-generator/redsys-sdk) is written this way, with Redsys's HMAC signature around two operations. Recipe: [Writing an API client by hand](https://github.com/sdk-generator/sdk-runtime/blob/main/docs/writing-an-sdk-by-hand.md).

When there is no contract but there is traffic, there is a third way: save the calls as a HAR from the browser, or the requests as a Postman collection, and generate (section 1).

## 8. Faster and lighter than OpenAPI Generator

The same published contract, generated by this tool and by **OpenAPI Generator 7.26** (PHP, Guzzle, `modern`), PHP 8.4, one clean process per measurement, the same real answer served to both, median of 7. Last measured on **2026-12-04** with generator 1.19.0 and runtime 1.16.0. Anyone can rerun the workflows (`audit-casafari`, `audit-apis`, `audit-speed` in the runtime; `compare-openapi-generator` here); every benchmark and how to repeat it is listed in [benchmark/README.md](../benchmark/README.md).

| API | Generated code | Installed (code + dependencies) | A call: time | A call: peak memory |
| --- | ---: | ---: | ---: | ---: |
| **PokeAPI** (102 operations, OpenAPI 3.1), one Pokémon of 350 KB | **0.91 MB** vs 5.15 MB | **3.6 MB** vs 6.7 MB | **0.50×** (5.2 ms vs 10.5 ms) | **0.67×** (9.7 MB vs 14.4 MB) |
| PokeAPI, a list of 20 | | | **0.80×** | **0.52×** |
| **Casafari** (46 operations, OpenAPI 3.1) | **1.16 MB** vs 4.74 MB | **4.0 MB** vs 6.3 MB | 0.74× (flat) to 1.04× (nested) | **0.25×** (2.5 MB vs 10 MB) |
| **Wikimedia** (35 operations, Swagger 2.0) | **0.26 MB** vs 1.8 MB | **3.0 MB** vs 3.3 MB | **0.52×** | 0.87× |
| **met.no** (12 operations, Swagger 2.0) | **58 KB** vs 386 KB | 2.8 MB vs **1.9 MB** | **0.33×** | **0.47×** |
| **Stripe** (612 operations, OpenAPI 3.0), client + first call | **13.6 MB** vs 66.8 MB | | **0.05×** (6.2 ms vs 126 ms; 1.9 vs 16.4 ms with OPcache) | **0.05×** (1.3 MB vs 28 MB) |
| PokeAPI + Wikimedia + met.no in one project | | **3.9 MB** vs 8.6 MB | | |
| Memory growth over thousands of calls | | | | **4 KiB** vs 163 to 3,130 KiB |

Why: the engine lives once in the runtime instead of being copied into every SDK; a union recognizes its branch by marks computed at generation instead of carrying schemas (Stripe went from 336 MB to 13.6 MB with 1.19.0); a value is checked once, where it enters a model; each model hydrates inline from a `match` written for it; and only the classes a call uses are loaded.

**Where it is not better.** On a small API with a small answer, the first call in a fresh process is about **1.25× slower** (5.81 ms against 4.62 ms with runtime and generator 2.0.0 on the runner of 2026-12-04; 1.25× with OPcache's file cache; the whole process 1.14×), because more files are compiled (36 against 26). With larger answers it is faster (one PokeAPI Pokémon 0.62×), and on a large API client + first call is a twentieth (Stripe, table above). `opcache.preload` brought it to about 0.75 ms in a local measurement (runtime 1.14.2). The runtime is paid once, so a single very small API installs more (met.no alone). It needs PHP 8.4, and it covers less of OpenAPI. Method and every table: [Why this runtime](https://github.com/sdk-generator/sdk-runtime/blob/main/docs/why.md), [audit](https://github.com/sdk-generator/sdk-runtime/blob/main/docs/AUDIT.md).

**Against the commercial generators.** Fern, Speakeasy and APIMatic, with what was measured (Fern and OpenAPI Generator on the same contract) and what comes from their documentation, including where they win: [Comparison with Fern, Speakeasy and APIMatic](COMPARISON.md).

## 9. Proven on real APIs

Each of these is generated from the API's contract as published (or, where none is published, from one reconstructed from its documentation), passes PHPStan at its maximum level, and is published as its own Composer package:

| SDK | Operations | Source |
| --- | ---: | --- |
| [infobip-sdk](https://github.com/sdk-generator/infobip-sdk) | 1,004 | Published OpenAPI: SMS, WhatsApp, voice, email, RCS... |
| [commercetools-sdk](https://github.com/sdk-generator/commercetools-sdk) | 828 | Published RAML 1.0 reference (5 binary/deprecated operations left out) |
| [stripe-sdk](https://github.com/sdk-generator/stripe-sdk) | 612 | Published OpenAPI 3.0: 611 nested form bodies, 13,564 files |
| [sendgrid-sdk](https://github.com/sdk-generator/sendgrid-sdk) | 391 | 46 published OpenAPI 3.1 documents merged into one |
| [marketo-sdk](https://github.com/sdk-generator/marketo-sdk) | 381 | Published Swagger 2.0, four APIs |
| [mailjet-sdk](https://github.com/sdk-generator/mailjet-sdk) | 151 | Published OpenAPI 3.1 |
| [gocardless-sdk](https://github.com/sdk-generator/gocardless-sdk) | 138 | Published OpenAPI 3.0 |
| [sendbird-sdk](https://github.com/sdk-generator/sendbird-sdk) | 92 | Published OpenAPI, with its defects repaired |
| [deepl-sdk](https://github.com/sdk-generator/deepl-sdk) | 66 | Published OpenAPI |
| [mollie-sdk](https://github.com/sdk-generator/mollie-sdk) | 61 | Mollie's own Postman collection (GPL-3.0, not copied), HAL lists typed one by one |
| [elife-sdk](https://github.com/sdk-generator/elife-sdk) | 48 | Published RAML 1.0 with draft-04 JSON schemas, one correction; 123 of 125 real calls matched |
| [casafari-sdk](https://github.com/sdk-generator/casafari-sdk) | 46 | Published OpenAPI 3.1 |
| [neutrinoapi-sdk](https://github.com/sdk-generator/neutrinoapi-sdk) | 27 | Published OpenAPI |
| [floorfy-sdk](https://github.com/sdk-generator/floorfy-sdk) | 26 | Reconstructed from its documentation |
| [aplazame-sdk](https://github.com/sdk-generator/aplazame-sdk) | 23 | Reconstructed from its documentation |
| [uda-sdk](https://github.com/sdk-generator/uda-sdk) | 17 | Published OpenAPI, 24 undeclared placeholders repaired |
| [catastro-sdk](https://github.com/sdk-generator/catastro-sdk) | 16 | Written from the service's documentation, tested against the live service |
| [trustpilot-sdk](https://github.com/sdk-generator/trustpilot-sdk) | 11 | OpenAPI 3.2 |
| [dog-ceo-sdk](https://github.com/sdk-generator/dog-ceo-sdk) | 11 | HAR of 19 real calls (no published description), no key |
| [rick-and-morty-sdk](https://github.com/sdk-generator/rick-and-morty-sdk) | 8 | Community Postman collection, no key |
| [spaceflight-news-sdk](https://github.com/sdk-generator/spaceflight-news-sdk) | 7 | Published OpenAPI, no key |
| [nager-date-sdk](https://github.com/sdk-generator/nager-date-sdk) | 6 | Published OpenAPI, no key |
| [themealdb-sdk](https://github.com/sdk-generator/themealdb-sdk) | 6 | HAR of 13 real calls (no published description), test key |
| [frankfurter-sdk](https://github.com/sdk-generator/frankfurter-sdk) | 5 | Published OpenAPI 3.1, no key |
| [restb-sdk](https://github.com/sdk-generator/restb-sdk) | 4 | Reconstructed from its public SDK |
| [redsys-sdk](https://github.com/sdk-generator/redsys-sdk) | 4 + signing | The runtime by hand (section 7) |

Besides these, CI generates SDKs from the unmodified contracts of Swagger Petstore (v2 and v3), Frankfurter and httpbin and calls the real servers, and benchmarks PokeAPI, Wikimedia and met.no. Every API added found something to fix, and each fix is a regression test.

**Quality gates on every change:** PHPUnit on PHP 8.4 and 8.5, minimum dependency versions, an advisory audit, generated SDKs installed and analysed at PHPStan max, and HTTP smoke tests against a local server.

## 10. What it does not do (yet)

- **PHP 8.4 or newer only** (property hooks). OpenAPI Generator's client runs on 8.1.
- **PHP only.**
- Not yet all of OpenAPI: remote `$ref`, structured XML/CSV models (they are kept as raw text), and some exotic schema compositions are refused, with a message. The exact list is in [Supported scope](SUPPORTED_SCOPE.md).
- **Answers are trusted**: a length or range is not checked on a response (PHP's type errors still are).
- Not read yet as input: WSDL/SOAP, GraphQL, API Blueprint, AsyncAPI, gRPC, Insomnia/Bruno. They are in the [roadmap](../pendientes.md).
