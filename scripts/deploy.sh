#!/usr/bin/env bash
# Runs ON GITHUB, started by the workflows in .github/workflows (docs/DEPLOY.md).
#
#   deploy.sh [--dry-run] build <out-dir>                    (no secrets: builds the package, R1-40)
#   deploy.sh [--dry-run] upload <staging|live> <package-dir>   (sends the package built above)
#   deploy.sh [--dry-run] rollback <staging|live>
#   deploy.sh [--dry-run] create-admin <staging|live>   reads the e-mail address from stdin (R0-11, R1-57)
#   deploy.sh [--dry-run] reset-two-factor <staging|live>   reads the admin's e-mail address from stdin (R1-29)
#   deploy.sh [--dry-run] import-members live <trial|import|invite-25|invite-50|invite-100>   (R1-19)
#   deploy.sh [--dry-run] membership-kinds live <trial|import>   (R8-02)
#   deploy.sh [--dry-run] import-abstracts live <trial|import> <short-name>   (R4-08)
#   deploy.sh [--dry-run] import-publications <staging|live> <trial|import>   (R2-06)
#   deploy.sh [--dry-run] import-literature <staging|live> <people|works|abstracts|links> <trial|import>   (R9-11)
#   deploy.sh [--dry-run] load-abstracts <staging|live> <trial|first20|all>   (R2-27)
#   deploy.sh [--dry-run] example-data staging <trial|load|remove>   (R1-96)
#   deploy.sh [--dry-run] restore <staging|live> <latest|db-YYYY-MM-DD-HHMMSS.sql.gz>   (R0-12)
#
# --dry-run prints what would run instead of running it (except the server fingerprint check).
#
# Settings come from GitHub secrets and variables of the environment:
#   secrets   SSH_HOST, SSH_USER, SSH_PRIVATE_KEY, SSH_HOST_FINGERPRINT (SHA256:...), DEPLOY_PATH
#   variables SSH_PORT (22), PHP_BIN (php), SITE_URL (needed for upload and rollback), MAIN_DOMAIN_PROBE_URL (optional)
#
# Never prints a secret: no "set -x", and commands are shown with placeholders.
set -Eeuo pipefail

DRY=0
if [ "${1:-}" = "--dry-run" ]; then DRY=1; shift; fi
ACTION="${1:-}"
TARGET="${2:-}"

stop() { printf 'STOPPED: %s\n' "$*" >&2; exit 1; }

# What goes to the server. A list of what to include, so that .env, tests and docs never travel.
PACKAGE=(app bootstrap config database lang public resources routes scripts storage vendor artisan composer.json composer.lock VERSION .htaccess)

local_run() {
    if [ "$DRY" = 1 ]; then printf '+ %s\n' "$*"; else "$@"; fi
}

# Build the package (SEC-18). Runs in a job that has no secret, because Composer runs package code
# (its scripts boot every package), and that must never happen where the server key is.
# Handled before the settings and the key file below, which need the secrets.
build() {
    local out="${TARGET}"
    [ -z "${SSH_PRIVATE_KEY:-}" ] || stop "The package is built without the server key. Remove SSH_PRIVATE_KEY from this step (R1-40)."
    [ -n "$out" ] || stop "Name an empty folder for the package."
    if [ -e "$out" ] && { [ ! -d "$out" ] || [ -n "$(ls -A "$out")" ]; }; then stop "Name an empty folder for the package."; fi
    local sha="${GITHUB_SHA:-$(git rev-parse HEAD)}"
    local release; release="$(date -u +%Y%m%d-%H%M%S)-${sha:0:7}"

    local_run composer install --no-dev --optimize-autoloader --no-interaction --no-progress
    if [ "$DRY" = 1 ]; then
        printf '+ write VERSION %s\n' "$release"
        printf '+ tar czf %s/release.tar.gz %s\n' "$out" "${PACKAGE[*]}"
        printf '+ write %s/release %s\n' "$out" "$release"
        return
    fi
    mkdir -p "$out"
    printf '%s\n' "$release" > VERSION
    tar czf "$out/release.tar.gz" "${PACKAGE[@]}"
    printf '%s\n' "$release" > "$out/release"
    printf 'Package %s built.\n' "$release"
}

if [ "$ACTION" = build ]; then build; exit 0; fi

case "$TARGET" in staging|live) ;; *) stop "Name the target: staging or live." ;; esac

