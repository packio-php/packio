#!/bin/sh
# Exercise RoadRunner service supervision against a disposable PostgreSQL instance.
# Build the prod-worker target first. No application ports or persistent database volumes are created.
set -eu

[ "$#" -eq 1 ] || { echo "Usage: $0 WORKER_IMAGE" >&2; exit 64; }
image=$(docker image inspect --format '{{.Id}}' "$1")
echo "Resolved worker image: $image"

network=packio-service-check-$$-$(date +%s)
db=$network-db
worker=$network-worker
state=$network-state
env="-e APP_PRODUCTION=true -e APP_DEBUG=false -e DEFAULT_DB_CONNECTION=postgres -e DATABASE_HOST=$db
    -e DATABASE_PORT=5432 -e DATABASE_NAME=packio -e DATABASE_USER=packio -e DATABASE_PASS=smoke-only
    -e APP_SECRET_ENCRYPTION_KEY=smoke-test-only-key -e LOG_CHANNEL=stderr -e WORKER_TIMEOUT=1"

cleanup() {
    docker rm -f "$worker" "$db" > /dev/null 2>&1 || true
    docker volume rm "$state" > /dev/null 2>&1 || true
    docker network rm "$network" > /dev/null 2>&1 || true
}
trap cleanup EXIT

fail() {
    echo "FAIL: $*" >&2
    docker logs --tail 50 "$worker" >&2 2>&1 || true
    exit 1
}

# wait_until SECONDS DESCRIPTION COMMAND...
wait_until() {
    attempts=$(($1 * 2))
    description=$2
    shift 2
    until "$@"; do
        attempts=$((attempts - 1))
        [ "$attempts" -gt 0 ] || fail "timed out waiting for $description"
        sleep 0.5
    done
}

# rpc METHOD SERVICE: call the RoadRunner service plugin, print the sorted process IDs it reports.
rpc() {
    docker exec "$worker" php -r 'require "/app/vendor/autoload.php";
        $result = Spiral\Goridge\RPC\RPC::create("tcp://127.0.0.1:6001")->call($argv[1], ["name" => $argv[2]]);
        $pids = array_column(is_array($result) ? $result["status"] ?? [] : [], "pid");
        sort($pids);
        echo implode(" ", $pids);' "$1" "$2"
}

pids() {
    rpc service.Statuses worker
}

postgres_ready() {
    docker exec "$db" pg_isready -U packio > /dev/null 2>&1
}

healthy() {
    docker exec "$worker" php bin/healthcheck-roadrunner-services.php > /dev/null 2>&1
}

# start_worker [DOCKER_OPTION...]
start_worker() {
    # shellcheck disable=SC2086
    docker run -d --pull=never --name "$worker" --network "$network" $env "$@" "$image" > /dev/null
}

stop_gracefully() {
    docker stop -t 15 "$worker" > /dev/null
    [ "$(docker inspect --format '{{.State.ExitCode}}' "$worker")" = 0 ] || fail "$1"
}

replaced() {
    after=$(pids)
    # shellcheck disable=SC2086
    [ "$(set -- $after; echo $#)" -eq 7 ] && [ "$after" != "$before" ] && healthy
}

has_three_workers() {
    # shellcheck disable=SC2046
    healthy && [ "$(set -- $(pids); echo $#)" -eq 3 ]
}

docker network create --internal "$network" > /dev/null
docker run -d --name "$db" --network "$network" --tmpfs /var/lib/postgresql/data \
    -e POSTGRES_DB=packio -e POSTGRES_USER=packio -e POSTGRES_PASSWORD=smoke-only postgres:17-alpine > /dev/null
wait_until 30 PostgreSQL postgres_ready
# shellcheck disable=SC2086
docker run --rm --pull=never --network "$network" $env --entrypoint php "$image" \
    vendor/bin/laminas cycle:migration:run -n > /dev/null

# task_logged TASK MESSAGE: the worker log has this scheduler message for this task.
task_logged() {
    docker logs "$worker" 2>&1 | grep -F "$2" | grep -qE "task[\\\"]+:[\\\"]+$1[\\\"]"
}

update_check_failed() {
    task_logged update:check 'Scheduled task {task} failed with exit code {exit_code} after {duration}s'
}

cleanup_finished() {
    task_logged worker:cleanup 'Scheduled task {task} finished in {duration}s'
}

