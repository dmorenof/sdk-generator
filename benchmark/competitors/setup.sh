#!/usr/bin/env bash
# Builds everything the comparison with Fern and OpenAPI Generator measures, in $WORK:
#   answers/            PokeAPI's real answers (Pikachu, 350,806 bytes; a page of 20) from its api-data repository
#   ours/ oag/ fern/    the PokeAPI SDK from each generator, installed without dev dependencies
#   stripe/ours stripe/oag   the published Stripe SDK (sdk-generator/stripe-sdk) and OpenAPI Generator's from its contract
# Needs: PHP 8.4 with intl, Composer, Java 17, Python 3, and for Fern Node (npm) and Docker.
# Usage: WORK=/dir [PHP=php] [COMPOSER_BIN=composer] [SKIP_FERN=1] [SKIP_STRIPE=1] bash setup.sh
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"; root="$(cd "$here/../.." && pwd)"
WORK="${WORK:?Set WORK to an empty directory}"; PHP="${PHP:-php}"; COMPOSER_BIN="${COMPOSER_BIN:-composer}"
OAG_VERSION=7.26.0; FERN_CLI=5.238.1
mkdir -p "$WORK" && cd "$WORK"
install() { (cd "$1" && $COMPOSER_BIN install --no-dev --prefer-dist --no-interaction --no-progress --quiet); }
oag() { # contract, output, package
  java -Xmx3g -jar "$JAR" generate --skip-validate-spec -g php -i "$1" -o "$2" \
    --additional-properties="invokerPackage=OpenAPI\\Client,composerPackageName=$3,library=guzzle,modern=true" \
    --global-property='modelDocs=false,apiDocs=false,modelTests=false,apiTests=false' > "$2.log" 2>&1
  install "$2"
}
JAR=$(bash "$root/benchmark/oag-jar.sh" "$OAG_VERSION" "$WORK/openapi-generator-cli-$OAG_VERSION.jar")

# PokeAPI: the published contract and two real answers, with the host added to the URLs as the live API sends them.
curl -fsSL -o openapi.yml https://raw.githubusercontent.com/PokeAPI/pokeapi/master/openapi.yml
mkdir -p answers
python3 - <<'PY'
import json, urllib.request
base = "https://raw.githubusercontent.com/PokeAPI/api-data/master/data/api/v2/"
get = lambda p: json.load(urllib.request.urlopen(base + p))
def host(o):
    if isinstance(o, dict): return {k: host(v) for k, v in o.items()}
    if isinstance(o, list): return [host(v) for v in o]
    return "https://pokeapi.co" + o if isinstance(o, str) and o.startswith("/api/v2/") else o
open("answers/pokemon.json", "w").write(json.dumps(host(get("pokemon/25/index.json")), separators=(",", ":")))
page = host(get("pokemon/index.json")); page["results"] = page["results"][:20]
page["next"] = "https://pokeapi.co/api/v2/pokemon/?offset=20&limit=20"
open("answers/list.json", "w").write(json.dumps(page, separators=(",", ":")))
PY

rm -rf ours oag fern
(cd "$root" && $COMPOSER_BIN install --no-dev --prefer-dist --no-interaction --no-progress --quiet)
$PHP "$root/bin/generate-sdk.php" openapi.yml ours PokeApiSDK bench/pokeapi > ours.log
install ours
oag openapi.yml oag bench/pokeapi

if [[ -z "${SKIP_FERN:-}" ]]; then
  # Fern generates locally in Docker without an account; its newer sdk-config.yml asks for an image that does not exist,
  # so the classic generators.yml is used. Fern's SDK finds its HTTP client through discovery: Guzzle is added.
  npm i -g "fern-api@$FERN_CLI" > /dev/null
  mkdir -p fern && (cd fern && FERN_NO_VERSION_REDIRECTION=true fern init --openapi ../openapi.yml --organization bench > /dev/null \
    && rm -f fern/sdk-config.yml && cp "$here/fern-generators.yml" fern/generators.yml \
    && FERN_NO_VERSION_REDIRECTION=true fern generate --local --group php-sdk > /dev/null)
  (cd fern/sdks/php && $COMPOSER_BIN require 'guzzlehttp/guzzle:^7' --update-no-dev --prefer-dist --no-interaction --no-progress --quiet)
fi

# The small contract of the validation table (users.yaml), from the three generators, in val/.
rm -rf val && mkdir -p val
$PHP "$root/bin/generate-sdk.php" "$here/users.yaml" val/ours Val bench/val > val/ours.log && install val/ours
oag "$here/users.yaml" val/oag bench/val
if [[ -z "${SKIP_FERN:-}" ]]; then
  mkdir -p val/fern && (cd val/fern && FERN_NO_VERSION_REDIRECTION=true fern init --openapi "$here/users.yaml" --organization bench > /dev/null \
    && rm -f fern/sdk-config.yml && sed 's/Bench\\PokeApi/Bench\\Users/; s#bench/pokeapi#bench/users#; s#path: ../sdks/php#path: ../../sdks/php#' \
       "$here/fern-generators.yml" > fern/generators.yml && FERN_NO_VERSION_REDIRECTION=true fern generate --local --group php-sdk > /dev/null)
  (cd val/sdks/php && $COMPOSER_BIN require 'guzzlehttp/guzzle:^7' --update-no-dev --prefer-dist --no-interaction --no-progress --quiet)
fi

if [[ -z "${SKIP_STRIPE:-}" ]]; then
  rm -rf stripe stripe-sdk && mkdir -p stripe/ours
  git clone -q --depth 1 https://github.com/sdk-generator/stripe-sdk stripe-sdk
  cp -r stripe-sdk/composer.json stripe-sdk/src stripe/ours/ && install stripe/ours
  oag stripe-sdk/contract/stripe-spec3.json stripe/oag bench/stripe
fi
echo "Ready in $WORK"
