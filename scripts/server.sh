#!/usr/bin/env bash
# Runs ON THE SERVER, called by scripts/deploy.sh over SSH (docs/DEPLOY.md).
#
#   server.sh activate <release>   make an uploaded release the live one
#   server.sh rollback             switch back to the release before the current one
#
# Works in ERN_ROOT (default: the current folder), the ern-next folder on the server:
#   releases/<name>/   one folder per upload
#   shared/.env        the settings, made by Tobi (HUMAN_TODO R0-09)
#   shared/storage/    logs, sessions, uploads and backups, kept across uploads
#   current            link to the release the subdomain shows (current/public)
#
# Settings from the environment:
#   PHP_BIN     the command-line PHP of version 8.3 or newer (default: php)
#   ERN_TARGET  staging or live; live runs ern:check-launch first,
#              before anything on the site changes (R1-05, R1-26)
#   KEEP        how many releases to keep (default: 5)
#
# It never prints the contents of .env.
set -Eeuo pipefail

ROOT="${ERN_ROOT:-$(pwd)}"
PHP_BIN="${PHP_BIN:-php}"
TARGET="${ERN_TARGET:-staging}"
KEEP="${KEEP:-5}"

# When the connection to GitHub is gone, nobody reads this any more. That must not stop a good upload half way.
say() { printf '%s\n' "$*" 2> /dev/null || true; }
stop() { printf 'STOPPED: %s\n' "$*" >&2; exit 1; }

# The name of a backup file (App\Console\Commands\BackupDatabase::FILE_PATTERN).
BACKUP_NAME='db-[0-9]{4}-[0-9]{2}-[0-9]{2}-[0-9]{6}\.sql\.gz'
# How far an upload has come after "down", for the message if it stops: backup, empty, changing, changed. And the backup's name.
STAGE=""
SAVED=""

artisan() { (cd "$ROOT/releases/$RELEASE" && "$PHP_BIN" artisan "$@"); }

check_php_version() {
    "$PHP_BIN" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' \
        || stop "PHP_BIN ($PHP_BIN) is not PHP 8.3 or newer. Set the PHP_BIN variable on GitHub (docs/DEPLOY.md)."
}

check_php() {
    check_php_version
    # One call for the extensions: 1 means no intl, 3 means no fileinfo (the slides of the teaching units are checked
    # by their content, R3-05), 4 means no zip (the teaching package is built with ZipArchive, R3-09), 5 means no gd
    # (profile photos and news images are made again with GD, R8-17), 6 means no exif (phone photos are turned upright
    # from their orientation mark, R8-17), 7 means no simplexml (press feeds are read with SimpleXML, R6-03), 8 means no curl
    # (a press feed request is pinned to the checked address with curl's resolve list, R6-03), 9 means no sodium (the
    # encrypted backup copy), 10 means no zlib (the backups are packed), 11 means no pdo_mysql (the database).
    local extensions=0
    "$PHP_BIN" -r 'exit(extension_loaded("intl") ? (extension_loaded("fileinfo") ? (extension_loaded("zip") ? (extension_loaded("gd") ? (extension_loaded("exif") ? (extension_loaded("simplexml") ? (extension_loaded("curl") ? (extension_loaded("sodium") ? (extension_loaded("zlib") ? (extension_loaded("pdo_mysql") ? 0 : 11) : 10) : 9) : 8) : 7) : 6) : 5) : 4) : 3) : 1);' || extensions=$?
    [ "$extensions" -ne 1 ] \
        || stop "PHP_BIN ($PHP_BIN) has no intl extension. Switch it on in the customer area (PHP settings) and upload again."
    [ "$extensions" -ne 3 ] \
        || stop "PHP_BIN ($PHP_BIN) has no fileinfo extension. Switch it on in the customer area (PHP settings) and upload again."
    [ "$extensions" -ne 4 ] \
        || stop "PHP_BIN ($PHP_BIN) has no zip extension. Switch it on in the customer area (PHP settings) and upload again."
    [ "$extensions" -ne 5 ] \
        || stop "PHP_BIN ($PHP_BIN) has no gd extension. Switch it on in the customer area (PHP settings) and upload again."
    [ "$extensions" -ne 6 ] \
        || stop "PHP_BIN ($PHP_BIN) has no exif extension. Switch it on in the customer area (PHP settings) and upload again."
    [ "$extensions" -ne 7 ] \
        || stop "PHP_BIN ($PHP_BIN) has no simplexml extension. Switch it on in the customer area (PHP settings) and upload again."
    [ "$extensions" -ne 8 ] \
        || stop "PHP_BIN ($PHP_BIN) has no curl extension. Switch it on in the customer area (PHP settings) and upload again."
    [ "$extensions" -ne 9 ] \
        || stop "PHP_BIN ($PHP_BIN) has no sodium extension. Switch it on in the customer area (PHP settings) and upload again."
    [ "$extensions" -ne 10 ] \
        || stop "PHP_BIN ($PHP_BIN) has no zlib extension. Switch it on in the customer area (PHP settings) and upload again."
    [ "$extensions" -ne 11 ] \
        || stop "PHP_BIN ($PHP_BIN) has no pdo_mysql extension. Switch it on in the customer area (PHP settings) and upload again."
    [ "$extensions" -eq 0 ] \
        || stop "PHP_BIN ($PHP_BIN) could not check its extensions (exit code $extensions)."
}

