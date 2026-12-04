#!/usr/bin/env bash
# PokeAPI: ours, OpenAPI Generator and Fern, 7 interleaved runs, one fresh PHP process per sample.
# Usage: WORK=/dir PHP='php' bash run-pokeapi.sh   (WORK as left by setup.sh)
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
WORK="${WORK:?Set WORK to the directory setup.sh filled}"
PHP="${PHP:-php}"
RUNS="${RUNS:-7}"
rm -f "$WORK"/results-pokemon.jsonl "$WORK"/results-list.jsonl
for run in $(seq 1 "$RUNS"); do
  for sc in pokemon list; do
    [[ $sc == pokemon ]] && n=500 || n=2000
    case $((run % 3)) in 0) order='ours oag fern';; 1) order='oag fern ours';; 2) order='fern ours oag';; esac
    for t in $order; do
      case $t in ours) a=$WORK/ours;; oag) a=$WORK/oag;; fern) a=$WORK/fern/sdks/php;; esac
      $PHP -d opcache.enable_cli=0 "$here/bench-api.php" pokeapi "$t" "$sc" "$n" "$a/vendor/autoload.php" "$WORK/answers" >> "$WORK/results-$sc.jsonl"
    done
  done
done
php "$here/summary.php" "$WORK"/results-pokemon.jsonl "$WORK"/results-list.jsonl