# The network is internal, so update:check fails by design. A failed task must not restart the scheduler.
start_worker -e PACKIO_WORKER_NUM=7 -e MAINTENANCE_INTERVAL_SECONDS=5
wait_until 60 "worker health" healthy
echo "PASS: seven queue processes and one scheduler are healthy."

wait_until 60 "the failed update check" update_check_failed
docker logs "$worker" 2>&1 | grep -F 'failed with exit code {exit_code}' | grep -E 'task[\\"]+:[\\"]+update:check[\\"]' \
    | grep -qE 'exit_code[\\"]+:1[,}]' \
    || fail "the failed update check was logged without its exit code"
wait_until 60 "a successful worker cleanup" cleanup_finished
scheduler_before=$(rpc service.Statuses scheduler)
[ -n "$scheduler_before" ] || fail "the scheduler process is not running"
sleep 6 # longer than restart_sec (2) in config/roadrunner/services.yaml
[ "$(rpc service.Statuses scheduler)" = "$scheduler_before" ] || fail "the scheduler restarted after a failed task"
echo "PASS: a failed task is logged and does not restart the scheduler."

schedule=$(docker exec "$worker" php vendor/bin/laminas schedule:list)
for command in worker:cleanup audit:log:prune sign-in-history:prune update:check rate-limit:cleanup \
    email-verification:cleanup password-reset:cleanup source:oauth:refresh-maintenance webhook:events:prune; do
    case "$schedule" in
        *"$command"*) ;;
        *) fail "schedule:list does not show $command: $schedule" ;;
    esac
done
case "$schedule" in
    *"every 5 s"*) ;;
    *) fail "schedule:list does not show the configured interval: $schedule" ;;
esac
echo "PASS: schedule:list shows all nine tasks and the configured interval."

for signal in TERM KILL; do
    before=$(pids)
    docker exec "$worker" sh -c 'kill "$1" "$2"' sh "-$signal" "${before%% *}"
    wait_until 60 "a replacement worker after $signal" replaced
    echo "PASS: worker replaced after $signal"
done

rpc service.Terminate scheduler > /dev/null
! healthy || fail "the healthcheck accepted a missing scheduler service"
echo "PASS: healthcheck detects missing scheduler service."

stop_gracefully "shutdown required a forced kill"
docker rm "$worker" > /dev/null
start_worker -e PACKIO_WORKER_NUM=3
wait_until 60 "three queue consumers" has_three_workers
echo "PASS: changing PACKIO_WORKER_NUM starts three queue consumers."
stop_gracefully "the full service set did not stop gracefully"
docker rm "$worker" > /dev/null

# A missed run is caught up once after a restart, which needs the state on the volume to be writable and kept.
# Without the state the first run would come a full interval after the start.
reset_cleanups() {
    docker logs "$worker" 2>&1 | grep -F 'Scheduled task {task} started' | grep -c 'password-reset:cleanup' || true
}

reset_cleanup_started() {
    [ "$(reset_cleanups)" -gt 0 ]
}

reset_cleanup_finished() {
    task_logged password-reset:cleanup 'Scheduled task {task} finished in {duration}s'
}

docker volume create "$state" > /dev/null
start_worker -e PASSWORD_RESET_CLEANUP_INTERVAL_SECONDS=30 -v "$state:/app/data/scheduler"
wait_until 60 "the first run of an interval task" reset_cleanup_finished
docker rm -f "$worker" > /dev/null
sleep 62 # two missed runs; the next regular one is far from the check below
start_worker -e PASSWORD_RESET_CLEANUP_INTERVAL_SECONDS=30 -v "$state:/app/data/scheduler"
wait_until 20 "the missed run right after the start" reset_cleanup_started
sleep 2
[ "$(reset_cleanups)" -eq 1 ] || fail "the missed runs were not caught up exactly once"
echo "PASS: missed runs are caught up once after a restart."

if output=$(docker run --rm --pull=never --network none -e PACKIO_WORKER_NUM=0 "$image" 2>&1); then
    fail "an invalid worker count was accepted"
fi
case "$output" in
    *"positive integer"*) ;;
    *) fail "an invalid worker count was rejected without an explanation: $output" ;;
esac
echo "PASS: invalid worker count is rejected."
