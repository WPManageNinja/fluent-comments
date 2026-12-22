#!/usr/bin/env bash
# Every tests/*Test.php, failing on a failed check, a fatal, or any PHP
# warning, notice or deprecation - those mean a stub no longer matches
# what the code under test reads.
set -u
cd "$(dirname "$0")/.."
status=0
for t in tests/*Test.php; do
    if ! out=$(php -d error_reporting=E_ALL -d display_errors=1 "$t" 2>&1); then
        echo "$out" | grep -E 'FAIL|Fatal' | head -5
        echo "$t failed"
        status=1
        continue
    fi
    if echo "$out" | grep -qE '^(PHP )?(Warning|Notice|Deprecated):'; then
        echo "$out" | grep -E '^(PHP )?(Warning|Notice|Deprecated):' | head -3
        echo "$t printed warnings"
        status=1
        continue
    fi
    echo "$t: $(echo "$out" | tail -1)"
done
exit $status
