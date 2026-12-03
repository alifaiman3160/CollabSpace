#!/usr/bin/env bash
#
# First-time setup of a fresh Ubuntu 24.04 server for CollabSpace. Safe to run again.
#
# Run ON THE SERVER, from the folder that holds this file and its siblings (deploy/):
#
#     sudo SERVER_NAME=52.175.50.12 bash ~/deploy/provision.sh
#
# SERVER_NAME is what nginx answers to: the public IP first, the domain later (see docs/DEPLOYMENT-AZURE.md).
#
# Optional settings, given the same way:
#     APP_USER=azureuser       the SSH user that owns the code and runs deploy.sh
#     RESET_DB_PASSWORD=1      give the existing database user a new random password (printed once)
#     FORCE_NGINX=1            overwrite an existing nginx site (this undoes certbot's HTTPS changes)
#     HARDEN_SSH=0             leave the SSH server settings alone
#
# What it never does: write a password to a file, touch the application database tables, run migrations or seeders.

set -Eeuo pipefail

APP_USER="${APP_USER:-azureuser}"
SERVER_NAME="${SERVER_NAME:-}"
RESET_DB_PASSWORD="${RESET_DB_PASSWORD:-0}"
FORCE_NGINX="${FORCE_NGINX:-0}"
HARDEN_SSH="${HARDEN_SSH:-1}"

APP_DIR=/var/www/collabspace
BACKUP_DIR=/var/backups/collabspace
PHP_VERSION=8.3
NODE_MAJOR=22
DB_NAME=collabspace
DB_USER=collabspace
TIMEZONE=Asia/Kuala_Lumpur
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

export DEBIAN_FRONTEND=noninteractive
APT_OPTS=(-y -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold)

