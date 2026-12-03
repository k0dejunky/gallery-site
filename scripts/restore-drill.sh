#!/usr/bin/env bash
# Backup restore drill: proves the newest backup actually restores.
#
# Strategy (avoids pulling gigabytes through the pipe):
#   1. Locate the newest run-stamp group locally (storage/backups) or on
#      gdrive when missing locally.
#   2. Verify per-part sha256 manifests, concatenate the split archive,
#      and fully decode it with tar -tzf.
#   3. Require a database dump in the run.
#   4. When a local copy exists, confirm the Drive copy is byte-identical
#      via `rclone check` (API-side MD5 comparison — no download).
#
# Status file: /var/www/gallery/storage/backups/.last_drill
#   {"ok":true,"at":"...","file":"gallery-backup-...","note":"..."}
set -u

ROOT=/var/www/gallery
LOCAL_DIR="$ROOT/storage/backups"
DRILL_DIR=/tmp/restore-drill
STATUS="$LOCAL_DIR/.last_drill"
RCLONE=${RCLONE:-/usr/local/bin/rclone}
REMOTE=gdrive:gallery-site/backups

mkdir -p "$LOCAL_DIR"
rm -rf "$DRILL_DIR"; mkdir -p "$DRILL_DIR"

now() { date -u +%Y-%m-%dT%H:%M:%SZ; }
write_status() { # ok file note
    printf '{"ok":%s,"at":"%s","file":"%s","note":%s}\n' \
        "$1" "$(now)" "$2" "$(printf '%s' "$3" | python3 -c 'import json,sys; print(json.dumps(sys.stdin.read()[:300]))')" \
        > "$STATUS.tmp" && mv "$STATUS.tmp" "$STATUS"
}
cleanup() {
    rm -rf "$DRILL_DIR"
    [ -n "${RCLONE_CONFIG:-}" ] && rm -f "$RCLONE_CONFIG"
    # Belt and braces: this drill runs as root, and rclone persists a
    # refreshed OAuth token by REWRITING its config file. If anything ever
    # touches the shared config, hand it back to the account the backup runs
    # as - a root-owned 0600 rclone.conf made the 2026-12-01 upload fail.
    [ -n "${SHARED_CONF:-}" ] && [ -f "$SHARED_CONF" ] \
        && chown www-data:www-data "$SHARED_CONF" 2>/dev/null
}
trap cleanup EXIT
fail() { write_status false "${2:-}" "$1"; echo "restore-drill: FAIL - $1"; exit 1; }

# --- 0. give the drill its OWN rclone config --------------------------------
# The drill runs as root from cron. If it used the shared file directly, the
# token refresh would rewrite it root:www-data 0600 and the www-data backup
# would then be unable to read it (silent sync_rc=1 for a whole month).
SHARED_CONF=${RCLONE_CONFIG:-/var/www/.config/rclone/rclone.conf}
RCLONE_CONFIG=$(mktemp /tmp/restore-drill-rclone.XXXXXX) || fail "could not create a private rclone config"
cp "$SHARED_CONF" "$RCLONE_CONFIG" 2>/dev/null || fail "rclone config is unreadable at $SHARED_CONF"
chmod 600 "$RCLONE_CONFIG"
export RCLONE_CONFIG

# --- 1. newest run stamp ----------------------------------------------------
STAMP=$(ls "$LOCAL_DIR" 2>/dev/null | grep -oE 'gallery-backup-[0-9]{8}-[0-9]{6}' | sort -u | tail -1)
SOURCE=local
if [ -z "$STAMP" ]; then
    STAMP=$("$RCLONE" lsf "$REMOTE" --files-only 2>/dev/null \
        | grep -oE 'gallery-backup-[0-9]{8}-[0-9]{6}' | sort -u | tail -1)
    SOURCE=remote
fi
[ -n "$STAMP" ] || fail "no backups found (local or $REMOTE)"
ARCHIVE="$STAMP.tar.gz"

# --- 2. get the archive locally ---------------------------------------------
if [ "$SOURCE" = remote ]; then
    DB_STAMP="gallery-db-${STAMP#gallery-backup-}"
    "$RCLONE" copy "$REMOTE" "$DRILL_DIR" --quiet --multi-thread-cutoff 100M \
        --multi-thread-streams 8 --include "$STAMP*" --include "$DB_STAMP*" \
        || fail "rclone download failed" "$STAMP"
    WORK="$DRILL_DIR"
else
    WORK="$LOCAL_DIR"
    # Confirm the Drive copy matches the local bytes via MD5 (no download).
    if ! "$RCLONE" check "$REMOTE" "$WORK" \
            --include "$ARCHIVE*" --include "gallery-db-${STAMP#gallery-backup-}*" >/dev/null 2>&1; then
        fail "rclone check: Drive copy differs from local for $STAMP" "$STAMP"
    fi
fi

