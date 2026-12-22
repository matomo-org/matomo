#!/usr/bin/env bash
#
# Fails if the buckets of a suite do not together hold every test file exactly once.
# Usage: check-bucket-coverage.sh <suite> <bucket-count>
set -euo pipefail

suite=$1
count=$2
script="$(dirname "$0")/list-bucket-tests.php"

all=$(php "$script" "$suite" 0 1 --list | sort -u)
union=$(for i in $(seq 0 $((count - 1))); do php "$script" "$suite" "$i" "$count" --list; done | sort)

if [ "$all" != "$union" ]; then
  echo "::error::$suite buckets miss or duplicate test files"
  diff <(echo "$all") <(echo "$union") || true
  exit 1
fi
echo "$suite: $(echo "$all" | wc -l) files, each in exactly one of $count buckets"
