# Benchmarks

Every measurement this project publishes, where its numbers appear, how to repeat it and what it gave the last time. Keep this page and the pages it lists in step: when a number changes, rerun the benchmark that produces it and update every place in the last column of the first table.

**Last full run: 2026-12-04**, sdk-generator 1.19.0 and sdk-runtime 1.16.0 against OpenAPI Generator 7.26.0 (`php`, Guzzle, `modern=true`) and Fern 2.31.5 (`fernapi/fern-php-sdk`, CLI 5.238.1).

## What is measured, and where it is published

| Benchmark | Runs on | How to run it | Published in |
| --- | --- | --- | --- |
| **Public APIs**: PokeAPI, Wikimedia, met.no against OpenAPI Generator (disk, time per call, memory) | GitHub Actions | runtime → Actions → *Audit public APIs* ([`audit-apis.yml`](https://github.com/sdk-generator/sdk-runtime/blob/main/.github/workflows/audit-apis.yml)), refs `main` | runtime [README](https://github.com/sdk-generator/sdk-runtime/blob/main/README.md) and [why.md](https://github.com/sdk-generator/sdk-runtime/blob/main/docs/why.md); this [README](../README.md); [CAPABILITIES §8](../docs/CAPABILITIES.md#8-faster-and-lighter-than-openapi-generator); portfolio (sdk-generator and sdk-runtime pages) |
| **Casafari** against OpenAPI Generator (disk, time, memory, Xdebug profile) | GitHub Actions | runtime → Actions → *Audit Casafari* ([`audit-casafari.yml`](https://github.com/sdk-generator/sdk-runtime/blob/main/.github/workflows/audit-casafari.yml)) | same places as above |
| **First call in a fresh process** and a warm call, without and with OPcache (`accounts`, `orders`) | GitHub Actions | runtime → Actions → *Audit speed*, `cold` ticked ([`audit-speed.yml`](https://github.com/sdk-generator/sdk-runtime/blob/main/.github/workflows/audit-speed.yml)) | runtime why.md («Where a generic generator is the better choice») and [AUDIT.md](https://github.com/sdk-generator/sdk-runtime/blob/main/docs/AUDIT.md); CAPABILITIES §8 |
| **Generation** CPU, memory and output size on two synthetic contracts | GitHub Actions, on every pull request that touches `src/`, `bin/` or `benchmark/` | *Compare with OpenAPI Generator* ([`compare-openapi-generator.yml`](../.github/workflows/compare-openapi-generator.yml)) → [`generation/run.sh`](generation/run.sh) | the run's artifact `REPORT.md` (a guard, not a published claim) |
| **Fern and OpenAPI Generator on PokeAPI** (a 350 KB answer, a list of 20, first call) | any machine with PHP 8.4, Java, Node and Docker | [`competitors/setup.sh`](competitors/setup.sh) then [`competitors/run-pokeapi.sh`](competitors/run-pokeapi.sh) | [COMPARISON.md](../docs/COMPARISON.md) §2 and §3 |
| **Stripe** against OpenAPI Generator (generated size, client + first call, memory) | same | `setup.sh` then [`competitors/run-stripe.sh`](competitors/run-stripe.sh) | COMPARISON §2 and §3; CAPABILITIES §8; this README |
| **What reaches the API when a model breaks a rule** (ours, Fern, OpenAPI Generator) | same | `setup.sh` then [`competitors/validate.php`](competitors/validate.php) per case | COMPARISON §4 |

Why some run on GitHub and some locally: the workflows compare us with OpenAPI Generator on the same runner, which anyone can rerun from the Actions tab; Fern needs its CLI and Docker, and Stripe's OpenAPI Generator SDK is 67 MB of PHP, so those run on one machine and their raw results are committed in [`competitors/results/`](competitors/results/).

## How to repeat the local ones

```bash
WORK=/tmp/bench bash benchmark/competitors/setup.sh       # about 5 minutes: contracts, answers, every SDK, installed without dev dependencies
WORK=/tmp/bench bash benchmark/competitors/run-pokeapi.sh # 7 interleaved runs of ours, Fern and OpenAPI Generator; prints medians
WORK=/tmp/bench bash benchmark/competitors/run-stripe.sh  # 9 runs without OPcache and 9 with its file cache; prints medians and sizes
php benchmark/competitors/validate.php ours age_max /tmp/bench/val   # one case of the validation table (tools: ours fern oag)
```

- `setup.sh` needs PHP 8.4 with `intl`, Composer, Java 17, Python 3, and Node and Docker for Fern. `SKIP_FERN=1` and `SKIP_STRIPE=1` leave those out. `PHP` and `COMPOSER_BIN` choose the commands (for example `PHP='docker run --rm -v /tmp:/tmp thecodingmachine/php:8.4-v4-cli php'`).
- PokeAPI's answers are taken from its [`api-data`](https://github.com/PokeAPI/api-data) repository with the host added to the URLs, because the live API may refuse automated clients. Every run checks that the model that comes back carries what was sent.
- [`oag-jar.sh`](oag-jar.sh) fetches the OpenAPI Generator jar once: Maven Central sometimes answers `429` to shared runners, so it retries, tries the second Maven host and finally takes the jar from the official Docker image. The workflows also keep the jar in the Actions cache.
- [`summary.php`](competitors/summary.php) prints the median of every metric per tool from the `.jsonl` files.

## Rules every number follows

- **One clean PHP process per sample**, tools interleaved so a slow moment of the machine hits all of them; the **median** is reported (7 runs; Stripe 9; the first call 41 processes).
- **The same answer for every tool**, served by a Guzzle mock handler: no network during a measurement.
- **Sizes are real bytes**, never `du` (which counts disk blocks and punishes small files). «Generated code» is the PHP the generator writes; «everything installed» is that plus the production dependencies (`composer install --no-dev`).
- **Compare ratios taken inside one run.** Shared runners differ by 30–60 % in absolute times from one day to another (the first call of `accounts` was 3.07 ms for OpenAPI Generator on one runner and 4.86 ms on another), while the ratio between tools stays.
- **Where we lose is published with the rest.**

## Last results (2026-12-04)

GitHub Actions (PHP 8.4.28), ours against OpenAPI Generator, medians; runs [`audit-apis`](https://github.com/sdk-generator/sdk-runtime/actions/runs/47224807979), [`audit-casafari`](https://github.com/sdk-generator/sdk-runtime/actions/runs/47224812832), [`audit-speed` accounts](https://github.com/sdk-generator/sdk-runtime/actions/runs/47361384557) and [orders](https://github.com/sdk-generator/sdk-runtime/actions/runs/47361388973) (repeated with runtime and generator 2.0.0; the ratios did not move from 1.16.0):

| | Generated code | Everything installed | Time per call | PHP peak memory |
| --- | ---: | ---: | ---: | ---: |
| PokeAPI, one Pokémon (350 KB) | 0.91 MB vs 5.15 MB | 3.61 MB vs 6.66 MB | 5.2 ms vs 10.5 ms (0.50×) | 9.7 MB vs 14.4 MB (0.67×) |
| PokeAPI, a list of 20 | | | 61 µs vs 76 µs (0.80×) | 2.4 MB vs 4.6 MB (0.52×) |
| Casafari, flat / nested models | 1.16 MB vs 4.74 MB | 4.03 MB vs 6.25 MB | 0.74× / 1.04× | 1.02× / 0.25× (2.5 MB vs 10 MB) |
| Wikimedia, short list / top of 1,000 | 0.26 MB vs 1.82 MB | 2.97 MB vs 3.31 MB | 0.54× / 0.52× | 1.03× / 0.87× |
| met.no, compact / complete forecast | 58 KB vs 386 KB | 2.76 MB vs 1.85 MB | 0.33× / 0.36× | 0.47× / 0.48× |
| Memory growth over thousands of calls | | | | 4 KiB vs 4 to 3,130 KiB |

| First call in a fresh process, small contract (median of 41) | ours | OpenAPI Generator | ratio |
| --- | ---: | ---: | ---: |
| `accounts`, no OPcache / OPcache file cache | 5.81 / 2.14 ms | 4.62 / 1.71 ms | 1.26× / 1.25× |
| `orders` (a list of models), no OPcache / file cache | 4.77 / 1.87 ms | 3.87 / 1.54 ms | 1.23× / 1.21× |
| Whole process, `accounts` | 12.13 ms | 10.68 ms | 1.14× |
| Files compiled for the first call | 36 | 26 | |
| Warm call, best of 7 × 20,000 (`accounts` / `orders`) | 71.4 / 38.4 µs | 65.9 / 52.8 µs | 1.08× / 0.73× |

Local (4 vCPU Xeon 2.1 GHz, PHP 8.4 in Docker, no OPcache unless said), raw lines in [`competitors/results/`](competitors/results/):

| PokeAPI | ours | Fern | OpenAPI Generator |
| --- | ---: | ---: | ---: |
| One Pokémon, time per call | **5.20 ms** | 12.54 ms | 12.80 ms |
| One Pokémon, PHP peak memory | **9.7 MB** | 10.3 MB | 14.4 MB |
| A list of 20, time per call | **63.8 µs** | 92.1 µs | 86.0 µs |
| Building the client | **1.1 ms** | 3.7 ms | 4.7 ms |
| First call alone, list of 20 | 4.2 ms | **2.6 ms** | 3.6 ms |
| Client + first call, list of 20 | **5.3 ms** | 6.4 ms | 8.2 ms |
| Generated code | 0.91 MB in 788 files | **0.77 MB** in 372 files | 5.15 MB in 301 files |
| Generating it (median of 3) | 4.0 s, 51 MB | | **2.5 s**, 260 MB |

| Stripe, `GET /v1/customers/{id}` (median of 9) | ours | OpenAPI Generator |
| --- | ---: | ---: |
| Generated PHP | **13.6 MB** in 13,564 files | 66.8 MB in 3,005 files |
| Client + first call, no OPcache | **6.2 ms** | 126 ms |
| Client + first call, OPcache file cache | **1.9 ms** | 16.4 ms |
| First call alone / warm call, no OPcache | 5.3 / 0.20 ms | **4.3 / 0.19 ms** |
| Memory the client and call keep | **1.3 MB** | 28 MB |

## Studies that are not repeated

Measurements made once to take a design decision; their conclusions are recorded where the decision is.

- **Unions by marks** (runtime 1.16.0, generator 1.19.0): Stripe went from 336 MB of PHP to 13.5 MB and its first call from 14.4 to 4.9 ms. Figures in the runtime's [CHANGELOG](https://github.com/sdk-generator/sdk-runtime/blob/main/CHANGELOG.md) (1.16.0).
- **Preloading when the client is built** (2026-12-03, runtime 1.14.2): it only moves the cost of the first call to the construction, so it was not adopted; `opcache.preload` brought the first call to about 0.75 ms (local Docker, not the runner; not repeated since).
- **The first exploratory comparison** (October 2026, synthetic contracts, an early SDK): [history/](history/), kept for the record.
