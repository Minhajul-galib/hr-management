#!/usr/bin/env bash
# =============================================================================
#  pull-prod-db.sh  -  copy PRODUCTION data into the DEV database
# =============================================================================
#  Why: develop and test against real data. Production is never changed.
#
#  PROD is only ever READ:
#    * pg_dump inside hr-prod-db (read-only transaction, plus the session is
#      forced read-only via PGOPTIONS, so even a bug here could not write)
#    * docker cp of the uploads folder out of hr-prod-app
#  Everything that WRITES (drop/create/restore/migrate) targets hr-management-*
#  only, and the script refuses to run if the "dev" container is not in the
#  hr-management compose project.
#
#  What it does
#    1. dumps prod  ->  ~/backups/hr-dev-pull/prod_<time>.dump   (mode 600)
#    2. backs up the current dev DB  ->  dev-before_<time>.dump
#    3. stops the dev queue worker, drops + recreates the dev database
#    4. restores the prod dump into it
#    5. copies uploaded files (storage/app) from prod into dev
#    6. runs `php artisan migrate` in dev (so unreleased migrations are tested
#       against real data), then restarts the queue worker
#
#  Not copied (rows left out of the dump): sessions, cache, queued/failed jobs,
#  job batches, password-reset tokens, pulse_* and telescope_* monitoring data.
#  Pending prod jobs must never run in dev, and the rest is just noise.
#
#  Usage:   docker/pull-prod-db.sh [options]
#    --dry-run     dump prod + verify + show what would be copied; dev untouched
#    --no-files    skip the uploaded files (database only)
#    --yes         do not ask for confirmation (needed when there is no terminal)
#    --from FILE   restore FILE (a pg_dump -Fc file) instead of dumping prod.
#                  Prod is not contacted. Use it to reset dev to an earlier
#                  snapshot, or to UNDO a pull with a dev-before_*.dump file.
#    -h, --help
#
#  Heads-up after a pull
#    * Dev now holds real employee data. Keep it off public networks and never
#      commit the dumps. Dev login = the prod accounts (prod password hashes).
#    * Dev APP_KEY differs from prod. Today nothing uses encrypted casts; if
#      that changes, encrypted columns will not decrypt in dev.
#    * RolePermissionSeeder deletes every non-demo user when APP_ENV is not
#      production. Running `db:seed` in dev wipes the pulled users: pull again.
# =============================================================================
set -Eeuo pipefail

PROD_PROJECT=hr-prod
PROD_DB_CONTAINER=hr-prod-db
PROD_APP_CONTAINER=hr-prod-app
PROD_APP_STORAGE=/var/www/html/storage/app

DEV_PROJECT=hr-management
DEV_DB_CONTAINER=hr-management-db
DEV_APP_CONTAINER=hr-management-app
DEV_QUEUE_CONTAINER=hr-management-queue

# Tables whose ROWS are not copied (the tables themselves are).
EXCLUDE_DATA=(sessions cache cache_locks jobs failed_jobs job_batches password_reset_tokens 'pulse_*' 'telescope_*')

BACKUP_DIR="${HR_PULL_BACKUP_DIR:-$HOME/backups/hr-dev-pull}"
KEEP=3

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
STAMP="$(date +%Y%m%d_%H%M%S)"

DRY_RUN=0; WITH_FILES=1; ASSUME_YES=0; FROM_FILE=""

info() { printf '\033[1;34m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33mWARN:\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31mERROR:\033[0m %s\n' "$*" >&2; exit 1; }

usage() { sed -n '/^#  Usage:/,/^#    -h, --help/p' "${BASH_SOURCE[0]}" | sed 's/^#  \{0,2\}//'; }

while [[ $# -gt 0 ]]; do
    case "$1" in
        --dry-run)  DRY_RUN=1 ;;
        --no-files) WITH_FILES=0 ;;
        --yes|-y)   ASSUME_YES=1 ;;
        --from)     [[ $# -ge 2 ]] || die "--from needs a file"; FROM_FILE="$2"; shift ;;
        -h|--help)  usage; exit 0 ;;
        *)          usage; die "unknown option: $1" ;;
    esac
    shift
done

# ----------------------------------------------------------------------------
#  Safety checks
# ----------------------------------------------------------------------------
command -v docker >/dev/null || die "docker not found"

project_of() { docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$1" 2>/dev/null || true; }
running()    { [[ "$(docker inspect -f '{{.State.Running}}' "$1" 2>/dev/null || true)" == "true" ]]; }

running "$DEV_DB_CONTAINER" || die "$DEV_DB_CONTAINER is not running (start the dev stack first)"
[[ "$(project_of "$DEV_DB_CONTAINER")" == "$DEV_PROJECT" ]] \
    || die "$DEV_DB_CONTAINER is not in the '$DEV_PROJECT' compose project - refusing to write to it"

DEV_DB="$(docker exec "$DEV_DB_CONTAINER" printenv POSTGRES_DB)"
DEV_USER="$(docker exec "$DEV_DB_CONTAINER" printenv POSTGRES_USER)"
[[ -n "$DEV_DB" && -n "$DEV_USER" ]] || die "could not read the dev database name/user from $DEV_DB_CONTAINER"
case "$DEV_DB" in postgres|template0|template1|testing) die "dev database name '$DEV_DB' looks wrong" ;; esac

