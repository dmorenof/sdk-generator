#!/bin/bash
D="docker run --rm --network host -v /tmp:/tmp thecodingmachine/php:8.4-v4-cli"
rm -f /tmp/bench/results-*.jsonl
for run in $(seq 1 7); do
  for sc in pokemon list; do
    [[ $sc == pokemon ]] && n=500 || n=2000
    case $((run % 3)) in 0) order='ours oag fern';; 1) order='oag fern ours';; 2) order='fern ours oag';; esac
    for t in $order; do
      case $t in ours) a=/tmp/ours/vendor/autoload.php;; oag) a=/tmp/oag/vendor/autoload.php;; fern) a=/tmp/fernpoke/sdks/php/vendor/autoload.php;; esac
      $D env AUTOLOAD=$a ANSWERS=/tmp/answers php /tmp/bench/bench-api.php pokeapi $t $sc $n >> /tmp/bench/results-$sc.jsonl
    done
  done
done
echo finished