prepare_shared() {
    mkdir -p "$ROOT"/shared/storage/app/private "$ROOT"/shared/storage/app/backups \
        "$ROOT"/shared/storage/framework/cache "$ROOT"/shared/storage/framework/sessions \
        "$ROOT"/shared/storage/framework/views "$ROOT"/shared/storage/logs "$ROOT"/shared/storage/app/erasures
    # The list of ended memberships (R1-32) is for the owner only.
    chmod 700 "$ROOT/shared/storage/app/erasures"
    # The settings and the stored files are never served, also not through the main domain.
    if [ ! -f "$ROOT/shared/.htaccess" ]; then
        printf 'Require all denied\n' > "$ROOT/shared/.htaccess"
    fi
    check_target
    [ -f "$ROOT/shared/.env" ] || stop "Create ern-next/shared/.env first (docs/HUMAN_TODO.md, R0-09 step 8)."
    grep -q '^APP_KEY=' "$ROOT/shared/.env" || stop "The line APP_KEY= is missing in shared/.env. Copy it from .env.staging.example."
    # Without APP_ENV the platform would count as the live site (R1-25: member imports run on live only).
    grep -qE '^APP_ENV=[a-z]+[[:space:]]*$' "$ROOT/shared/.env" || stop "The line APP_ENV= is missing or empty in shared/.env. Use APP_ENV=staging on staging and APP_ENV=production on live, without quotes."
}

# A wrong folder in the settings on GitHub must not let a staging run change the live site (R1-86).
check_target() {
    if [ "$TARGET" != live ] && grep -qE '^APP_ENV=production[[:space:]]*$' "$ROOT/shared/.env" 2> /dev/null; then
        stop "This run is for $TARGET, but the folder on the server belongs to the live site. Nothing was changed. Correct DEPLOY_PATH in the settings of $TARGET on GitHub."
    fi
}

link_shared() {
    local dir="$ROOT/releases/$RELEASE"
    ln -sfn ../../shared/.env "$dir/.env"
    if [ -e "$dir/storage" ] && [ ! -L "$dir/storage" ]; then
        rm -r "$dir/storage"   # the empty storage folder that came with the upload
    fi
    ln -sfn ../../shared/storage "$dir/storage"
}

# The framework prints the broken value itself when a line of the settings file cannot be read, and the log of an upload is public
# (R1-76). So the file is read once with its output caught, before any other command of the new release.
UNREADABLE_SETTINGS="The settings file shared/.env cannot be read, so nothing was changed. Usually a value with a space is not in quotation marks, a quotation mark is missing at the end, or a value holds a backslash. Correct it (docs/DEPLOY.md, \"cannot be read\") and start again."
is_unreadable() { case "$1" in *"environment file is invalid"*) return 0 ;; esac; return 1; }

check_settings() {
    local out
    out="$(artisan env 2>&1)" || true
    if is_unreadable "$out"; then stop "$UNREADABLE_SETTINGS"; fi
}