for name in SSH_HOST SSH_USER SSH_PRIVATE_KEY SSH_HOST_FINGERPRINT DEPLOY_PATH; do
    [ -n "${!name:-}" ] || stop "The secret $name is missing in the GitHub environment '$TARGET' (docs/DEPLOY.md)."
done
# Without the address of the site nobody would look whether the new version answers (R1-59).
case "$ACTION" in upload|rollback) [ -n "${SITE_URL:-}" ] || stop "SITE_URL is missing in the GitHub environment (docs/DEPLOY.md). Nothing was uploaded or switched." ;; esac
PORT="${SSH_PORT:-22}"
PHP_BIN="${PHP_BIN:-php}"

# The package of an upload is checked before the key file is written and before the server is
# contacted. The name goes into a command on the server, so only the exact form is accepted.
RELEASE=""
PACKAGE_DIR=""
check_package() {
    PACKAGE_DIR="${1:-}"
    [ -n "$PACKAGE_DIR" ] || stop "Name the folder with the built package."
    local sha="${GITHUB_SHA:-$(git rev-parse HEAD)}"
    [ -f "$PACKAGE_DIR/release" ] && RELEASE="$(head -n 1 "$PACKAGE_DIR/release")"
    [[ "$RELEASE" =~ ^[0-9]{8}-[0-9]{6}-[0-9a-f]{7}$ && "$RELEASE" == *"-${sha:0:7}" ]] \
        || stop "The package does not belong to this commit. Nothing was uploaded. Tell Claude."
    [ -s "$PACKAGE_DIR/release.tar.gz" ] || stop "The package from the build step is missing. Nothing was uploaded. Tell Claude."
}
if [ "$ACTION" = upload ]; then check_package "${3:-}"; fi

WORK="$(mktemp -d "${RUNNER_TEMP:-/tmp}/ern-deploy.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT
(umask 077; printf '%s\n' "$SSH_PRIVATE_KEY" > "$WORK/key")

# Trust the server only by the key whose fingerprint is stored as a secret. Each offered key is
# checked on its own and only the matching one is kept, so a second, foreign key cannot slip in.
# The stored value may carry spaces or a key type around it: only the SHA256:... part counts.
WANT_FP="$(printf '%s' "$SSH_HOST_FINGERPRINT" | grep -oE 'SHA256:[A-Za-z0-9+/=]+' | head -n 1 || true)"
[ -n "$WANT_FP" ] || stop "SSH_HOST_FINGERPRINT must contain the part that starts with SHA256: (docs/DEPLOY.md)."
timeout 60 ssh-keyscan -T 30 -p "$PORT" "$SSH_HOST" 2> /dev/null | grep -v '^#' > "$WORK/scanned" || true
if [ ! -s "$WORK/scanned" ]; then
    # Some servers do not answer ssh-keyscan. Then learn the offered keys from normal connections
    # into empty, throwaway files, one per key type. They log in with nothing (no key, no password,
    # a dummy user), and a key is trusted below only if its fingerprint matches.
    for alg in ssh-ed25519 ecdsa-sha2-nistp256 rsa-sha2-512; do
        timeout 60 ssh -F none -p "$PORT" -o BatchMode=yes -o ConnectTimeout=30 -o StrictHostKeyChecking=accept-new \
            -o "UserKnownHostsFile=$WORK/probe-$alg" -o GlobalKnownHostsFile=/dev/null -o HashKnownHosts=no \
            -o HostKeyAlgorithms="$alg" -o PreferredAuthentications=none -o PubkeyAuthentication=no \
            -o IdentitiesOnly=yes -o IdentityFile=/dev/null "ern-fingerprint-probe@$SSH_HOST" true > /dev/null 2>&1 || true
    done
    cat "$WORK"/probe-* > "$WORK/scanned" 2> /dev/null || true
fi
[ -s "$WORK/scanned" ] || stop "The server did not answer the fingerprint request. Check SSH_HOST (and SSH_PORT if it is not 22). Nothing was uploaded."
: > "$WORK/known_hosts"
: > "$WORK/offered"
while IFS= read -r line; do
    fp="$(printf '%s\n' "$line" | ssh-keygen -lf - -E sha256 2> /dev/null | awk '{print $2}' || true)"
    [ -n "$fp" ] && printf '%s\n' "$fp" >> "$WORK/offered"
    if [ -n "$fp" ] && [ "$fp" = "$WANT_FP" ]; then printf '%s\n' "$line" >> "$WORK/known_hosts"; fi
