#!/usr/bin/env bash
#
# Deploys CollabSpace on the server. Run ON THE SERVER as azureuser (not root):
#
#     bash /var/www/collabspace/deploy/deploy.sh             # the latest commit on main
#     bash /var/www/collabspace/deploy/deploy.sh <commit>    # one particular commit, for example to roll back
#
# Order: checks, maintenance mode on, code, PHP packages, CSS/JS build, folder permissions, backup, migrations,
# caches, PHP-FPM reload, maintenance mode off. It stops at the first error and then leaves the site in maintenance
# mode, so nobody uses a half-updated app.
#
# Never runs a seeder. Every run is logged to ~/collabspace-deploys.log (time, old commit, new commit).

set -Eeuo pipefail

APP_DIR="${APP_DIR:-/var/www/collabspace}"
BRANCH="${BRANCH:-main}"
PHP_FPM_SERVICE="${PHP_FPM_SERVICE:-php8.3-fpm}"
WEB_USER=www-data
BACKUP_CMD=/usr/local/sbin/collabspace-backup
DEPLOY_LOG="$HOME/collabspace-deploys.log"

step() { printf '\n==> %s\n' "$*"; }
die() { printf '\nERROR: %s\n' "$*" >&2; exit 1; }

on_error() {
    local line="$1"
    cat >&2 <<EOF

DEPLOY FAILED (deploy.sh line $line). The site is in maintenance mode if it got that far.
  - Read the error above, fix it, and run deploy.sh again; or
  - roll back to the previous commit:  bash $APP_DIR/deploy/deploy.sh ${BEFORE:-<previous-commit>}
  - only once the app works again:     cd $APP_DIR && php artisan up
EOF
}

main() {
    local ref="${1:-}"

    step "Checks"
    [ "$(id -u)" -ne 0 ] || die "Run as azureuser, not root (no sudo in front)."
    cd "$APP_DIR"
    [ -d .git ] || die "$APP_DIR is not a git clone."
    [ -f .env ] || die "$APP_DIR/.env is missing. Create it from deploy/env.production.example first."
    grep -q '^APP_KEY=base64:' .env || die "APP_KEY is empty. Run: php artisan key:generate (see the runbook, part D)."
    grep -q '^APP_ENV=production' .env || printf '    WARNING: APP_ENV is not "production" in .env.\n'
    grep -q '^APP_DEBUG=false' .env || printf '    WARNING: APP_DEBUG is not "false" in .env. Error pages would show internals.\n'
    if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
        git status --short --untracked-files=no
        die "Files tracked by git were changed on the server. Undo those edits (git checkout -- <file>) first."
    fi

    BEFORE=$(git rev-parse --short HEAD)

    step "Fetching from GitHub"
    git fetch --prune origin
    if [ -n "$ref" ]; then
        git rev-parse --verify --quiet "$ref^{commit}" >/dev/null || die "No such commit: $ref"
    fi

    trap 'on_error $LINENO' ERR

    if [ -f vendor/autoload.php ]; then
        step "Maintenance mode on"
        php artisan down --retry=60
    fi

    step "Code"
    if [ -n "$ref" ]; then
        git checkout --quiet --detach "$ref"
    else
        git checkout --quiet "$BRANCH"
        git merge --ff-only "origin/$BRANCH"
    fi
    local after
    after=$(git rev-parse --short HEAD)
    printf '    %s -> %s  %s\n' "$BEFORE" "$after" "$(git log -1 --format=%s)"

    step "PHP packages (no development tools)"
    composer install --no-dev --optimize-autoloader --no-interaction --no-progress --prefer-dist

    step "CSS and JS build"
    # Every npm package here is a build tool (a devDependency), so they must be installed: do not use --omit=dev.
    npm ci --no-audit --no-fund
    npm run build

    step "Folder permissions"
    mkdir -p storage/fonts storage/app/private
    # The web server (and the scheduler, also www-data) writes to storage/ and bootstrap/cache; so does this script.
    sudo setfacl -R -m "u:$WEB_USER:rwX,u:$USER:rwX" storage bootstrap/cache
    sudo setfacl -dR -m "u:$WEB_USER:rwX,u:$USER:rwX" storage bootstrap/cache
    chgrp "$WEB_USER" .env
    chmod 640 .env

    step "Backup before migrating"
    # -e, not -x: the script is root-only (mode 700), so -x is false for the user who deploys.
    if [ -e "$BACKUP_CMD" ]; then
        sudo "$BACKUP_CMD"
    else
        printf '    %s not installed; skipped. Run provision.sh to install it.\n' "$BACKUP_CMD"
    fi

    step "Database migrations"
    php artisan migrate --force

    step "Storage link"
    # Harmless: the app keeps every upload on the private disk, and nginx blocks /storage/ anyway.
    [ -L public/storage ] || php artisan storage:link

    step "Caches"
    php artisan view:clear
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
    php artisan event:cache

    step "Reload PHP-FPM"
    # A reload restarts the PHP workers gracefully (requests in progress finish) and empties OPcache.
    sudo systemctl reload "$PHP_FPM_SERVICE"

    step "Maintenance mode off"
    php artisan up

    trap - ERR
    printf '%s  %s -> %s  %s\n' "$(date '+%F %T')" "$BEFORE" "$after" "${ref:-$BRANCH}" >> "$DEPLOY_LOG"

    step "Done: $BEFORE -> $after"
    php artisan about --only=environment
    printf '\n    Roll back with: bash %s/deploy/deploy.sh %s\n' "$APP_DIR" "$BEFORE"
}

# All of main is read before it runs, and the script exits straight after, so the checkout above can safely replace
# this file while it is running.
main "$@"; exit $?