step() { printf '\n==> %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }
die() { printf '\nERROR: %s\n' "$*" >&2; exit 1; }

# ---------------------------------------------------------------------------------------------------------------------
step "Checking the starting point"

[ "$(id -u)" -eq 0 ] || die "Run with sudo: sudo SERVER_NAME=<ip-or-domain> bash $0"
[ -n "$SERVER_NAME" ] || die "Set SERVER_NAME, for example: sudo SERVER_NAME=52.175.50.12 bash $0"
[[ "$SERVER_NAME" =~ ^[A-Za-z0-9.-]+$ ]] || die "SERVER_NAME may hold only letters, digits, dots and dashes."
id "$APP_USER" >/dev/null 2>&1 || die "User '$APP_USER' does not exist. Set APP_USER=<your ssh user>."

for f in nginx-collabspace.conf php-collabspace.ini collabspace.cron logrotate-collabspace backup.sh; do
    [ -f "$SCRIPT_DIR/$f" ] || die "Missing $SCRIPT_DIR/$f. Copy the whole deploy/ folder to the server."
    if grep -q $'\r' "$SCRIPT_DIR/$f"; then
        die "$f has Windows line endings. Fix with: sed -i 's/\r\$//' $SCRIPT_DIR/*"
    fi
done

# shellcheck disable=SC1091
. /etc/os-release
if [ "${ID:-}" != "ubuntu" ] || [ "${VERSION_ID:-}" != "24.04" ]; then
    note "WARNING: written for Ubuntu 24.04, this is ${PRETTY_NAME:-unknown}. Continuing."
fi

# ---------------------------------------------------------------------------------------------------------------------
step "Time zone: $TIMEZONE (cron times and log stamps; the app has its own APP_TIMEZONE)"
timedatectl set-timezone "$TIMEZONE"

# ---------------------------------------------------------------------------------------------------------------------
step "Updating the system"
apt-get update
apt-get "${APT_OPTS[@]}" upgrade

# ---------------------------------------------------------------------------------------------------------------------
step "Swap file (2 GB)"
if swapon --show=NAME --noheadings | grep -qx /swapfile; then
    note "Already active."
else
    if [ ! -f /swapfile ]; then
        fallocate -l 2G /swapfile
        chmod 600 /swapfile
        mkswap /swapfile
    fi
    swapon /swapfile
fi
grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
echo 'vm.swappiness=10' > /etc/sysctl.d/99-collabspace-swap.conf
sysctl -q -p /etc/sysctl.d/99-collabspace-swap.conf

# ---------------------------------------------------------------------------------------------------------------------
step "Installing nginx, PHP $PHP_VERSION, MySQL, certbot, ufw and tools"
apt-get "${APT_OPTS[@]}" install \
    nginx git unzip curl ca-certificates gnupg acl openssl \
    mysql-server \
    certbot python3-certbot-nginx \
    ufw unattended-upgrades \
    "php${PHP_VERSION}-fpm" "php${PHP_VERSION}-cli" "php${PHP_VERSION}-common" \
    "php${PHP_VERSION}-mysql" "php${PHP_VERSION}-mbstring" "php${PHP_VERSION}-xml" \
    "php${PHP_VERSION}-gd" "php${PHP_VERSION}-zip" "php${PHP_VERSION}-curl" \
    "php${PHP_VERSION}-intl" "php${PHP_VERSION}-bcmath" "php${PHP_VERSION}-opcache"

step "Checking PHP extensions"
missing=$(php -r '
    $need = ["ctype","curl","dom","fileinfo","filter","gd","hash","iconv","json","libxml","mbstring","openssl",
             "pcre","pdo","pdo_mysql","session","simplexml","tokenizer","xml","xmlreader","xmlwriter","zip","zlib","intl"];
    echo implode(" ", array_filter($need, fn ($e) => ! extension_loaded($e)));')
[ -z "$missing" ] || die "PHP extensions missing: $missing"
php -r 'exit(function_exists("opcache_get_status") || extension_loaded("Zend OPcache") ? 0 : 1);' \
    || note "OPcache is not loaded on the command line; that is normal. PHP-FPM loads it."
note "$(php -v | head -n 1)"

# ---------------------------------------------------------------------------------------------------------------------
step "Composer 2"
if command -v composer >/dev/null 2>&1; then
    note "Already installed: $(composer --version 2>/dev/null | head -n 1)"
else
    tmp=$(mktemp -d)
    expected=$(curl -fsSL https://composer.github.io/installer.sig)
    curl -fsSL https://getcomposer.org/installer -o "$tmp/composer-setup.php"
    actual=$(php -r "echo hash_file('sha384', '$tmp/composer-setup.php');")
    [ "$expected" = "$actual" ] || { rm -rf "$tmp"; die "Composer installer checksum mismatch. Nothing installed."; }
    php "$tmp/composer-setup.php" --quiet --2 --install-dir=/usr/local/bin --filename=composer
    rm -rf "$tmp"
    note "$(composer --version 2>/dev/null | head -n 1)"
fi

# ---------------------------------------------------------------------------------------------------------------------
step "Node.js $NODE_MAJOR LTS from NodeSource (only used to build the CSS and JS)"
current_major=$(node -v 2>/dev/null | sed -E 's/^v([0-9]+).*/\1/' || true)
if [ "$current_major" = "$NODE_MAJOR" ]; then
    note "Already installed: $(node -v)"
else
    tmp=$(mktemp)
    curl -fsSL "https://deb.nodesource.com/setup_${NODE_MAJOR}.x" -o "$tmp"
    bash "$tmp"
    rm -f "$tmp"
    apt-get "${APT_OPTS[@]}" install nodejs
fi
node -e 'const [a,b]=process.versions.node.split(".").map(Number); process.exit(a>22||(a===22&&b>=12)?0:1)' \
    || die "Node $(node -v) is too old: Vite needs 22.12 or newer."
note "Node $(node -v), npm $(npm -v)"

# ---------------------------------------------------------------------------------------------------------------------
step "Firewall: only SSH, HTTP and HTTPS"
ufw allow OpenSSH >/dev/null
ufw allow 80/tcp >/dev/null
ufw allow 443/tcp >/dev/null
ufw --force enable >/dev/null
ufw status | sed 's/^/    /'

# ---------------------------------------------------------------------------------------------------------------------
step "Automatic security updates"
cat > /etc/apt/apt.conf.d/20auto-upgrades <<'EOF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
EOF
systemctl enable --now unattended-upgrades >/dev/null

# ---------------------------------------------------------------------------------------------------------------------
step "SSH: keys only"
if [ "$HARDEN_SSH" = "1" ]; then
    keys="$(getent passwd "$APP_USER" | cut -d: -f6)/.ssh/authorized_keys"
    if [ -s "$keys" ]; then
        # 01- so it is read before the cloud image's own files: in sshd the first value given wins.
        cat > /etc/ssh/sshd_config.d/01-collabspace-hardening.conf <<'EOF'
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin no
EOF
        sshd -t || { rm -f /etc/ssh/sshd_config.d/01-collabspace-hardening.conf; die "sshd rejected the settings; removed them."; }
        systemctl reload-or-restart ssh
        note "Password and root logins are off. Your current session stays open."
    else
        note "SKIPPED: $keys is empty, so turning off passwords could lock you out."
    fi
else
    note "Skipped (HARDEN_SSH=0)."
fi

# ---------------------------------------------------------------------------------------------------------------------
step "MySQL: listen on this machine only"
mysql_conf=/etc/mysql/mysql.conf.d/zz-collabspace.cnf
new_conf=$(mktemp)
cat > "$new_conf" <<'EOF'
[mysqld]
bind-address = 127.0.0.1
mysqlx-bind-address = 127.0.0.1
EOF
if ! cmp -s "$new_conf" "$mysql_conf"; then
    install -m 644 "$new_conf" "$mysql_conf"
    systemctl restart mysql
fi
rm -f "$new_conf"
systemctl enable --now mysql >/dev/null

step "MySQL: database '$DB_NAME' and user '$DB_USER'"
mysql <<EOF
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
EOF

DB_PASSWORD=""
user_exists=$(mysql -N -B -e "SELECT COUNT(*) FROM mysql.user WHERE user = '$DB_USER';")
if [ "$user_exists" = "0" ] || [ "$RESET_DB_PASSWORD" = "1" ]; then
    DB_PASSWORD=$(openssl rand -hex 24)
    # Sent on standard input, so the password never appears in the process list or a file.
    mysql <<EOF
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASSWORD';
CREATE USER IF NOT EXISTS '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASSWORD';
ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASSWORD';
ALTER USER '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASSWORD';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
EOF
else
    note "User already exists; its password is unchanged. To issue a new one: sudo RESET_DB_PASSWORD=1 SERVER_NAME=$SERVER_NAME bash $0"
fi

# ---------------------------------------------------------------------------------------------------------------------
step "Folders"
if [ ! -d "$APP_DIR" ]; then
    # setgid: everything created inside belongs to the web server's group, so PHP can read it.
    install -d -o "$APP_USER" -g www-data -m 2750 "$APP_DIR"
    note "Created $APP_DIR (empty, ready for git clone)."
else
    note "$APP_DIR already exists; left as it is."
fi
install -d -o root -g root -m 700 "$BACKUP_DIR"
install -d -o root -g root -m 700 /var/backups/collabspace-env

# ---------------------------------------------------------------------------------------------------------------------
step "PHP-FPM settings (/etc/php/$PHP_VERSION/fpm/conf.d/99-collabspace.ini)"
install -m 644 "$SCRIPT_DIR/php-collabspace.ini" "/etc/php/$PHP_VERSION/fpm/conf.d/99-collabspace.ini"
"php-fpm$PHP_VERSION" -t
systemctl restart "php$PHP_VERSION-fpm"
systemctl enable "php$PHP_VERSION-fpm" >/dev/null

# ---------------------------------------------------------------------------------------------------------------------
step "nginx site for $SERVER_NAME"
site=/etc/nginx/sites-available/collabspace
if [ -f "$site" ] && [ "$FORCE_NGINX" != "1" ]; then
    note "$site already exists; left as it is (certbot may have changed it). FORCE_NGINX=1 overwrites it."
else
    sed "s/__SERVER_NAME__/$SERVER_NAME/g" "$SCRIPT_DIR/nginx-collabspace.conf" > "$site"
    chmod 644 "$site"
fi
ln -sfn "$site" /etc/nginx/sites-enabled/collabspace
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl reload nginx

# ---------------------------------------------------------------------------------------------------------------------
step "Scheduler and backup cron, log rotation, backup script"
install -m 700 -o root -g root "$SCRIPT_DIR/backup.sh" /usr/local/sbin/collabspace-backup
install -m 644 -o root -g root "$SCRIPT_DIR/collabspace.cron" /etc/cron.d/collabspace
install -m 644 -o root -g root "$SCRIPT_DIR/logrotate-collabspace" /etc/logrotate.d/collabspace
logrotate --debug /etc/logrotate.d/collabspace >/dev/null 2>&1 || note "logrotate check reported a problem: run sudo logrotate --debug /etc/logrotate.d/collabspace"

# ---------------------------------------------------------------------------------------------------------------------
step "Done"
note "nginx answers on http://$SERVER_NAME (a 404 until the code is deployed)."
note "Next: clone the code into $APP_DIR as $APP_USER (docs/DEPLOYMENT-AZURE.md, part C)."
note "Database: DB_DATABASE=$DB_NAME  DB_USERNAME=$DB_USER  DB_HOST=127.0.0.1"

if [ -n "$DB_PASSWORD" ]; then
    cat <<EOF

    ==================================================================================
     DATABASE PASSWORD for '$DB_USER' (shown once, not saved anywhere):

         $DB_PASSWORD

     Put it in /var/www/collabspace/.env as DB_PASSWORD. Keep a copy in your
     password manager. Do not paste it into chat, email or any file in git.
    ==================================================================================

EOF
fi
