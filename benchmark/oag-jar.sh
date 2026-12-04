#!/usr/bin/env bash
# Prints the path of the OpenAPI Generator CLI jar, downloading it once.
# Maven Central answers 429 to shared CI runners at times: retry with a longer wait, then fall back to the jar inside
# the official Docker image of the same version. Usage: JAR=$(bash benchmark/oag-jar.sh [version] [file])
set -euo pipefail
VERSION="${1:-7.26.0}"
JAR="${2:-${RUNNER_TEMP:-/tmp}/openapi-generator-cli-$VERSION.jar}"
ok() { [[ -s "$JAR" ]] && [[ "$(java -jar "$JAR" version 2>/dev/null | tail -1)" == "$VERSION" ]]; }
if ! ok; then
  for url in "https://repo.maven.apache.org/maven2/org/openapitools/openapi-generator-cli/$VERSION/openapi-generator-cli-$VERSION.jar" \
             "https://repo1.maven.org/maven2/org/openapitools/openapi-generator-cli/$VERSION/openapi-generator-cli-$VERSION.jar"; do
    curl -fLsS --retry 5 --retry-delay 15 --retry-all-errors -o "$JAR" "$url" >&2 && ok && break || rm -f "$JAR"
  done
fi
if ! ok && command -v docker >/dev/null; then
  echo "Maven Central refused; taking the jar from openapitools/openapi-generator-cli:v$VERSION" >&2
  id=$(docker create "openapitools/openapi-generator-cli:v$VERSION")
  docker cp "$id:/opt/openapi-generator/modules/openapi-generator-cli/target/openapi-generator-cli.jar" "$JAR" >&2
  docker rm "$id" >/dev/null
fi
ok || { echo "Could not obtain OpenAPI Generator $VERSION" >&2; exit 1; }
echo "$JAR"
