# HTTP Archives (HAR)

The generator also reads an **HTTP Archive** (HAR 1.2): what the browser's developer tools save with *Save all as HAR* (Chrome, Firefox, Safari, Edge), and what proxies (mitmproxy, Charles, Fiddler) and test tools (Playwright's `recordHar`) record. It is the way to get an SDK for an API that publishes no specification: use the application that calls it, save the traffic, generate.

```bash
php bin/generate-sdk.php capture.har build/my-sdk 'Acme\MySdk' acme/my-sdk
php bin/generate-sdk.php --inspect capture.har
```

The file is recognised by its `log.entries`. It is read as the Postman collection the calls make (`SDKGenerator\Generator\Parsing\HarArchive::toPostman()`), and that collection as the OpenAPI document it describes, so everything in [Postman collections](POSTMAN.md) applies: schemas inferred from the bodies, no property required, objects with the same shape shared as one model. Each guess is printed as a `har_inference` warning (and listed by `--inspect`). A warning does not make `--strict` refuse the archive.

## What is read

| In the archive | In the SDK |
| --- | --- |
| Pages, scripts, styles, images, fonts, media, CORS preflights (`OPTIONS`), calls that failed (status 0) | Left out (one warning with the count) |
| The host most calls went to, and hosts of the same site (`api.example.com`, `auth.example.com`) | The API. Calls to other sites (analytics, CDNs) are left out and listed in a warning |
| The path every call to that host starts with (`/api/v2`) | The server's base path |
| A path segment that is a number, a UUID, a long hexadecimal or a long mixed identifier (`/books/42`, `/customers/cus_9s6XKzkNRiz8i3`) | A path parameter named after the segment before it (`/books/{bookId}`), typed by the values seen |
| A word that changes between calls whose path is otherwise the same (`/breed/hound/images`, `/breed/beagle/images`) | A path parameter named after the segment before it (`{breed}`), unless the words are also used elsewhere in a path (`/breed/hound/images` and `/breed/hound/list` are two resources). Once a place holds such values, another word there that is used nowhere else is one too, and a value right after a value is the one below it (`/breed/{breed}/{subBreed}/images`) |
| A short number after a singular word that was also called on its own (`/image/random` and `/image/random/3`) | A `{count}` parameter |
| A short number right after a version that every call has (TheMealDB's test key: `/api/json/v1/1`) | Part of the base path |
| Every call of one method and path | One operation: its query keys are united (a key repeated in one call is a list), the first body is the request body, and every answer is one of its responses (merged per status code) |
| `Authorization: Bearer ...`, `Authorization: Basic ...` | Bearer or basic authentication |
| `X-API-Key`, `API-Key`, `X-Auth-Token`, `Ocp-Apim-Subscription-Key` headers | An API key in that header |
| Headers the client writes on its own (`Sec-*`, `Referer`, `Origin`, `User-Agent`, `Accept-*`, `Cookie`, caching and connection headers) | Not parameters. Cookies are mentioned in a warning: a session cookie belongs to the browser, not to the SDK |
| Any other header | An optional string header parameter |
| Request bodies: JSON, form, multipart (with files), XML or text | As in a Postman collection |
| Response bodies (base64 ones decoded) | The schema of each response, inferred from every answer with that status |

## Credentials stay out

An archive holds real tokens, cookies and personal data. The conversion reads a value only for its **type** (`42` is an integer) or its **kind** (`Bearer` is a bearer token); no value is written into the SDK. The archive itself still holds them: do not commit it, and prefer the browser's *sanitized* export when there is one.

## Limits

- Only what was called is known: an endpoint, a parameter or a field the session did not use is not in the SDK. Use every screen of the application before saving, and generate again from a richer capture.
- An identifier that looks like a word (`/users/ana`) is a parameter only when the archive shows another one in its place (`/users/luis`); a single such call stays part of the path.
- WebSocket and server-sent event traffic is left out.