done < "$WORK/scanned"
if [ ! -s "$WORK/known_hosts" ]; then
    printf 'The server offered these fingerprints (they are not secret): %s\n' "$(tr '\n' ' ' < "$WORK/offered")" >&2
    stop "The server fingerprint does not match SSH_HOST_FINGERPRINT. Nothing was uploaded."
fi
[ "$DRY" = 1 ] && printf '+ trusted server keys: %s\n' "$(wc -l < "$WORK/known_hosts" | tr -d ' ')"

SSH_OPTS=(-p "$PORT" -i "$WORK/key" -o StrictHostKeyChecking=yes -o "UserKnownHostsFile=$WORK/known_hosts"
          -o IdentitiesOnly=yes -o BatchMode=yes -o ServerAliveInterval=30)
Q_PATH="$(printf '%q' "$DEPLOY_PATH")"
Q_PHP="$(printf '%q' "$PHP_BIN")"

# remote <command>: run a command on the server. Shown with placeholders in a dry run.
remote() {
    if [ "$DRY" = 1 ]; then
        printf '+ ssh <server> %s\n' "${1//"$Q_PATH"/<deploy-path>}"
    else
        ssh "${SSH_OPTS[@]}" "$SSH_USER@$SSH_HOST" "$1"
    fi
}

# Sends the package that "build" made. Neither Composer nor the work tree is touched here.
# The package was checked at the top of the script (check_package), before the key was written.
upload() {
    if [ "$DRY" = 1 ]; then
        printf '+ send release.tar.gz | ssh <server> mkdir and unpack releases/%s\n' "$RELEASE"
    else
        # mkdir without -p on the release folder: a package that was sent before is never unpacked
        # over a folder that may be the live one. Exit code 17 says "exists".
        local rc=0
        ssh "${SSH_OPTS[@]}" "$SSH_USER@$SSH_HOST" \
            "mkdir -p $Q_PATH/releases && { mkdir $Q_PATH/releases/$RELEASE || exit 17; } && tar xzf - -C $Q_PATH/releases/$RELEASE" \
            < "$PACKAGE_DIR/release.tar.gz" || rc=$?
        [ "$rc" != 17 ] || stop "This package was sent already. Start a new upload."
        [ "$rc" = 0 ] || stop "The package could not be sent (ssh answered $rc). Nothing was switched."
    fi

    remote "cd $Q_PATH && ERN_TARGET=$TARGET PHP_BIN=$Q_PHP bash releases/$RELEASE/scripts/server.sh activate $RELEASE"
    smoke_checks
}

rollback() {
    remote "cd $Q_PATH && ERN_TARGET=$TARGET PHP_BIN=$Q_PHP bash current/scripts/server.sh rollback"
    smoke_checks
}

# A wrong DEPLOY_PATH must not let a staging run change the live site (R1-86). An upload and going back check it in server.sh.
RIGHT_SITE=""
if [ "$TARGET" != live ]; then
    RIGHT_SITE="{ ! grep -qs ^APP_ENV=production .env || { echo STOPPED: this run is for staging, but the folder on the server belongs to the live site. Nothing was changed. Correct DEPLOY_PATH of staging on GitHub. >&2; exit 1; }; } && "
fi

# The first admin (R0-11), on staging or live (R1-57). The address travels on stdin, never as an argument, and is not
# printed. The command refuses when an admin exists. The workflow has asked for the word live and Tobi's approval for live.
create_admin() {
    local email=""
    IFS= read -r email || true
    [ -n "$email" ] || stop "No e-mail address was given."
    if [ "$DRY" = 1 ]; then
        printf '+ ssh <server> cd <deploy-path>/current && php artisan ern:create-admin  (address on stdin)\n'
    else
        printf '%s\n' "$email" | ssh "${SSH_OPTS[@]}" "$SSH_USER@$SSH_HOST" "cd $Q_PATH/current && $RIGHT_SITE$Q_PHP artisan ern:create-admin"
    fi
}

# Remove the two-factor sign-in of an admin who cannot sign in any more (R1-29). The address travels on
# stdin, never as an argument, and is not printed. The workflow has asked for the word live and Tobi's
# approval for the live site.
reset_two_factor() {
    local email=""
    IFS= read -r email || true
    [ -n "$email" ] || stop "No e-mail address was given."
    if [ "$DRY" = 1 ]; then
        printf '+ ssh <server> cd <deploy-path>/current && php artisan ern:reset-two-factor  (address on stdin)\n'
    else
        printf '%s\n' "$email" | ssh "${SSH_OPTS[@]}" "$SSH_USER@$SSH_HOST" "cd $Q_PATH/current && $RIGHT_SITE$Q_PHP artisan ern:reset-two-factor"
    fi
}

