#!/usr/bin/env bash
# Stripe: ours (sdk-generator/stripe-sdk) against OpenAPI Generator from the same contract; client + first call in a
# fresh process, without OPcache and with OPcache's file cache. Usage: WORK=/dir PHP='php' RUNS=9 bash run-stripe.sh
# Expects $WORK/stripe/ours and $WORK/stripe/oag as left by setup.sh.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
WORK="${WORK:?Set WORK}"; PHP="${PHP:-php}"; RUNS="${RUNS:-9}"
S=$WORK/stripe
cache=$WORK/opcache-stripe
for mode in plain opcache; do
  if [[ $mode == opcache ]]; then
    rm -rf "$cache"; mkdir -p "$cache"; chmod 777 "$cache"  # the PHP user may differ (Docker)
    flags="-d opcache.enable_cli=1 -d opcache.file_cache=$cache -d opcache.file_cache_only=1 -d memory_limit=-1"
    for t in ours oag; do $PHP $flags "$here/stripe-call.php" $t "$S/$t/vendor/autoload.php" > /dev/null; done  # fill the cache
  else
    flags="-d opcache.enable_cli=0 -d memory_limit=-1"
  fi
  for run in $(seq 1 "$RUNS"); do
    if (( run % 2 )); then order='ours oag'; else order='oag ours'; fi
    for t in $order; do
      $PHP $flags "$here/stripe-call.php" $t "$S/$t/vendor/autoload.php" | sed "s/^{/{\"scenario\":\"stripe-$mode\",/"
    done
  done > "$WORK/results-stripe-$mode.jsonl"
done
php "$here/summary.php" "$WORK/results-stripe-plain.jsonl" "$WORK/results-stripe-opcache.jsonl"
bytes() { find "$@" -type f -name '*.php' -printf '%s\n' | paste -sd+ | bc; }
echo; echo "Generated PHP: ours $(bytes "$S/ours/src") B in $(find "$S/ours/src" -name '*.php' | wc -l) files; OpenAPI Generator $(bytes "$S/oag/lib") B in $(find "$S/oag/lib" -name '*.php' | wc -l) files"