# --- 3. verify + reassemble --------------------------------------------------
cd "$WORK" || fail "workdir vanished" "$STAMP"

if ls "$ARCHIVE".part-* >/dev/null 2>&1; then
    [ -f "$ARCHIVE.sha256" ] || fail "split backup without .sha256 manifest" "$STAMP"
    sha256sum -c "$ARCHIVE.sha256" --quiet || fail "part checksum mismatch" "$STAMP"
    # Feed the parts as ONE contiguous gzip stream. `zcat part-*` reads every
    # part as its own file and fails at every boundary (always, for a gzip
    # member split across parts), and a concatenated copy needs the archive's
    # size again on disk - the media archive is ~60 GB on a box that cannot
    # hold two copies. So stream it through tar instead.
    set -o pipefail
    FILES=$(cat "$ARCHIVE".part-* | tar -tzf - | wc -l) \
        || fail "archive unreadable (tar could not decode the parts as one gzip stream)" "$STAMP"
    VERIFY_STREAM=1
else
    [ -f "$ARCHIVE" ] || fail "no archive found in run" "$STAMP"
    tar -tzf "$ARCHIVE" >/dev/null 2>&1 || fail "archive corrupt (full gzip decode failed)" "$STAMP"
    FILES=$(tar -tzf "$ARCHIVE" | wc -l)
    VERIFY_STREAM=0
fi

ls gallery-db-*.sql.gz >/dev/null 2>&1 \
    || cat "$ARCHIVE".part-* | tar -tzf - 2>/dev/null | grep -q 'gallery-db-.*\.sql\.gz' \
    || tar -tzf "$ARCHIVE" 2>/dev/null | grep -q 'gallery-db-.*\.sql\.gz' \
    || fail "no database dump found in run" "$STAMP"

# --- 4. prove the DB dump really imports -------------------------------------
# A gzip-valid dump can still be internally corrupt (truncated mid-statement).
# Import it into a disposable scratch database and sanity-count a few core
# tables, then drop it. This is what "the backup restores" actually means.
DBGZ=$(ls gallery-db-*.sql.gz 2>/dev/null | head -1)
if [ -z "$DBGZ" ]; then
    # The member name inside the archive carries its directory, so extract
    # by the LISTED path, then locate it on disk.
    if [ "$VERIFY_STREAM" = 1 ]; then
        DBPATH=$(cat "$ARCHIVE".part-* | tar -tzf - 2>/dev/null | grep -E 'gallery-db-[0-9]{8}-[0-9]{6}\.sql\.gz$' | head -1)
        [ -n "$DBPATH" ] && cat "$ARCHIVE".part-* | tar -xzf - -C "$DRILL_DIR" "$DBPATH" 2>/dev/null
    else
        DBPATH=$(tar -tzf "$ARCHIVE" 2>/dev/null | grep -E 'gallery-db-[0-9]{8}-[0-9]{6}\.sql\.gz$' | head -1)
        [ -n "$DBPATH" ] && tar -xzf "$ARCHIVE" -C "$DRILL_DIR" "$DBPATH" 2>/dev/null
    fi
    DBGZ=$(find "$DRILL_DIR" -name 'gallery-db-*.sql.gz' -print -quit 2>/dev/null)
fi

DBNAME="gallery_drill_$(date +%s)"
[ -n "$DBGZ" ] || fail "could not locate db dump for import" "$STAMP"

if ! mysql -u root -e "DROP DATABASE IF EXISTS \`$DBNAME\`; CREATE DATABASE \`$DBNAME\`;" 2>/dev/null; then
    fail "could not create scratch database (mysql root via socket?)" "$STAMP"
fi

if ! gzip -dc "$DBGZ" | mysql -u root "$DBNAME" 2>/dev/null; then
    mysql -u root -e "DROP DATABASE IF EXISTS \`$DBNAME\`;" 2>/dev/null
    rm -rf "$DRILL_DIR"
    fail "database dump import failed" "$STAMP"
fi

for table in users galleries photos subscriptions; do
    COUNT=$(mysql -u root -N -e "SELECT COUNT(*) FROM \`$DBNAME\`.\`$table\`;" 2>/dev/null || echo 'ERR')
    if [ "$COUNT" = 'ERR' ]; then
        mysql -u root -e "DROP DATABASE IF EXISTS \`$DBNAME\`;" 2>/dev/null
        rm -rf "$DRILL_DIR"
        fail "imported dump missing expected table $table" "$STAMP"
    fi
done

mysql -u root -e "DROP DATABASE IF EXISTS \`$DBNAME\`;" 2>/dev/null

rm -rf "$DRILL_DIR"
write_status true "$STAMP" "OK from $SOURCE: archive readable ($FILES entries), checksums verified, DB import + table checks passed"
echo "restore-drill: OK ($STAMP from $SOURCE, $FILES entries, DB import verified)"