make_key_if_empty() {
    if grep -q '^APP_KEY=[[:space:]]*$' "$ROOT/shared/.env"; then
        artisan key:generate --force > /dev/null
        say "Created the application key in shared/.env."
    fi
}

# The key of the list of ended memberships (R1-32). Made only when it is empty and no list exists yet.
# Never overwritten, never printed: it goes into the file through an environment variable.
make_erasure_key_if_empty() {
    local env="$ROOT/shared/.env" list="$ROOT/shared/storage/app/erasures/ended-memberships.txt" key
    # Set means: a value with at least one letter or digit, with or without quotes.
    if grep -qE "^ERN_ERASURE_KEY=[\"']?[A-Za-z0-9]" "$env"; then
        # The platform treats a key shorter than 32 characters as missing. Say so here, before anything changes.
        key="$(grep -E '^ERN_ERASURE_KEY=' "$env" | tail -n 1 | cut -d= -f2- | tr -d "\"' \r" || true)"
        [ "${#key}" -ge 32 ] || stop "ERN_ERASURE_KEY in shared/.env is shorter than 32 characters. Put back the key from the key holders' copy first. Nothing was changed."
        return
    fi
    [ -s "$list" ] && stop "ERN_ERASURE_KEY is empty in shared/.env, but the list of ended memberships exists. Put back ERN_ERASURE_KEY from the key holders' copy first. Nothing was changed."
    key="$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"
    [ "${#key}" -eq 64 ] || stop "The erasure key could not be made. Nothing was changed. Tell Claude."
    if grep -q '^ERN_ERASURE_KEY=' "$env"; then
        (umask 077; K="$key" awk '/^ERN_ERASURE_KEY=/{print "ERN_ERASURE_KEY=" ENVIRON["K"]; next} {print}' "$env" > "$env.new")
        # cat into the file keeps its permissions
        cat "$env.new" > "$env" && rm -f "$env.new"
    else
        printf '\nERN_ERASURE_KEY=%s\n' "$key" >> "$env"
    fi
    say "Created the erasure key in shared/.env. Copy it to the key holders (docs/DEPLOY.md, Backups)."
}

# A restore that has begun and not finished leaves this file (R1-62, App\Backup\UnfinishedRestore). While it is there the
# database is half filled, and nothing here may end the maintenance page.
restore_unfinished() { [ -f "$ROOT/shared/storage/app/restore-unfinished.txt" ]; }

# One at a time: an upload, going back and a restore hold the same lock for their whole run (R1-62, ern:restore-backup). A lost connection
# to GitHub does not always end a run on the server, so GitHub's own order is not enough. The lock hangs on file descriptor 9: it ends with
# this script and everything it started, also when they are killed. PHP sets it, because not every server has the program "flock".
take_the_lock() {
    mkdir -p "$ROOT/shared/storage/app"
    exec 9>> "$ROOT/shared/storage/app/restore.lock"
    local code=0
    LOCK_FILE="$ROOT/shared/storage/app/restore.lock" "$PHP_BIN" -r '
        $mine = @fopen("php://fd/9", "a");
        if (! $mine) { exit(5); }
        if (! flock($mine, LOCK_EX | LOCK_NB, $busy)) { exit($busy ? 3 : 5); }
        $other = @fopen(getenv("LOCK_FILE"), "a");
        exit($other && ! flock($other, LOCK_EX | LOCK_NB) ? 0 : 4);
    ' || code=$?
    [ "$code" -ne 3 ] || stop "Another upload or restore is still running on the server. Wait ten minutes, then look at the site. Nothing was changed."
    [ "$code" -eq 0 ] || stop "This server does not keep the lock that protects the database (code $code). Nothing was changed. Tell Claude."
}

# What Tobi types into "Restore a backup". Only a real backup name is ever printed from the file.
name_the_way_back() {
    local first; first="$(head -n 1 "$ROOT/shared/storage/app/restore-unfinished.txt" 2> /dev/null | grep -oE "^$BACKUP_NAME\$" || true)"
    if [ -n "$first" ]; then
        printf 'Start "Restore a backup" and type %s, not "latest".' "$first"
    else
        printf 'Start "Restore a backup" and type the name of the safety copy that the first red restore named, not "latest". If its name begins with "unsure-", do not type it: tell Claude.'
    fi
}