if [[ -z "$FROM_FILE" ]]; then
    running "$PROD_DB_CONTAINER" || die "$PROD_DB_CONTAINER is not running"
    [[ "$(project_of "$PROD_DB_CONTAINER")" == "$PROD_PROJECT" ]] \
        || die "$PROD_DB_CONTAINER is not in the '$PROD_PROJECT' compose project"
    PROD_DB="$(docker exec "$PROD_DB_CONTAINER" printenv POSTGRES_DB)"
    PROD_USER="$(docker exec "$PROD_DB_CONTAINER" printenv POSTGRES_USER)"
    [[ -n "$PROD_DB" && -n "$PROD_USER" ]] || die "could not read the prod database name/user"
    [[ "$PROD_DB_CONTAINER" != "$DEV_DB_CONTAINER" && "$PROD_DB" != "$DEV_DB" ]] \
        || die "prod and dev point at the same database - refusing"
else
    [[ -f "$FROM_FILE" ]] || die "--from file not found: $FROM_FILE"
    WITH_FILES=0
fi

# The dev DB port is published on all interfaces, which is fine for fake data
# but not for real employee data.
DEV_DB_PORTS="$(docker port "$DEV_DB_CONTAINER" 5432/tcp 2>/dev/null || true)"
if [[ "$DEV_DB_PORTS" == 0.0.0.0:* || "$DEV_DB_PORTS" == *$'\n'0.0.0.0:* ]]; then
    warn "dev database is published on ALL interfaces ($(head -1 <<<"$DEV_DB_PORTS"))."
    warn "After this pull it holds real HR data. In compose.yaml use '127.0.0.1:\${FORWARD_DB_PORT:-5444}:5432' and recreate the db container."
fi

# ----------------------------------------------------------------------------
#  Helpers
# ----------------------------------------------------------------------------
dev_psql() { docker exec -i "$DEV_DB_CONTAINER" psql -U "$DEV_USER" -v ON_ERROR_STOP=1 -X -q "$@"; }

prune() {  # prune <prefix>: keep the newest $KEEP files
    ls -1t "$BACKUP_DIR/$1"_*.dump 2>/dev/null | tail -n +"$((KEEP + 1))" | xargs -r rm -f -- || true
}

QUEUE_STOPPED=0
DEV_TOUCHED=0
PART_FILE=""
STAGE_DIR=""

on_exit() {
    local rc=$?
    [[ -n "$PART_FILE" ]] && rm -f -- "$PART_FILE"
    [[ -n "$STAGE_DIR" ]] && rm -rf -- "$STAGE_DIR"
    if (( rc != 0 && DEV_TOUCHED )); then
        warn "stopped part-way: the dev database may be empty or incomplete."
        [[ -n "${DEV_BEFORE:-}" && -f "${DEV_BEFORE:-}" ]] && \
            warn "undo with:  $0 --from '$DEV_BEFORE' --yes"
        (( QUEUE_STOPPED )) && warn "dev queue worker left stopped: docker start $DEV_QUEUE_CONTAINER"
    elif (( QUEUE_STOPPED )); then
        docker start "$DEV_QUEUE_CONTAINER" >/dev/null && info "dev queue worker restarted"
    fi
}
trap on_exit EXIT

mkdir -p "$BACKUP_DIR"; chmod 700 "$BACKUP_DIR"

# ----------------------------------------------------------------------------
#  1. Get the dump (read-only on prod)
# ----------------------------------------------------------------------------
if [[ -n "$FROM_FILE" ]]; then
    DUMP="$FROM_FILE"
    info "using existing dump: $DUMP (prod is not contacted)"
else
    DUMP="$BACKUP_DIR/prod_${STAMP}.dump"
    PART_FILE="$DUMP.part"
    info "dumping prod '$PROD_DB' (read-only) ..."
    dump_args=(-U "$PROD_USER" -d "$PROD_DB" -Fc --no-owner --no-acl)
    for t in "${EXCLUDE_DATA[@]}"; do dump_args+=("--exclude-table-data=$t"); done
    ( umask 077
      docker exec -e PGOPTIONS='-c default_transaction_read_only=on' \
          "$PROD_DB_CONTAINER" pg_dump "${dump_args[@]}" > "$PART_FILE" )
    mv -- "$PART_FILE" "$DUMP"; PART_FILE=""
    chmod 600 "$DUMP"
    prune prod
fi

# Verify it is a readable archive that really contains this app's tables.
TOC="$(docker exec -i "$DEV_DB_CONTAINER" pg_restore -l < "$DUMP")" || die "not a valid pg_dump -Fc archive: $DUMP"
grep -q ' TABLE public users '      <<<"$TOC" || die "dump has no 'users' table - wrong database?"
grep -q ' TABLE public migrations ' <<<"$TOC" || die "dump has no 'migrations' table - wrong database?"
info "dump OK: $(du -h "$DUMP" | cut -f1), $(grep -c ' TABLE DATA ' <<<"$TOC") tables with data  ($DUMP)"

