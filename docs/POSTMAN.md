# Postman collections

The generator also reads a **Postman collection** (Collection v2.1, and v2.0, which differs only in how authentication is written). Pass the exported file where an OpenAPI document would go:

```bash
php bin/generate-sdk.php My\ API.postman_collection.json build/my-sdk 'Acme\MySdk' acme/my-sdk
php bin/generate-sdk.php --inspect My\ API.postman_collection.json
```

The file is recognised by its `info.schema` (`https://schema.getpostman.com/json/collection/v2.1.0/collection.json`). It is read as the OpenAPI 3.1 document it describes (`SDKGenerator\Generator\Parsing\PostmanCollection::toOpenApi()`), and from there the generator works exactly as with any contract: the same audit, repairs, `--strict`, `--skip-unsupported` and emitted SDK.

## A collection is examples, not a contract

A collection says what a request looked like once, not what the API accepts. What the conversion infers is listed here, and each case where it had to guess or leave something out is printed as a `postman_inference` warning (and listed by `--inspect`). A warning does not make `--strict` refuse the collection.

| In the collection | In the SDK |
| --- | --- |
| `info.name`, `info.description` | API title (and so the default namespace) and description |
| A folder | A tag (`Books / Covers`); the SDK's classes still follow the URL |
| `{{baseUrl}}/books` with `baseUrl = https://api.example.com/v2` | Server `https://api.example.com/v2`, path `/books`. A path in a variable is the server's base path; a path written in the URL is the operation's path |
| A host that uses a variable with no value | No server: pass `--server=https://host` |
| Requests on another host than most | That host is the operation's own server |
| `:id`, or `{{id}}` with no value | A required path parameter. `{{version}}` **with** a value is a constant of the path |
| Query parameters, including disabled ones | Optional query parameters. A key repeated (`tag=a&tag=b`) or ending in `[]` is a list |
| Headers | Optional string header parameters, except `Content-Type`, `Accept`, `Authorization`, `Cookie`, `Host`, `User-Agent`, `Content-Length` and the header an API key fills |
| The type of a parameter | From its example value: `10` is an integer, `9.5` a number, `true` a boolean, anything else (or a variable) a string. A path parameter with no example takes the type another request of the same path showed |
| Raw JSON body | A schema inferred from the example. `{{variable}}` inside a string is a string; outside one (`"price": {{price}}`) the field is left untyped |
| Raw text, XML, HTML body | A string body with that media type |
| `urlencoded`, `formdata` (files included), `file`, `graphql` bodies | A form, a multipart form with binary files, a binary body, a JSON `{query, variables}` body |
| Saved example responses | One response per status code, its schema inferred from the bodies; several examples of one code are merged. No saved example: a `200` with no body |
| Auth on the collection, a folder or the request (the nearest wins, `noauth` turns it off) | `bearer` and `basic` are HTTP schemes; `apikey` is an API key in its header or query; `oauth2` with `client_credentials` and a token URL is OAuth2 client credentials, any other grant a bearer token you supply. `oauth1`, `digest`, `hawk`, `awsv4`, `ntlm`, `akamai` and `edgegrid` have no OpenAPI equivalent: the request is generated without authentication and a warning says so |
| Pre-request and test scripts | Ignored (warning) |
| Two requests with the same method and path (Rick and Morty's "All characters" and "Filter characters") | One operation: the second adds its query parameters, and its answers are more examples of the first's (warning) |
| A number after a word, where the collection also asks for a list of them (`/character/2` and `/character/1,183`) | A path parameter `{characterId}`, a list of integers; the answer is one item or a list of them (`CharacterOrList`). Where no list is asked for (`/status/404`), the number stays in the path |
| `*id*` (Mollie's mark for a value to fill in), and a pasted identifier with a type prefix after a word (`/payments/tr_8bVBhk2qs4`) | A path parameter: `{id}`, `{paymentId}` |
| A script's extension (`/search.php`) | Left out of class names: `Search` |

### Schemas from examples

- **No property is required**, since an example shows what was sent once, not what must be. A value that was `null` in one example and a string in another is a nullable string; a value that was only ever `null` is left untyped; an integer in one and a decimal in another is a number; an empty list says nothing about its items.
- **Objects with the same properties are one model.** A book that a list holds, one request returns and another creates becomes one `Book` class, the union of what every example showed. It is named after the resource of the path where it is the whole body (`/books/{id}` gives `Book`), otherwise after the property that holds it (`author` gives `Author`). Two objects with the same property names in unrelated places also share a class. Objects seen once stay inline, and the generator names them as it does for any contract.

### Environments

A collection often leaves `{{baseUrl}}` or `{{apiKey}}` to an environment. Pass the exported environment (or globals) file and its enabled values fill and override the collection's variables, as when Postman runs the collection with it:

```bash
php bin/generate-sdk.php --postman-environment=Production.postman_environment.json My\ API.postman_collection.json build/my-sdk acme/my-sdk
```

A variable the environment leaves empty keeps the collection's value. Only the server URL and the token URL of OAuth2 are read from variables; no value of a variable (a key, a token) is written into the SDK.

### Envelopes

When an API wraps its answers (`{"data": {...}, "meta": {...}}`), the payload is named after the resource and the envelope after it: `GET /books/{id}` gives `Book` and `BookEnvelope`, a list `BookListEnvelope`. The envelope of a book and the one of a loan are two classes. The payload is the property called `data`, `result`, `results`, `items`, `payload`, `response`, `record`, `records`, `content`, `body`, `value`, `values`, `entries` or `rows` that holds an object or a list of objects.

A HAL list (`{"count": 2, "_embedded": {"payments": [...]}, "_links": {...}}`, as Mollie answers) is named after the list it embeds: `PaymentList`, `RefundList`. Lists of different resources are different classes, even though their top-level properties are the same.

## Limits

- Postman Collection v1 and the draft formats before v2.0 are refused: export the collection as v2.1.
- Names inferred from examples follow the resource of the path and the property that holds an object; an OpenAPI contract, when the API publishes one, gives better names.
