#!/usr/bin/env bash
# Run every offline probe. Exit 1 if any file fails. No API key needed.
set -u
cd "$(dirname "$0")/.." || exit 2
status=0
for probe in tests/*/*-probes.php tests/domain/*.php; do
    [ -f "$probe" ] || continue
    printf '%-52s' "$probe"
    if out=$(php "$probe" 2>&1); then
        echo "$(echo "$out" | tail -1)"
    else
        echo "FAILED"
        echo "$out" | grep -E '^(FAIL|not ok)' | head -20
        status=1
    fi
done
exit $status