# Every upload saves the database before it changes it (R1-62). Sets SAVED to the file's name. The answer of the command is
# never printed: this output is public, and a database error can name the server and the user.
save_database() {
    local answer
    answer="$(artisan ern:backup-database --no-prune --skip-empty 2>&1)" || return 1
    SAVED="$(printf '%s\n' "$answer" | grep -oE "Saved $BACKUP_NAME" | head -n 1 | cut -d' ' -f2 || true)"
    if [ -n "$SAVED" ]; then
        say "Saved the database first: $SAVED."
        return 0
    fi
    # Without a file only the very first upload may go on: a database that lost its tables, or a wrong name of it, may not.
    if printf '%s\n' "$answer" | grep -qF 'The database has no tables yet. Nothing to save.'; then
        if [ ! -f "$ROOT/shared/.content-seeded" ]; then return 0; fi
        STAGE=empty
    fi
    return 1
}

switch_current() {
    local cur="$ROOT/current"
    if [ -e "$cur" ] && [ ! -L "$cur" ]; then
        # The customer area may have created current/public as empty folders. Anything else stays.
        if [ -n "$(find "$cur" -type f -print -quit)" ]; then
            stop "ern-next/current is a real folder with files in it. Nothing was switched. Ask Claude before anything is deleted."
        fi
        find "$cur" -depth -type d -empty -delete
    fi
    [ -e "$cur" ] && [ ! -L "$cur" ] && stop "ern-next/current is a folder that could not be emptied. Nothing was switched. Tell Claude."
    ln -sfn "releases/$1" "$ROOT/current.new"
    # mv -T swaps the link in one step (GNU). Elsewhere fall back to replacing the link directly.
    mv -T "$ROOT/current.new" "$cur" 2> /dev/null || { rm -f "$ROOT/current.new"; ln -sfn "releases/$1" "$cur"; }
    [ "$(readlink "$cur")" = "releases/$1" ] || stop "The switch to the new version did not take effect. Tell Claude."
}

current_release() { [ -L "$ROOT/current" ] && basename "$(readlink "$ROOT/current")" || true; }

# Releases that really went live carry the marker .activated; only those are kept and can be gone back to.
activated_releases() {
    local dir
    for dir in "$ROOT"/releases/*/; do
        if [ -f "$dir.activated" ]; then basename "$dir"; fi
    done | sort
}

prune() {
    local keep_current; keep_current="$(current_release)"
    activated_releases | sort -r | tail -n +"$((KEEP + 1))" | while read -r old; do
        if [ -n "$old" ] && [ "$old" != "$keep_current" ]; then rm -r "$ROOT/releases/$old"; fi
    done
    # Uploads that stopped before going live (for example at the launch check) are left over. A newer folder may be one that is
    # being uploaded right now: it stays.
    local dir
    for dir in "$ROOT"/releases/*/; do
        if [ -d "$dir" ] && [ ! -f "$dir.activated" ] && [[ "$(basename "$dir")" < "$keep_current" ]]; then rm -r "$dir"; fi
    done
}

