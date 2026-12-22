#!/bin/sh
set -eu
php bin/init-db.php
worker_pids=
stop_workers() {
    for worker_pid in $worker_pids; do kill "$worker_pid" 2>/dev/null || true; done
    wait || true
}
trap stop_workers EXIT
trap 'exit 0' TERM INT
queues="default reports ai"
[ "${SEARCH_ENABLED:-0}" = "0" ] || queues="$queues search"
[ "${CLICKHOUSE_ENABLED:-0}" = "0" ] || queues="$queues analytics"
for queue in $queues; do
    php bin/worker.php --queue="$queue" &
    worker_pids="$worker_pids $!"
done
while :; do
    for worker_pid in $worker_pids; do
        kill -0 "$worker_pid" 2>/dev/null || exit 1
    done
    sleep 2
done
