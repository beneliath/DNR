#!/bin/bash
set -euo pipefail
# Separate PHP invocations release the persistent-file lifecycle lock after each job.
worker() {
    while true; do
        result=0
        timeout --signal=TERM --kill-after=10s 6h runuser -u www-data -- php /opt/dnr/bin/process_database_backups.php || result=$?
        # A timed-out snapshot is recovered on the next iteration. Unexpected
        # worker failures must fail the container instead of appearing healthy.
        if [[ "$result" != 0 && "$result" != 124 && "$result" != 137 ]]; then return "$result"; fi
        sleep 2
    done
}
worker &
worker_pid=$!
echo "$worker_pid" > /var/run/apache2/backup-worker.pid
apache2-foreground &
apache_pid=$!
stop() {
    kill "$worker_pid" "$apache_pid" 2>/dev/null || true
    wait "$worker_pid" "$apache_pid" 2>/dev/null || true
}
trap stop EXIT
trap 'exit 0' TERM INT
wait -n "$worker_pid" "$apache_pid"
exit 1
