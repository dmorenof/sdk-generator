# RAML

The generator also reads a **RAML** document, version 1.0 or 0.8. Pass the root file where an OpenAPI document would go:

```bash
php bin/generate-sdk.php api.raml build/my-sdk 'Acme\MySdk' acme/my-sdk
php bin/generate-sdk.php --inspect api.raml
```

The file is recognised by its first line (`#%RAML 1.0` or `#%RAML 0.8`), whatever its extension. It is read as the OpenAPI 3.1 document it describes (`SDKGenerator\Generator\Parsing\RamlDocument::toOpenApi()`), and from there the generator works exactly as with any contract: the same audit, repairs, `--strict`, `--skip-unsupported` and emitted SDK. A RAML 1.0 **Extension** or **Overlay** can be passed too: it is read as the API it `extends`, with its own nodes on top.

RAML is a contract, like OpenAPI, so almost everything maps one to one. What has no equivalent, or had to be read in a particular way, is printed as a `raml_conversion` warning (and listed by `--inspect`). A warning does not make `--strict` refuse the document.

## Files

- `!include` reads a file **next to the document** (in its folder or below it, never outside it, never from the network). A `.raml`, `.yaml` or `.yml` file is read as YAML (its own includes relative to it); any other file (a JSON schema, an XSD, a Markdown text) as text. `schema.xsd#Element` reads the whole file.
- `uses` reads a library. Its types keep their names (`shapes.Book` is `Book`) unless another type already has that name, then the alias goes in front (`ShapesBook`). A trait or resource type from a library keeps naming that library's types as it does (`typ.Book`).
- A fragment indented under its `#%RAML 1.0 DocumentationItem` line is read as if it were not, as RAML tools do.

## What maps to what

| In RAML | In the SDK |
| --- | --- |
| `title`, `version`, `description` | API title (and so the default namespace), version and description |
| `baseUri` with `{version}` | The server, with the version filled in. Other `{placeholders}` are server variables, with `baseUriParameters`' `default` (or first `enum` value). No `baseUri`: pass `--server=https://host` |
| `protocols: [HTTP, HTTPS]` | HTTPS |
| Nested resources (`/books`, `/{bookId}`) | Paths (`/books/{bookId}`); `{mediaTypeExtension}` is dropped |
| `uriParameters`, `queryParameters`, `headers` | Path, query and header parameters. A placeholder no resource declares is a required string |
| `queryString` | One query parameter per property of its type |
| `body` with media types, or without (the root `mediaType`) | The request body or the response's content per media type |
| Form bodies (`formParameters` in 0.8, a type in 1.0) | A form (`application/x-www-form-urlencoded`) or multipart form |
| `responses` with `headers` and `body` | One response per status code; no responses is a `200` with no body |
| `traits` (`is: [pageable: {maxSize: 100}]`) | Applied to the method before the conversion, on the resource or the method; the method's own keys win |
| `resourceTypes` (`type: collection`) | Applied to the resource, with its own type if it has one; `post?:` applies only if the resource has a `post` |
| `<<resourcePathName \| !singularize \| !uppercamelcase>>` | Filled in, with every RAML function (`!singularize`, `!pluralize`, `!uppercase`, `!lowercase`, `!lowercamelcase`, `!uppercamelcase`, `!lowerunderscorecase`, `!upperunderscorecase`, `!lowerhyphencase`, `!upperhyphencase`). A parameter alone (`<<example>>`) can be a map |
| `securitySchemes`: `OAuth 2.0` | OAuth 2.0 with the flows its grants describe (`authorization_code`, `client_credentials`, `password`, `implicit`); no usable grant: a bearer token you supply |
| `Basic Authentication` | HTTP basic |
| `Pass Through` or `x-...` described by one header or one query parameter | An API key in that header or parameter (`Authorization` is a bearer token) |
| `OAuth 1.0`, `Digest Authentication`, anything else | No OpenAPI equivalent: the operations are generated without it (warning) |
| `securedBy` on the API, a resource or a method (`[oauth: {scopes: [read]}, null]`) | The security of the operation; `null` allows anonymous calls |
| Annotations (`(name):`) and examples | Ignored |