# The member import and the invitations (R1-19), on the live site only. The word is matched against a fixed
# list and becomes a fixed command: nothing typed by a person reaches the server. The commands refuse to run
# anywhere but live themselves, and print counts and row numbers only.
import_members() {
    [ "$TARGET" = live ] || stop "Member imports run on the live site only."
    local word="${3:-}" cmd
    case "$word" in
        trial) cmd="ern:import-members --dry-run" ;;
        import) cmd="ern:import-members" ;;
        invite-25|invite-50|invite-100) cmd="ern:invite-members --batch=${word#invite-}" ;;
        *) stop "Name the step: trial, import, invite-25, invite-50 or invite-100." ;;
    esac
    remote "cd $Q_PATH/current && $RIGHT_SITE$Q_PHP artisan $cmd --no-interaction"
}

# The kinds of membership from the board's file (R8-02), on the live site only. The word is matched against a
# fixed list and becomes a fixed command. The command refuses to run anywhere but live itself and prints counts
# and row numbers only.
membership_kinds() {
    [ "$TARGET" = live ] || stop "Kinds of membership are set on the live site only."
    local word="${3:-}" cmd
    case "$word" in
        trial) cmd="ern:import-membership-kinds --dry-run" ;;
        import) cmd="ern:import-membership-kinds" ;;
        *) stop "Name the step: trial or import." ;;
    esac
    remote "cd $Q_PATH/current && $RIGHT_SITE$Q_PHP artisan $cmd --no-interaction"
}

# The accepted abstracts of one conference from a file (R4-08), on the live site only. The word is matched against
# a fixed list. The short name is the only typed value: it must be small letters and digits, so it can neither
# end the command nor add one. The command refuses to run anywhere but live itself and prints counts and row
# numbers only.
import_abstracts() {
    [ "$TARGET" = live ] || stop "Abstracts are imported on the live site only."
    local word="${3:-}" conf="${4:-}" flag=""
    case "$word" in
        trial) flag=" --dry-run" ;;
        import) ;;
        *) stop "Name the step: trial or import." ;;
    esac
    [[ "$conf" =~ ^[a-z0-9]{2,20}$ ]] || stop "Type the conference's short name in small letters, like ernc27."
    remote "cd $Q_PATH/current && $RIGHT_SITE$Q_PHP artisan ern:import-abstracts $conf$flag --no-interaction"
}

# The entries of the earlier database from a file (R2-06), on staging and on live. The word is matched against a
# fixed list and becomes a fixed command: nothing typed by a person reaches the server. The command prints counts
# and row numbers only.
import_publications() {
    local word="${3:-}" cmd
    case "$word" in
        trial) cmd="ern:import-publications --dry-run" ;;
        import) cmd="ern:import-publications" ;;
        *) stop "Name the step: trial or import." ;;
    esac
    remote "cd $Q_PATH/current && $RIGHT_SITE$Q_PHP artisan $cmd --no-interaction"
}

# One part of the literature database from a file (R9-11). Part and step are matched against fixed lists: nothing typed
# by a person reaches the server. The memory is set here because public/.user.ini counts for the website only.
import_literature() {
    local part flag="" rc=0
    case "${3:-}" in
        people|works|abstracts|links) part="$3" ;;
        *) stop "Name the part: people, works, abstracts or links." ;;
    esac
    case "${4:-}" in
        trial) flag=" --dry-run" ;;
        import) ;;
        *) stop "Name the step: trial or import." ;;
    esac
    remote "cd $Q_PATH/current && $RIGHT_SITE$Q_PHP -d memory_limit=256M artisan ern:import-literature $part$flag --no-interaction" || rc=$?
    # 1 is a refusal, and the command has said why. Everything else ends without a word of its own.
    [ "$rc" -le 1 ] || stop "The run broke off (answer $rc). It is not certain whether anything was imported. Wait ten minutes, then start the trial run of the same part and compare with docs/DEPLOY.md."
    return "$rc"
}