# ----------------------------------------------------------------------------
#  Uploaded files (staged out of prod, read-only)
# ----------------------------------------------------------------------------
sync_files() {  # sync_files <dry|real>
    running "$PROD_APP_CONTAINER" || { warn "$PROD_APP_CONTAINER not running - files skipped"; return 0; }
    STAGE_DIR="$(mktemp -d)"
    docker cp "$PROD_APP_CONTAINER:$PROD_APP_STORAGE/." "$STAGE_DIR/" >/dev/null
    local flags=(-rlt --no-perms --exclude='.gitignore' --itemize-changes)
    [[ "$1" == dry ]] && flags+=(--dry-run)
    local out; out="$(rsync "${flags[@]}" "$STAGE_DIR/" "$ROOT/storage/app/" | grep -v '^\.d' || true)"
    local n; n="$(grep -c '^>f' <<<"$out" || true)"
    if [[ "$1" == dry ]]; then info "files: $n would be copied into storage/app"
    else
        # Sail runs as uid 1000; files written by root would be unreadable/unwritable for it.
        (( EUID == 0 )) && chown -R --reference="$ROOT/storage/app" "$ROOT/storage/app"
        info "files: $n copied into storage/app"
    fi
    rm -rf -- "$STAGE_DIR"; STAGE_DIR=""
}

if (( DRY_RUN )); then
    info "DRY RUN - nothing in dev was changed. It would:"
    echo "     - back up dev '$DEV_DB' to $BACKUP_DIR/dev-before_${STAMP}.dump"
    echo "     - stop $DEV_QUEUE_CONTAINER, DROP and recreate database '$DEV_DB' in $DEV_DB_CONTAINER"
    echo "     - restore $(basename "$DUMP") into it, then run artisan migrate in $DEV_APP_CONTAINER"
    (( WITH_FILES )) && sync_files dry
    exit 0
fi

# ----------------------------------------------------------------------------
#  2. Confirm
# ----------------------------------------------------------------------------
echo
echo "  This will DELETE the dev database '$DEV_DB' (container $DEV_DB_CONTAINER)"
echo "  and replace it with: $(basename "$DUMP")"
echo "  Prod is not modified. The current dev DB is backed up first."
echo
if (( ! ASSUME_YES )); then
    [[ -t 0 ]] || die "no terminal to confirm on - re-run with --yes"
    read -r -p "  Type the dev database name ($DEV_DB) to continue: " ANSWER
    [[ "$ANSWER" == "$DEV_DB" ]] || die "aborted - nothing was changed"
fi

# ----------------------------------------------------------------------------
#  3. Back up dev, stop the worker, replace the database
# ----------------------------------------------------------------------------
DEV_BEFORE=""
DEV_DB_EXISTS="$(dev_psql -d postgres -Atc "select 1 from pg_database where datname='$DEV_DB'" </dev/null)"
if [[ "$DEV_DB_EXISTS" == 1 ]]; then
    DEV_BEFORE="$BACKUP_DIR/dev-before_${STAMP}.dump"
    info "backing up current dev DB -> $DEV_BEFORE"
    ( umask 077
      docker exec "$DEV_DB_CONTAINER" pg_dump -U "$DEV_USER" -d "$DEV_DB" -Fc --no-owner --no-acl > "$DEV_BEFORE" )
    prune dev-before
fi

if running "$DEV_QUEUE_CONTAINER"; then
    docker stop "$DEV_QUEUE_CONTAINER" >/dev/null; QUEUE_STOPPED=1
    info "dev queue worker stopped"
fi

DEV_TOUCHED=1
info "recreating dev database '$DEV_DB' ..."
dev_psql -d postgres -c "DROP DATABASE IF EXISTS \"$DEV_DB\" WITH (FORCE)" \
                     -c "CREATE DATABASE \"$DEV_DB\" OWNER \"$DEV_USER\""

info "restoring ..."
docker exec -i "$DEV_DB_CONTAINER" pg_restore -U "$DEV_USER" -d "$DEV_DB" \
    --no-owner --no-acl --exit-on-error < "$DUMP"

# ----------------------------------------------------------------------------
#  4. Files, migrations, summary
# ----------------------------------------------------------------------------
(( WITH_FILES )) && sync_files real

if running "$DEV_APP_CONTAINER"; then
    info "running pending dev migrations ..."
    docker exec -u sail "$DEV_APP_CONTAINER" php artisan migrate --no-interaction
else
    warn "$DEV_APP_CONTAINER is not running - run 'php artisan migrate' once it is up"
fi

USERS="$(dev_psql -d "$DEV_DB" -Atc 'select count(*) from users')"
info "done. dev '$DEV_DB' now has the prod data ($USERS users)."
DEV_TOUCHED=0