## Types

| RAML | JSON Schema |
| --- | --- |
| `string`, `number`, `integer`, `boolean` | The same; `format: int32`/`int64` (and `int8`, `int16`, `int`, `long`) is an integer of that size |
| `date-only`, `datetime` | A string with `format: date` / `date-time`; `time-only` and `datetime-only` are strings |
| `file` | A binary string |
| `nil`, `any` | `null`, any value |
| A named type (`Book`) | A component, `$ref` to it |
| `Book[]`, `(Cat \| Dog)[]` | An array of it |
| `string \| nil`, `string?`, `Book \| nil` | Nullable |
| `Cat \| Dog` | `anyOf`; scalars of different types are one schema with several types |
| `type: Parent` with `properties` | `allOf` of the parent and the new properties: the SDK's class extends the parent's. If it redeclares a property of the parent (RAML lets a subtype narrow one), it is one flat object instead, where its own declaration wins |
| `type: [Number1, Number2]` of scalars | One scalar with the facets of both |
| `properties` | A property is **required** unless its name ends in `?` or it says `required: false` (RAML 1.0). A `/regex/` property is any other key |
| Facets (`minLength`, `maxLength`, `pattern`, `minimum`, `maximum`, `multipleOf`, `enum`, `default`, `minItems`, `maxItems`, `uniqueItems`, `minProperties`, `maxProperties`, `additionalProperties: false`) | The same keywords |
| A JSON schema (inline string or `!include`d), as RAML 0.8 and many 1.0 documents write them | Kept as it is. Its `definitions` become components (a `reviewer` definition is `Reviewer`); draft 3's `required: true` on a property goes to its object's `required` list |
| `$ref` to a place inside a JSON schema (`#/definitions/person`, `#/properties/content/items`, eLife's `#/allOf/1/properties/content/items`), also of another included schema | That schema as a component, named after its `title`, else its definition or property (`content` is `Content`); one schema reached from several files is one component |
| draft-04 `dependencies` (`{"card": ["cvc"]}`), tuple `items` of one schema | `dependentRequired`; a list of that schema |
| `discriminator: kind` on a type, `discriminatorValue: cat` on the types that inherit from it | An OpenAPI `discriminator` on the parent with a mapping to every descendant (its `discriminatorValue`, else its type name), so the SDK reads each object as its subtype. A subtype that redeclares a parent's property identically (commercetools) keeps inheriting |
| Several versions of one vendor media type (`application/vnd.elife.collection+json; version=1` and `version=2`) | The newest one is the contract, as a client that names none receives it |
| An XML schema | A string body: the SDK does not read XML into objects |

## RAML 0.8

- `schemas` are named types (usually JSON schemas); `traits`, `resourceTypes` and `securitySchemes` can be lists of one-entry maps.
- Named parameters are optional unless they say `required: true` (path parameters are always required); `repeat: true` is a list; `type: date` is a date.

## Limits

- An XML body is a string, and the generator does not accept a structured XML response or request (`application/xml` with a type): it needs a JSON (or binary) representation beside it.
- `!include` of a URL is not read (warning): save the file next to the document.
- Proven on two published APIs: [eLife](https://github.com/elifesciences/api-raml) (its `dist/api.raml`, 48 operations; an SDK generated from it made 125 real calls, 123 answered as the contract says and the other 2 found eLife's own contract out of date) and [commercetools](https://github.com/commercetools/commercetools-api-reference) (generated; its multi-file binary uploads are left out).
- Checked against the 30 examples of [raml-org/raml-examples](https://github.com/raml-org/raml-examples) (all strictly accepted) and the valid API documents of the RAML 1.0 [test compatibility kit](https://github.com/raml-org/raml-tck) (521 of 532 strictly accepted; the rest declare only XML or `text/plain` bodies for typed responses, or a union as a parent type).