# The abstracts of published entries with a DOI, loaded from Crossref and OpenAlex (R2-27), on staging and on live.
# The word is matched against a fixed list and becomes a fixed command: nothing typed by a person reaches the
# server. The command prints counts and entry numbers only.
load_abstracts() {
    local word="${3:-}" flag
    case "$word" in
        trial) flag=" --dry-run" ;;
        first20) flag=" --limit=20" ;;
        all) flag="" ;;
        *) stop "Name the step: trial, first20 or all." ;;
    esac
    remote "cd $Q_PATH/current && $RIGHT_SITE$Q_PHP artisan ern:load-abstracts$flag --no-interaction"
}

# The invented example data for testers (R1-96), on the staging site only. The word is matched against a fixed list and becomes a
# fixed command. The command refuses to run anywhere but on staging itself and prints fixed words and counts only.
example_data() {
    [ "$TARGET" = staging ] || stop "The example data is for the staging site only."
    local word="${3:-}"
    case "$word" in
        trial|load|remove) ;;
        *) stop "Name the step: trial, load or remove." ;;
    esac
    remote "cd $Q_PATH/current && $RIGHT_SITE$Q_PHP artisan ern:example-data $word --no-interaction"
}

# Put a backup back (R0-12). On live the workflow has already asked for the word live and for
# Tobi's approval, so the command gets --force there.
restore() {
    local file="${3:-latest}"
    [[ "$file" =~ ^(latest|db-[0-9]{4}-[0-9]{2}-[0-9]{2}-[0-9]{6}\.sql\.gz)$ ]] || stop "Name a backup like db-2027-01-31-030000.sql.gz, or latest."
    local force=""
    [ "$TARGET" = live ] && force=" --force"
    remote "cd $Q_PATH/current && $RIGHT_SITE$Q_PHP artisan ern:restore-backup $file --no-interaction$force"
}

# Staging must refuse without the directory password (401); live must simply answer (200).
# Through the main domain, nothing under ern-next may open (docs/DEPLOY.md, "Protection test").
# These checks run after the switch: when one fails, the new version is already live.
smoke_checks() {
    [ "$DRY" = 1 ] && { printf '+ check the site answers as expected and the main domain shows nothing private\n'; return; }
    local code expected
    expected=200; [ "$TARGET" = staging ] && expected=401
    code="$(curl -s -L --max-time 20 -o /dev/null -w '%{http_code}' "$SITE_URL" || true)"
    if [ "$code" != "$expected" ]; then
        [ "$TARGET" = staging ] && stop "The new version is live, but staging answered $code without the directory password instead of 401. Check the directory protection of ern-next and tell Claude."
        stop "The new version is live, but the site answered $code instead of 200. Look at the site now and go back if needed."
    fi
    if [ -n "${MAIN_DOMAIN_PROBE_URL:-}" ]; then
        local path
        # Redirects are followed: a redirect to an open page is not safe (SEC-17). Only 401, 403
        # and 404 pass. Anything else, also "no answer" (000), stops: a check that could not look is not a pass.
        for path in shared/.env shared/storage/logs/ shared/storage/app/backups/ current/.env current/composer.json releases/; do
            code="$(curl -s -L --max-redirs 5 --max-time 20 -o /dev/null -w '%{http_code}' "${MAIN_DOMAIN_PROBE_URL%/}/$path" || true)"
            case "$code" in
                401|403|404) ;;
                200) stop "The new version is live, but ern-next/$path can be opened through the main domain. Tell Claude at once." ;;
                *) stop "The new version is live, but the main-domain check of ern-next/$path got the answer $code instead of 401, 403 or 404. Look at the site now and tell Claude." ;;
            esac
        done
    fi
    printf 'Checks passed.\n'
}

case "$ACTION" in
    upload) upload "$@" ;;
    rollback) rollback ;;
    create-admin) create_admin ;;
    reset-two-factor) reset_two_factor ;;
    import-members) import_members "$@" ;;
    membership-kinds) membership_kinds "$@" ;;
    import-abstracts) import_abstracts "$@" ;;
    import-publications) import_publications "$@" ;;
    import-literature) import_literature "$@" ;;
    load-abstracts) load_abstracts "$@" ;;
    example-data) example_data "$@" ;;
    restore) restore "$@" ;;
    *) stop "Use: deploy.sh [--dry-run] build|upload|rollback|create-admin|reset-two-factor|import-members|membership-kinds|import-abstracts|import-publications|import-literature|load-abstracts|example-data|restore <staging|live>" ;;
esac