# If an upload stops after "down" (an error, a stop, a lost connection), bring the site back up
# on the release it had, and remove the half-prepared new one.
on_failed_activation() {
    # The compiled templates are shared. If the previous release stays live, remove the new
    # release's ones before the site comes back, so the previous release compiles its own.
    if [ "$(current_release)" != "$RELEASE" ]; then
        rm -f "$ROOT"/shared/storage/framework/views/*.php
    fi
    # Over a half-filled database the site stays closed, whatever failed here (R1-62).
    if restore_unfinished; then
        if [ "$(current_release)" != "$RELEASE" ] && [ -d "$ROOT/releases/$RELEASE" ]; then rm -rf "${ROOT:?}/releases/$RELEASE"; fi
        printf 'STOPPED: the upload failed. The site stays on the maintenance page, because a restore has not finished. %s\n' "$(name_the_way_back)" >&2
        return
    fi
    # Leave the maintenance page. If the new release cannot even start PHP, remove the
    # maintenance marker by hand (the file driver of .env.staging.example), so the site never
    # stays on "back in a minute" while the message says it is back.
    if ! artisan up > /dev/null 2>&1; then
        rm -f "$ROOT/shared/storage/framework/down" "$ROOT/shared/storage/framework/maintenance.php"
    fi
    if [ "$(current_release)" = "$RELEASE" ]; then
        printf 'STOPPED: The new version is live, but the last step failed. Look at the site and tell Claude.\n' >&2
        return
    fi
    if [ -d "$ROOT/releases/$RELEASE" ]; then rm -rf "${ROOT:?}/releases/$RELEASE"; fi
    case "$STAGE" in
        backup) printf 'STOPPED: the upload failed: the database could not be saved first. Nothing in the database was changed. The site is back on the previous version. Tell Claude.\n' >&2 ;;
        empty) printf 'STOPPED: the upload failed: the database has no tables, although an earlier upload filled it. Nothing was changed. Check DB_DATABASE in shared/.env and tell Claude.\n' >&2 ;;
        changing)
            printf 'STOPPED: the upload failed while it changed the database. The site is back on the previous version, but a part of the change may have stayed. Do not upload again yet.\n' >&2
            if [ -n "$SAVED" ]; then
                printf 'Start "Restore a backup" now and type %s, not "latest". Then tell Claude.\n' "$SAVED" >&2
            else
                printf 'There is no backup from before the change, because this was the first upload. Tell Claude.\n' >&2
            fi ;;
        *)
            printf 'STOPPED: the upload failed. The site is back on the previous version. Database updates that the new version had already made stay.\n' >&2
            if [ -n "$SAVED" ]; then printf 'The database from before this upload is saved as %s.\n' "$SAVED" >&2; fi ;;
    esac
}

# A restore has not finished: the new version is put in place, so that a repair of the restore can be uploaded, but the half-filled
# database is not touched and the site stays closed (R1-62). Ends the run in red: Tobi has to restore next.
activate_behind_the_maintenance_page() {
    artisan view:cache > /dev/null
    switch_current "$RELEASE"
    touch "$ROOT/releases/$RELEASE/.activated"
    trap - EXIT HUP INT TERM
    prune || say "Note: old releases could not all be removed."
    stop "The new version is in place, but the site stays on the maintenance page, because a restore has not finished. The database was not changed. $(name_the_way_back)"
}

# "Re-run jobs" on GitHub can send a package that was built before the one on the site (R1-92). It would put old code over a newer
# database, and going back, which goes by the names, would then skip the last good version. So an upload only ever goes forward.
refuse_older_package() {
    local now; now="$(current_release)"
    if [[ "$now" =~ ^[0-9]{8}-[0-9]{6}- && ! "$RELEASE" > "$now" ]]; then
        stop "This package is not newer than the version on the site. Nothing was changed. Do not use \"Re-run jobs\": start a new upload with \"Run workflow\". To leave the version on the site, use \"Go back to the previous version\"."
    fi
}

activate() {
    RELEASE="$1"
    [ -d "$ROOT/releases/$RELEASE" ] || stop "The release $RELEASE was not uploaded."
    check_php
    take_the_lock
    check_target
    refuse_older_package
    prepare_shared
    link_shared
    check_settings
    make_key_if_empty
    make_erasure_key_if_empty

    if [ "$TARGET" = live ]; then
        # Keep this before config:cache: until then the command reads the live shared/.env fresh.
        # It also runs before "down" and "migrate", so a refusal leaves the site untouched.
        artisan ern:check-launch --shared="$ROOT/shared" || stop "The launch check failed. The site was not changed."
    fi

    # Config and routes are cached inside the new release only, so they are built before the site
    # goes down: if one fails, nothing on the site or in the database has changed yet. The compiled
    # templates live in shared storage, which the live release uses too: they come after "down".
    # The output is caught: an error can show a part of the settings, and this log is public (R1-83).
    artisan config:cache > /dev/null 2>&1 || stop "The settings could not be prepared for the new version. The site was not changed. Tell Claude."
    artisan route:cache > /dev/null 2>&1 || stop "The addresses could not be prepared for the new version. The site was not changed. Tell Claude."

    trap on_failed_activation EXIT
    trap 'exit 1' HUP INT TERM
    trap '' PIPE   # a lost connection to GitHub must not end the script before the site is back up
    artisan down --retry=60 > /dev/null
    if restore_unfinished; then activate_behind_the_maintenance_page; fi
    STAGE=backup
    save_database || exit 1
    STAGE=changing
    # A database error can hold the server's name and a member's data, and this output is public. The platform writes it to its own log.
    local changes
    if ! changes="$(artisan migrate --force 2>&1)"; then
        say "The change of the database failed. The error is in the newest log file on the server (shared/storage/logs)."
        exit 1
    fi
    STAGE=changed
    say "$changes"
    if [ ! -f "$ROOT/shared/.content-seeded" ]; then
        # Its errors are hidden for the same reason as those of the change above.
        if ! artisan db:seed --class=ContentSeeder --force > /dev/null 2>&1; then
            say "Loading the site content failed. The error is in the newest log file on the server (shared/storage/logs)."
            exit 1
        fi
        touch "$ROOT/shared/.content-seeded"
        say "Loaded the site content (first upload only)."
    fi
    artisan view:cache > /dev/null
    switch_current "$RELEASE"
    touch "$ROOT/releases/$RELEASE/.activated"
    artisan up > /dev/null
    trap - EXIT HUP INT TERM
    prune || say "Note: old releases could not all be removed. The new version is live."
    say "Release $RELEASE is live on $TARGET."
}

on_failed_rollback() {
    artisan up > /dev/null 2>&1 || rm -f "$ROOT/shared/storage/framework/down" "$ROOT/shared/storage/framework/maintenance.php"
    if [ "$(current_release)" = "$RELEASE" ]; then
        printf 'STOPPED: The previous version is in place, but the last step failed. Look at the site and tell Claude.\n' >&2
    else
        printf 'STOPPED: Going back failed. The site is still on the version you wanted to leave. Tell Claude.\n' >&2
    fi
}

rollback() {
    # Only the version: a missing extension is no reason to refuse going back. Without this, the lock would be blamed for a wrong PHP_BIN.
    check_php_version
    # Before anything on the site changes: going back ends the maintenance page.
    take_the_lock
    check_target
    if restore_unfinished; then
        stop "A restore has not finished. Going back would open the site over a half-filled database. Nothing was switched. $(name_the_way_back)"
    fi
    local now; now="$(current_release)"
    [ -n "$now" ] || stop "There is no current release."
    # In bash alone: going back must not need a program that no upload has used before (R1-95).
    local previous; previous="$(activated_releases | while read -r old; do if [[ "$old" < "$now" ]]; then echo "$old"; fi; done | tail -n 1)"
    [ -n "$previous" ] || stop "No earlier release to go back to."
    RELEASE="$previous"
    # Its settings are cached, so only this command reads shared/.env again. See check_settings.
    local out
    if ! out="$(artisan config:cache 2>&1)"; then
        if is_unreadable "$out"; then stop "$UNREADABLE_SETTINGS"; fi
        # The error itself stays out of this public log: it can show a part of the settings (R1-84).
        stop "The settings could not be prepared for the previous version. Nothing was switched. Tell Claude."
    fi
    artisan route:cache > /dev/null 2>&1 || stop "The addresses could not be prepared for the previous version. Nothing was switched. Tell Claude."
    # The compiled templates are shared, so the switch happens behind the maintenance page, and the
    # site comes back up in any case.
    trap on_failed_rollback EXIT
    # With "|| exit", because otherwise the output is still hidden when the message above is written.
    artisan down --retry=60 > /dev/null 2>&1 || exit 1
    switch_current "$previous"
    # The release left behind is no longer one to go back to: otherwise going back after the
    # next upload could land on it again.
    rm -f "$ROOT/releases/$now/.activated"
    artisan view:cache > /dev/null 2>&1 || exit 1
    artisan up > /dev/null 2>&1 || exit 1
    trap - EXIT
    say "Back on release $previous. Database changes of the newer release are not undone (docs/DEPLOY.md)."
}

case "${1:-}" in
    activate) [ -n "${2:-}" ] || stop "Name the release."; activate "$2" ;;
    rollback) rollback ;;
    *) stop "Use: server.sh activate <release> | rollback" ;;
esac
