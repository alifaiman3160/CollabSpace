# Deploying CollabSpace

> For the Azure VM actually used (Ubuntu 24.04, PHP 8.3, MySQL 8, scripts in `deploy/`), follow [DEPLOYMENT-AZURE.md](DEPLOYMENT-AZURE.md).

This guide has not been run end to end. It was written from the repository. Check each "Expect" line and stop at the first one that does not match.

Replace every `<PLACEHOLDER>` before you paste a command. Never write a real password or key into this file or any file in git.

| Placeholder | Meaning |
| --- | --- |
| `<DOMAIN>` | Your host name, for example `collabspace.example.com` |
| `<SERVER_IP>` | The VM's public IP address |
| `<MY_PUBLIC_IP>` | Your own internet address |
| `<ADMIN_USER>` | The SSH user you create with the VM |
| `<KEY_NAME>` | File name of the SSH key, without `.pem` |
| `<RESOURCE_GROUP>` | Azure resource group name |
| `<REPOSITORY_SSH_URL>` | `git@github.com:<GITHUB_OWNER>/<REPOSITORY>.git` |
| `<REPOSITORY_URL>` | The address you normally clone from |
| `<DB_PASSWORD>`, `<UAT_DB_PASSWORD>` | Long random database passwords you make up. Avoid `"`, `'`, `$` and `\` |
| `<ADMIN_NAME>`, `<ADMIN_EMAIL>` | First administrator (email in lower case) |
| `<GMAIL_ADDRESS>`, `<GMAIL_APP_PASSWORD>` | Sending account and its Google app password |
| `<GROQ_API_KEY>`, `<GROQ_MODEL>` | From your Groq console |
| `<TUNNEL_HOST>` | The `something.trycloudflare.com` name that cloudflared prints |
| `<STAMP>` | A backup folder name such as `2026-12-01_1230` |
| `<PREVIOUS_COMMIT>` | Commit you ran before an update |

---

## Before you start (both options)

Do this on your laptop, in the project folder.

1. Run the tests and the build.

```powershell
composer test
npm run test:js
npm run build
```

> Does: checks the code (PHP tests use a temporary in-memory database). Expect: no failures, and a build that ends without errors.

2. Commit and push everything the server must run, then check.

```powershell
git status --short
git log origin/main..HEAD --oneline
```

> Does: shows uncommitted files and unpushed commits. Expect: no output from either.

3. MySQL 8 reserved word (`groups`): **fixed in the working copy**. Make sure the fix is in what you pushed.

```powershell
git grep -n "selectRaw('groups\." -- app
```

> Does: looks for the two old queries that fail on MySQL 8. Expect: no output. If lines appear you are on older code: get the latest version before you continue.

---

## A. Choose the target

- **Option 1, Azure VM (part B):** a stable address with HTTPS that stays up without your laptop. Use it for the viva, longer UAT, or anything with real names.
- **Option 2, laptop and Cloudflare Tunnel (part C):** quick and free, for a short supervised UAT session with demo data only.

---

## B. Option 1: Azure Virtual Machine

### B1. Create the VM (Azure portal)

Portal labels may differ slightly.

1. **Create a resource > Virtual machine.** Resource group `<RESOURCE_GROUP>` (new). Name `collabspace-vm`.
2. Region **Southeast Asia**. Image **Ubuntu Server 24.04 LTS (x64)**.
3. Size: a **B-series** size with at least **2 GB RAM** (4 GB is more comfortable). Check the monthly price shown, and what your student subscription allows.
4. Authentication **SSH public key**, username `<ADMIN_USER>`, **Generate new key pair**, name `<KEY_NAME>`. Download the `.pem` file when asked. It cannot be downloaded again.
5. Inbound ports: allow **SSH (22)** only for now. Disk: **Standard SSD**. Create.
6. VM > **Networking**: edit the SSH rule so **Source = IP addresses = `<MY_PUBLIC_IP>`**. Add inbound rules for **80** and **443** (TCP, source Any). Nothing else.
7. VM > **Overview**: note the public IP as `<SERVER_IP>`. Check the IP is **Static**.

### B2. Connect by SSH (PowerShell on your laptop)

1. Store the key and restrict it.

```powershell
New-Item -ItemType Directory -Force "$HOME\.ssh" | Out-Null
Move-Item "$HOME\Downloads\<KEY_NAME>.pem" "$HOME\.ssh\"
icacls "$HOME\.ssh\<KEY_NAME>.pem" /inheritance:r
icacls "$HOME\.ssh\<KEY_NAME>.pem" /grant:r "$($env:USERNAME):(R)"
```

> Does: moves the key to your SSH folder and lets only you read it. Expect: "Successfully processed 1 files" twice.

2. Connect.

```powershell
ssh -i "$HOME\.ssh\<KEY_NAME>.pem" <ADMIN_USER>@<SERVER_IP>
```

> Does: opens a shell on the server. Type `yes` to the first fingerprint question. Expect: a prompt ending in `@collabspace-vm:~$`.

All commands from here to B21 run **on the server**. Steps marked **[deploy]** run after `sudo -iu deploy`; type `exit` to return to your admin user.

### B3. Update the system and set the time zone

```bash
sudo apt update && sudo apt upgrade -y
sudo timedatectl set-timezone Asia/Kuala_Lumpur
test -f /var/run/reboot-required && sudo reboot
```

> Does: installs updates, sets Malaysia time, reboots if needed. Expect: no errors. If it reboots, wait a minute and connect again.

### B4. Swap file and firewall

```bash
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile && sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
free -h
```

> Does: adds 2 GB of overflow memory for builds and large PDFs. Expect: a `Swap:` line showing 2.0Gi.

```bash
sudo ufw allow OpenSSH
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw enable
sudo ufw status verbose
```

> Does: turns on the server firewall. The Azure rule from B1 already limits SSH to your address. Expect: `Status: active` with 22, 80 and 443 only.
>
> Optional and stricter: `sudo ufw allow from <MY_PUBLIC_IP> to any port 22 proto tcp`, then `sudo ufw delete allow OpenSSH`. If your address changes you will be locked out and must fix it with **Run command** in the Azure portal.

### B5. Create the deploy user

```bash
sudo adduser --disabled-password --gecos "" deploy
sudo usermod -aG www-data deploy
echo 'umask 027' | sudo tee -a /home/deploy/.profile
```

> Does: creates a user without sudo that owns the code; new files are readable by the web server but not writable by it. Expect: no errors.

### B6. Install Nginx, PHP 8.2, tools

CollabSpace is deployed on **PHP 8.2**. Ubuntu 24.04 ships PHP 8.3, so 8.2 comes from the package repository of Ondřej Surý, who maintains PHP for Debian and Ubuntu. Use `packages.sury.org`: the older `ppa:ondrej/php` is marked deprecated and no longer updated.

The PHP project ends security fixes for 8.2 on **31 December 2026** ([supported versions](https://www.php.net/supported-versions.php)). Plan to upgrade, or to remove the server, around that date.

1. Compare the next step with the maintainer's own instructions.

```bash
curl -s https://packages.sury.org/php/README.txt
```

> Does: only prints the official setup script; nothing is run. Expect: the same download address and `deb [signed-by=...]` line as step 2. If they differ, follow the official ones.

2. Add the repository.

```bash
sudo apt update
sudo apt install -y lsb-release ca-certificates curl
sudo curl -sSLo /tmp/debsuryorg-archive-keyring.deb https://packages.sury.org/debsuryorg-archive-keyring.deb
sudo dpkg -i /tmp/debsuryorg-archive-keyring.deb
echo "deb [signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" | sudo tee /etc/apt/sources.list.d/php.list
sudo apt update
apt-cache policy php8.2-fpm
```

> Does: installs the repository's signing key over HTTPS and adds the repository. Expect: the printed line contains `noble main`, `apt update` has no signature errors, and `Candidate:` shows an 8.2 version from `packages.sury.org`.

3. Install. Always name the version (`php8.2-...`); a plain `php` package would pull a newer one.

```bash
sudo apt install -y nginx git unzip curl acl php8.2-fpm php8.2-cli php8.2-common php8.2-mysql php8.2-mbstring php8.2-xml php8.2-curl php8.2-zip php8.2-gd php8.2-opcache php8.2-bcmath php8.2-intl
sudo update-alternatives --set php /usr/bin/php8.2
```

> Does: installs the web server, PHP 8.2, FPM and the extensions, and makes the `php` command mean 8.2. Expect: ends without errors.

4. Check.

```bash
php -v
php-fpm8.2 -v
php -r 'foreach (["ctype","curl","dom","fileinfo","filter","gd","iconv","mbstring","openssl","pdo_mysql","session","simplexml","tokenizer","xml","xmlreader","xmlwriter","zip","zlib"] as $e) echo str_pad($e, 12), extension_loaded($e) ? "ok" : "MISSING", PHP_EOL;'
```

> Does: checks the versions and extensions. Expect: **PHP 8.2.x** from both version commands, and `ok` on every line.

### B7. Install Composer and Node

```bash
cd /tmp
EXPECTED="$(curl -sS https://composer.github.io/installer.sig)"
php -r "copy('https://getcomposer.org/installer', 'composer-setup.php');"
ACTUAL="$(php -r "echo hash_file('sha384', 'composer-setup.php');")"
if [ "$EXPECTED" = "$ACTUAL" ]; then sudo php composer-setup.php --install-dir=/usr/local/bin --filename=composer; else echo "CHECKSUM MISMATCH - stop"; fi
rm composer-setup.php
composer --version
```

> Does: installs Composer after checking the download. Expect: `Composer version 2.x`.

```bash
curl -fsSL https://deb.nodesource.com/setup_22.x -o /tmp/nodesource_setup.sh
sudo bash /tmp/nodesource_setup.sh
sudo apt install -y nodejs
node -v
```

> Does: installs Node 22 (needed only to build styles and scripts). Expect: `v22.20.0` or newer.

### B8. Database

1. Install **one** of these.

```bash
sudo apt install -y mysql-server      # reserved-word issue fixed in the working copy (see "Before you start", step 3)
# or
sudo apt install -y mariadb-server    # same family as XAMPP
```

> Does: installs the database. Expect: ends without errors.

2. Open the database shell.

```bash
sudo mysql
```

> Does: signs in as the database root user without a password (server only). Expect: a `mysql>` or `MariaDB>` prompt.

3. Paste, with your own password.

```sql
CREATE DATABASE collabspace_v2 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'collabspace'@'localhost' IDENTIFIED BY '<DB_PASSWORD>';
GRANT ALL PRIVILEGES ON collabspace_v2.* TO 'collabspace'@'localhost';
EXIT;
```

> Does: creates the database and a user limited to it (the app never uses root). Expect: `Query OK` three times.

4. Check it listens only locally.

```bash
sudo ss -ltnp | grep -E ':3306|:33060'
```

> Does: lists database ports. Expect: addresses starting `127.0.0.1` only.

### B9. Get the code

1. **[deploy]** Create a key for read-only access.

```bash
sudo -iu deploy
ssh-keygen -t ed25519 -C "collabspace-deploy" -f ~/.ssh/id_ed25519 -N ""
cat ~/.ssh/id_ed25519.pub
```

> Does: makes a key and prints its **public** half. Expect: one line starting `ssh-ed25519`.

2. On GitHub: repository > **Settings > Deploy keys > Add deploy key**. Paste that line. Leave **Allow write access** unticked.

3. **[deploy]** Test it, then leave the deploy shell.

```bash
ssh -T git@github.com
exit
```

> Does: checks access. Compare the fingerprint with GitHub's published one before typing `yes`. Expect: "You've successfully authenticated".

4. Prepare the folder (admin user).

```bash
sudo install -d -o deploy -g www-data -m 2750 /var/www/collabspace
```

> Does: creates the app folder; new files inherit the web server's group. Expect: no output.

5. **[deploy]** Clone.

```bash
sudo -iu deploy
git clone <REPOSITORY_SSH_URL> /var/www/collabspace
cd /var/www/collabspace
git log --oneline -1
```

> Does: downloads the code. Expect: the same commit you pushed.

### B10. Create the server `.env`

1. **[deploy]**

```bash
cp .env.example .env
chmod 640 .env
nano .env
```

> Does: creates the settings file, readable only by deploy and the web server. In nano save with Ctrl+O, Enter, then Ctrl+X.

2. Set these lines (add any that are missing; delete the `#` on the `DB_` lines). Leave other lines as they are.

| Variable | Value | Where it comes from |
| --- | --- | --- |
| `APP_NAME` | `CollabSpace` | fixed |
| `APP_ENV` | `production` | fixed |
| `APP_KEY` | leave empty | step B11 writes it |
| `APP_DEBUG` | `false` | fixed |
| `APP_URL` | `https://<DOMAIN>` | your domain, no trailing slash |
| `APP_TIMEZONE` | `Asia/Kuala_Lumpur` | fixed; see `docs/TIMEZONE.md` |
| `BCRYPT_ROUNDS` | `12` | fixed |
| `LOG_CHANNEL` | `stack` | fixed |
| `LOG_STACK` | `daily` | fixed |
| `LOG_LEVEL` | `warning` | fixed |
| `LOG_DAILY_DAYS` | `14` | fixed |
| `DB_CONNECTION` | `mysql` | also correct for MariaDB |
| `DB_HOST` | `127.0.0.1` | fixed |
| `DB_PORT` | `3306` | fixed |
| `DB_DATABASE` | `collabspace_v2` | step B8 |
| `DB_USERNAME` | `collabspace` | step B8 |
| `DB_PASSWORD` | `"<DB_PASSWORD>"` | step B8 |
| `SESSION_DRIVER` | `database` | fixed |
| `SESSION_LIFETIME` | `120` | minutes |
| `SESSION_SECURE_COOKIE` | `true` | fixed (HTTPS) |
| `CACHE_STORE` | `database` | fixed |
| `QUEUE_CONNECTION` | `database` | unused today |
| `FILESYSTEM_DISK` | `local` | fixed |
| `MAIL_MAILER` | `smtp` | never `log` on a public server |
| `MAIL_HOST` | `smtp.gmail.com` | fixed |
| `MAIL_PORT` | `587` | fixed |
| `MAIL_SCHEME` | `smtp` | fixed |
| `MAIL_USERNAME` | `<GMAIL_ADDRESS>` | your sending account |
| `MAIL_PASSWORD` | `"<GMAIL_APP_PASSWORD>"` | Google Account > Security > App passwords |
| `MAIL_FROM_ADDRESS` | `<GMAIL_ADDRESS>` | same account |
| `AI_DRIVER` | `none` or `groq` | your choice |
| `AI_COMPAT_API_KEY` | `"<GROQ_API_KEY>"` | Groq console; only if `groq` |
| `AI_COMPAT_MODEL` | `<GROQ_MODEL>` | Groq console; only if `groq` |
| `AI_COMPAT_BASE_URL` | leave empty | the Groq preset is used |
| `AI_DAILY_LIMIT` | `200` | per lecturer per day |

No SMTP yet? Keep `MAIL_MAILER=smtp` and leave `MAIL_USERNAME` and `MAIL_PASSWORD` empty. Sending then fails and the administrator is shown each temporary password once. "Forgot password" will not work.

### B11. Install, build, key

**[deploy]**, in `/var/www/collabspace`:

```bash
composer install --no-dev --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev
```

> Does: installs PHP libraries without development tools. Expect: no errors and `success` on every requirement.

```bash
npm ci
npm run build
```

> Does: builds styles and scripts. Run it after Composer. Expect: `built in ...` and files under `public/build`.

```bash
php artisan key:generate --force
```

> Does: writes `APP_KEY` into `.env`. Run **once only**; changing it later signs everyone out. Expect: "Application key set successfully."

### B12. Folder permissions

```bash
mkdir -p storage/fonts
exit
cd /var/www/collabspace
sudo setfacl -R -m u:www-data:rwX -m u:deploy:rwX storage bootstrap/cache
sudo setfacl -dR -m u:www-data:rwX -m u:deploy:rwX storage bootstrap/cache
getfacl storage | head -12
```

> Does: lets the web server and deploy write to `storage` and `bootstrap/cache`. Expect: lines `user:www-data:rwx` and `default:user:www-data:rwx`.

### B13. Database tables

1. Back up first if the database already holds data (part E). A new database needs no backup.

2. **[deploy]**

```bash
sudo -iu deploy
cd /var/www/collabspace
php artisan migrate --force
php artisan migrate:status
```

> Does: creates the tables. Expect: 36 migrations (more if you added some), all `Ran`.

**Never use `--seed`, `db:seed`, `migrate:fresh` or `migrate:rollback` on real data.** The seeder creates demo accounts, including an administrator, with a password that is public.

3. **[deploy]** Create the first administrator.

```bash
php artisan tinker
```

Paste these three statements, then type `exit`:

```php
$p = App\Support\TemporaryPassword::generate();
App\Models\User::create(['name' => '<ADMIN_NAME>', 'email' => '<ADMIN_EMAIL>', 'password' => $p, 'role' => 'admin', 'must_change_password' => true, 'is_active' => true]);
echo $p;
```

> Does: creates one administrator with a random temporary password. Expect: the password printed once. Put it in a password manager now; you must change it at first sign-in. Create all other accounts inside the app.

4. **[deploy]** Optional.

```bash
php artisan storage:link
```

> Does: links `public/storage`. CollabSpace keeps files private and does not need it. Expect: "link has been connected".

### B14. PHP settings

Type `exit` to be the admin user again.

```bash
sudo tee /etc/php/8.2/fpm/conf.d/99-collabspace.ini > /dev/null <<'EOF'
file_uploads = On
upload_max_filesize = 12M
post_max_size = 16M
max_input_vars = 3000
memory_limit = 256M
max_execution_time = 60
expose_php = Off
opcache.enable = 1
opcache.memory_consumption = 128
opcache.max_accelerated_files = 20000
EOF
sudo systemctl restart php8.2-fpm
systemctl is-active php8.2-fpm
ls /run/php/
```

> Does: allows the app's 10 MB files, turns on the code cache, restarts PHP. PDF code raises its own memory limit when needed. Expect: `active` and a file `php8.2-fpm.sock`.

With 4 GB RAM and many users at once, you may raise `pm.max_children` (for example to 10) in `/etc/php/8.2/fpm/pool.d/www.conf`, then restart.

### B15. Nginx

```bash
sudo tee /etc/nginx/sites-available/collabspace > /dev/null <<'EOF'
server {
    listen 80 default_server;
    listen [::]:80 default_server;
    server_name _;
    return 444;
}

server {
    listen 80;
    listen [::]:80;
    server_name <DOMAIN>;
    root /var/www/collabspace/public;
    index index.php;
    charset utf-8;
    server_tokens off;

    client_max_body_size 20M;

    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /index.php {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_read_timeout 130s;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ \.php$ { return 404; }
    location ~ /\.(?!well-known) { deny all; }
}
EOF
sudo ln -s /etc/nginx/sites-available/collabspace /etc/nginx/sites-enabled/collabspace
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
```

> Does: serves only the `public` folder, rejects unknown host names, allows uploads, waits long enough for PDFs. Expect: `syntax is ok` and `test is successful`.
>
> Do not add separate blocks for `.js` or `.css` files that skip `index.php`: Livewire serves its script through PHP.

### B16. Caches, then check

**[deploy]**

```bash
sudo -iu deploy
cd /var/www/collabspace
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan about --only=environment
exit
```

> Does: caches settings, routes and pages. After any `.env` change run `config:cache` again. Expect: Environment `production`, **Debug Mode OFF**, your URL.

### B17. DNS

At your domain provider add an **A record**: name `<DOMAIN>`, value `<SERVER_IP>`.

```bash
dig +short <DOMAIN>
```

> Does: checks the name points to the server (may take minutes). Expect: `<SERVER_IP>`.

No domain? Set a **DNS name label** on the Azure public IP and use `<label>.southeastasia.cloudapp.azure.com` as `<DOMAIN>` everywhere. A certificate for such a name was not tested here.

### B18. HTTPS with Let's Encrypt

```bash
sudo snap install --classic certbot
sudo ln -sf /snap/bin/certbot /usr/local/bin/certbot
sudo certbot --nginx -d <DOMAIN> -m <ADMIN_EMAIL> --agree-tos --redirect
```

> Does: gets a certificate, configures Nginx, redirects HTTP to HTTPS. Expect: "Successfully deployed certificate".

```bash
sudo certbot renew --dry-run
systemctl list-timers | grep -i certbot
```

> Does: tests automatic renewal. Expect: "all simulated renewals succeeded" and a timer line.

```bash
sudo tee /etc/nginx/sites-available/00-reject-https > /dev/null <<'EOF'
server {
    listen 443 ssl default_server;
    listen [::]:443 ssl default_server;
    ssl_reject_handshake on;
}
EOF
sudo ln -s /etc/nginx/sites-available/00-reject-https /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

> Does: refuses HTTPS requests for any other host name. Expect: test successful.

```bash
curl -sI https://<DOMAIN>/up | head -1
curl -sI http://<DOMAIN>/login | head -1
curl -sI https://<DOMAIN>/.env | head -1
```

> Does: checks the app, the redirect and that `.env` is hidden. Expect: `200`, then `301`, then `403` or `404`.

Trusted proxies: **not needed** here because Nginx handles HTTPS itself. If you later add a load balancer or Cloudflare proxy, the application needs a trusted-proxy change first.

### B19. Scheduler

```bash
echo '* * * * * www-data cd /var/www/collabspace && /usr/bin/php artisan schedule:run >> /dev/null 2>&1' | sudo tee /etc/cron.d/collabspace-scheduler
sudo chmod 644 /etc/cron.d/collabspace-scheduler
cd /var/www/collabspace
sudo -u www-data php artisan schedule:list
sudo -u www-data php artisan collabspace:deadline-reminders --dry-run
```

> Does: runs Laravel's scheduler every minute. Expect: `collabspace:deadline-reminders` next due 07:00, and a dry-run summary that writes nothing.

```bash
sudo journalctl -u cron --since "3 min ago"
```

> Does: shows cron activity (wait two minutes first). Expect: lines running `schedule:run`.

### B20. Queue worker

None. CollabSpace has no queued jobs, so there is no worker service to install.

### B21. Test mail and AI

**[deploy]**

```bash
sudo -iu deploy
cd /var/www/collabspace
php artisan mail:test <ADMIN_EMAIL>
php artisan ai:ping
exit
```

> Does: sends a test email and asks the AI provider to answer. Expect: mail reported sent and received; `ai:ping` shows provider, model and response time, or says AI is switched off.

Then set up backups (part E) and run the smoke test (part G).

---

## C. Option 2: laptop with a Cloudflare Tunnel (UAT only)

All commands are PowerShell. This uses a **separate copy** and a **separate database**, so your development data stays private.

Why Apache and not `php artisan serve`: Apache can tell the app the visitor used HTTPS. With `artisan serve` the pages arrive unstyled over the tunnel unless the application is changed to trust the proxy. It also handles one request at a time on Windows. Use it only for local checks.

1. Clone a UAT copy.

```powershell
git clone <REPOSITORY_URL> C:\collabspace-uat
cd C:\collabspace-uat
git log --oneline -1
```

> Does: makes a clean copy. Expect: your latest pushed commit.

2. Start **MySQL** in the XAMPP control panel (`C:\xampp`), then open its shell. If `root` has no password, leave out `-p`.

```powershell
& "C:\xampp\mysql\bin\mysql.exe" -u root -p
```

> Expect: a `MariaDB>` prompt.

3. Paste, then `EXIT;`.

```sql
CREATE DATABASE collabspace_uat CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'collabspace_uat'@'localhost' IDENTIFIED BY '<UAT_DB_PASSWORD>';
GRANT ALL PRIVILEGES ON collabspace_uat.* TO 'collabspace_uat'@'localhost';
```

> Does: creates the UAT database and user. Expect: `Query OK` three times.

4. Create the UAT settings.

```powershell
Copy-Item .env.example .env
notepad .env
```

> Set: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=http://127.0.0.1:8080` (changed in step 10), `LOG_STACK=daily`, `LOG_LEVEL=warning`, `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`, `DB_PORT=3306`, `DB_DATABASE=collabspace_uat`, `DB_USERNAME=collabspace_uat`, `DB_PASSWORD="<UAT_DB_PASSWORD>"`, add `SESSION_SECURE_COOKIE=true`, `MAIL_MAILER=smtp` with your Gmail values or with empty user and password (see B10). AI as in B10.

5. Install and build.

```powershell
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php artisan key:generate --force
php artisan config:show database.connections.mysql.database
```

> Does: prepares the copy. Expect: the last command shows **`collabspace_uat`**. If it shows anything else, stop.

6. Create tables and **demo** data, then replace every demo password **before** any tunnel exists.

```powershell
php artisan migrate --force
php artisan db:seed
php artisan tinker
```

> Does: builds and fills the UAT database. Answer `yes` to the production warning. This is the only place seeding is allowed.

Paste into tinker, then type `exit`:

```php
foreach (App\Models\User::orderBy('id')->get() as $u) { $p = App\Support\TemporaryPassword::generate(); $u->forceFill(['password' => $p, 'must_change_password' => true])->save(); echo $u->role, '  ', $u->email, '  ', $p, PHP_EOL; }
```

> Does: gives every account its own random temporary password. Expect: one line per account. Save the list privately and give each participant only their own line.

7. Add a private Apache site. Open the file and paste the block at the end.

```powershell
notepad C:\xampp\apache\conf\extra\httpd-vhosts.conf
```

```apache
Listen 127.0.0.1:8080
<VirtualHost 127.0.0.1:8080>
    DocumentRoot "C:/collabspace-uat/public"
    SetEnvIf X-Forwarded-Proto "^https$" HTTPS=on
    <Directory "C:/collabspace-uat/public">
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
    <LocationMatch "(?i)^/(phpmyadmin|php-cgi|cgi-bin|licenses|webalizer|xampp|server-status|server-info)">
        Require all denied
    </LocationMatch>
</VirtualHost>
```

> Does: serves only the UAT `public` folder to this computer, passes HTTPS through, and blocks XAMPP's admin tools. Without the block, tunnel visitors could reach phpMyAdmin.

8. Check, then start (or restart) **Apache** in the XAMPP control panel.

```powershell
& "C:\xampp\apache\bin\httpd.exe" -t
```

> Expect: `Syntax OK`.

```powershell
curl.exe -s -o NUL -w "%{http_code}`n" http://127.0.0.1:8080/login
curl.exe -s -o NUL -w "%{http_code}`n" http://127.0.0.1:8080/phpmyadmin/
```

> Expect: `200`, then `403`. Anything else on the second line: do not start the tunnel.

9. Install cloudflared (once), then open a **new** PowerShell window.

```powershell
winget install --id Cloudflare.cloudflared
cloudflared --version
```

> Expect: a version number. A quick tunnel does not work if `$HOME\.cloudflared\config.yml` exists.

10. Start the tunnel. Leave this window open.

```powershell
cloudflared tunnel --url http://127.0.0.1:8080
```

> Does: publishes the UAT site. Expect: an address `https://<TUNNEL_HOST>`.

In a second window put that address in `.env` (`APP_URL=https://<TUNNEL_HOST>`), then:

```powershell
cd C:\collabspace-uat
php artisan config:clear
```

> Expect: "Configuration cache cleared successfully."

11. Check from a phone on mobile data, and from PowerShell.

```powershell
curl.exe -s -o NUL -w "%{http_code}`n" https://<TUNNEL_HOST>/phpmyadmin/
curl.exe -s https://<TUNNEL_HOST>/login | Select-String "build/assets"
```

> Expect: `403`; then asset addresses beginning `https://<TUNNEL_HOST>/`. The sign-in page must be styled and you must be able to sign in.

12. Deadline reminders during UAT (third window, optional).

```powershell
cd C:\collabspace-uat
php artisan schedule:work
```

> Does: runs the 07:00 task while the window is open. To send now: `php artisan collabspace:deadline-reminders`.

13. Share **only** `https://<TUNNEL_HOST>`, each person's account, and the privacy note (part I).

14. Stop when the session ends: press **Ctrl+C** in the cloudflared and scheduler windows, stop Apache in XAMPP, delete the block from `httpd-vhosts.conf`, and restore your Windows sleep settings. Keep or delete the UAT database and `C:\collabspace-uat`.

**Risks**

- The laptop must stay on, awake and online (Settings > System > Power: no sleep while plugged in).
- The address changes every time the tunnel restarts; repeat steps 10, 11 and 13.
- Quick tunnels are for testing: no uptime promise and a limit on simultaneous requests.
- Anyone with the link can reach the sign-in page. Demo data only, no weak passwords, never leave it running unattended.
- All visitors appear to come from the same address, so sign-in throttling is shared per email.

---

## D. Updating the server later

1. Admin user: take a backup.

```bash
sudo /usr/local/sbin/collabspace-backup.sh
```

> Expect: `Backup OK:` and a folder path. Note it.

2. **[deploy]** Update.

```bash
sudo -iu deploy
cd /var/www/collabspace
git rev-parse --short HEAD | tee ~/previous-commit.txt
php artisan down
git pull --ff-only
composer install --no-dev --optimize-autoloader --no-interaction
npm ci
npm run build
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan up
exit
sudo systemctl restart php8.2-fpm
```

> Does: maintenance mode on, new code, libraries, build, tables, caches, mode off, PHP restart. If any command fails, stop and keep the site down until fixed or rolled back. Expect: `curl -sI https://<DOMAIN>/up` returns `200`.

### Roll back

1. **[deploy]** Old code.

```bash
sudo -iu deploy
cd /var/www/collabspace
php artisan down
git checkout <PREVIOUS_COMMIT>
composer install --no-dev --optimize-autoloader --no-interaction
npm ci
npm run build
exit
```

> Does: returns to the previous version (`cat ~/previous-commit.txt`). Expect: "HEAD is now at ...".

2. If the update ran migrations, restore the database and files from step 1 (part E). Anything entered after that backup is lost.

3. **[deploy]**

```bash
sudo -iu deploy
cd /var/www/collabspace
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan up
exit
sudo systemctl restart php8.2-fpm
```

> Expect: the site works. Before the next update run `git checkout main` as deploy.

---

## E. Backups on the server

Read [BACKUP.md](BACKUP.md) first. A full backup is the **database dump + `storage/app/private` + a separate copy of `.env`**, taken together. The private folder holds group files, document pictures, subject files and submitted PDFs.

1. Create the script (it runs as root, so no password is stored).

```bash
sudo tee /usr/local/sbin/collabspace-backup.sh > /dev/null <<'EOF'
#!/usr/bin/env bash
set -euo pipefail
umask 077
APP=/var/www/collabspace
ROOT=/srv/backups/collabspace
SECRETS=/srv/backups/secrets
stamp=$(date +%F_%H%M)
dest="$ROOT/$stamp"
mkdir -p "$dest" "$SECRETS"
mysqldump --single-transaction --no-tablespaces --default-character-set=utf8mb4 \
    --result-file="$dest/collabspace_v2.sql" collabspace_v2
gzip "$dest/collabspace_v2.sql"
tar -C "$APP/storage/app" --exclude=private/livewire-tmp -czf "$dest/private.tar.gz" private
install -m 600 "$APP/.env" "$SECRETS/.env.$stamp"
find "$ROOT" -mindepth 1 -maxdepth 1 -type d -mtime +14 -exec rm -rf {} +
find "$SECRETS" -type f -name '.env.*' -mtime +14 -delete
echo "Backup OK: $dest"
EOF
sudo chmod 700 /usr/local/sbin/collabspace-backup.sh
sudo /usr/local/sbin/collabspace-backup.sh
```

> Does: dumps the database, archives private files, copies `.env` apart, deletes copies older than 14 days. Expect: `Backup OK:`.

2. Schedule it daily. Choose a time when the VM is **on**.

```bash
echo '30 12 * * * root /usr/local/sbin/collabspace-backup.sh >> /var/log/collabspace-backup.log 2>&1' | sudo tee /etc/cron.d/collabspace-backup
sudo chmod 644 /etc/cron.d/collabspace-backup
```

> Expect: next day, a new line in `/var/log/collabspace-backup.log`. Also run the script by hand before you stop the VM.

3. Copy a backup **off the server** at least weekly. On the server:

```bash
sudo tar -C /srv/backups/collabspace -czf /home/<ADMIN_USER>/<STAMP>.tar.gz <STAMP>
sudo chown <ADMIN_USER> /home/<ADMIN_USER>/<STAMP>.tar.gz
```

On your laptop:

```powershell
scp -i "$HOME\.ssh\<KEY_NAME>.pem" <ADMIN_USER>@<SERVER_IP>:<STAMP>.tar.gz D:\collabspace-backups\
```

Then on the server: `rm /home/<ADMIN_USER>/<STAMP>.tar.gz`.

> Does: keeps a copy that survives losing the VM. Keep it outside the project and any shared or public folder; it contains student data. Keep a copy of the server `.env` in a separate protected place.

### Restore

This **replaces** the database and files. Check `<STAMP>` twice.

```bash
cd /var/www/collabspace
sudo -u deploy php artisan down
sudo mysqldump --single-transaction --no-tablespaces --default-character-set=utf8mb4 --result-file=/srv/backups/before-restore.sql collabspace_v2
sudo mysql -e "DROP DATABASE collabspace_v2; CREATE DATABASE collabspace_v2 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
sudo sh -c 'gunzip -c /srv/backups/collabspace/<STAMP>/collabspace_v2.sql.gz | mysql collabspace_v2'
sudo mv storage/app/private storage/app/private.before-restore
sudo tar -C storage/app -xzf /srv/backups/collabspace/<STAMP>/private.tar.gz
sudo chown -R www-data:www-data storage/app/private
sudo setfacl -R -m u:deploy:rwX storage/app/private
sudo -u deploy php artisan config:cache
sudo -u deploy php artisan up
```

> Does: saves the current database and keeps the current files aside, loads the chosen dump into an empty database, puts the files back. It does not run the backup script, which could delete an old backup you are restoring from. Expect: no errors; then sign in, open a document with a picture, and open a submitted PDF. Once satisfied, delete `storage/app/private.before-restore` and `/srv/backups/before-restore.sql`.

Commands that delete files, such as `documents:purge-deleted`, must run as `sudo -u www-data php artisan ...`.

**To update in `BACKUP.md`:** add `--no-tablespaces`, drop `--routines`, archive as root, recreate the database before restoring, list `subject-files/` and `submissions/` in the top table, and link here.

---

## F. Cost control for the student credit

1. **Stop the VM from the Azure portal** (Virtual machines > `collabspace-vm` > **Stop**). Wait for **Stopped (deallocated)**. Shutting down inside Ubuntu leaves it allocated and **still billed**.
2. A deallocated VM still costs money for its **disk** and **static public IP**.
3. Optional: VM > **Auto-shutdown** to stop it every night. Reminders (07:00) and backups only run while it is on.
4. After starting it again, check `https://<DOMAIN>/up`.
5. Check remaining credit: search **Education** in the portal and open its overview, or **Cost Management > Cost analysis**. Create a **Budget** with an email alert. Look weekly.

**After the viva**

- [ ] Take a final backup and copy it off the server; test that it opens.
- [ ] Delete the resource group `<RESOURCE_GROUP>` (removes VM, disk, IP, network).
- [ ] Check **All resources** shows nothing left, and check cost again after a few days.
- [ ] Remove the DNS record.
- [ ] Remove the GitHub deploy key.
- [ ] Revoke the Gmail app password and the Groq key.
- [ ] Delete participant data and backups on the date you promised.

---

## G. Smoke test

Section numbers refer to [MANUAL-TEST.md](MANUAL-TEST.md). **Do not run its "Before you start" commands** (`migrate:fresh --seed`) on a server.

| Done | Check | Manual test |
| --- | --- | --- |
| [ ] | `https://<DOMAIN>` is styled, padlock shown, no red errors in the browser console | 13 |
| [ ] | Administrator signs in and is made to change the password | 12 |
| [ ] | Administrator creates a lecturer and two students; the email arrives and the temporary password works | 11, 11b |
| [ ] | Administrator creates a subject with a section and enrols the students | |
| [ ] | Lecturer signs in: **Dashboard** and **My Subjects** open without error (the MySQL check) | 13t, 13bb |
| [ ] | Lecturer forms a group; leader badge shows; students can see the group | 13f, Group leader |
| [ ] | Lecturer uploads a subject file of about 9 MB; a student downloads it | Course materials |
| [ ] | Student sends a chat file of about 9 MB; a file over 10 MB is refused politely | 5 |
| [ ] | Student writes a document with a picture and downloads it as PDF | 6, 13s.11 |
| [ ] | Group submits a PDF; members and lecturer can open it; an outsider cannot | Group submissions |
| [ ] | Notification count rises without reloading | 9 |
| [ ] | `schedule:list` shows the reminder; a run sends once only | 13b |
| [ ] | Lecturer imports a rubric and sees suggestions (rule-based or AI) | 13i, 13h |
| [ ] | Times shown are Malaysia time | 13l |
| [ ] | "Forgot password" sends a link that opens on your domain | 11c |
| [ ] | Sign out works for each role | 12 |

Delete or deactivate the test accounts afterwards.

When something fails, look here (newest lines last):

```bash
sudo tail -n 80 /var/www/collabspace/storage/logs/laravel-$(date +%F).log
sudo tail -n 50 /var/log/nginx/error.log
sudo tail -n 50 /var/log/php8.2-fpm.log
```

> Look for `ERROR` and the first line of the message. A missing Laravel file means nothing at `warning` or above was logged today. Option 2: `C:\collabspace-uat\storage\logs\` and `C:\xampp\apache\logs\error.log`.

---

## H. Troubleshooting

| Symptom | Likely cause | What to do |
| --- | --- | --- |
| 500 error on every page | Permissions, missing `APP_KEY`, stale cache, wrong database settings | Read the Laravel log. Repeat B12. Check `APP_KEY` is set (do not regenerate it if it is). As deploy: `php artisan config:cache`, then restart PHP-FPM |
| 500 only on lecturer Dashboard or My Subjects, log says SQL syntax error near `groups` | The MySQL reserved word (fixed in the working copy), so the server runs older code | "Before you start", step 3, then update (part D) |
| Blank or unstyled page | No build, wrong `APP_URL`, or `http` assets on an `https` page | Check `public/build/manifest.json` exists; `npm run build`; fix `APP_URL`; `config:cache`. Option 2: check the `SetEnvIf` line |
| Buttons or chat do nothing | Livewire script not loading | Browser console; the `/livewire-.../` request must be 200. Remove any custom Nginx block for `.js` |
| Upload fails or "too large" | Size limits | B14 and `client_max_body_size` in B15; restart PHP-FPM, reload Nginx. App limit is 10 MB |
| 502 Bad Gateway | PHP-FPM stopped or wrong socket | `systemctl status php8.2-fpm`; `ls /run/php/`; match `fastcgi_pass` |
| 504 while making a PDF | Request longer than the time limit, or low memory | Check `fastcgi_read_timeout 130s` and `free -h`; split very large documents |
| Sign-in returns to the sign-in page, or "session expired" | Secure cookie on an `http` address, wrong `APP_URL` or `SESSION_DOMAIN`, or untrusted proxy | Use `https`; leave `SESSION_DOMAIN` as in the example; check the `sessions` table exists; behind a proxy the app needs trusted proxies |
| "Too many attempts" | 5 failed sign-ins | Wait one minute |
| Mail not arriving | Wrong app password or sender | `php artisan mail:test <ADMIN_EMAIL>` |
| Scheduler not running | Cron file missing or wrong, or VM was off | B19; `sudo journalctl -u cron`; run the command by hand |
| AI shows only rule-based suggestions | `AI_DRIVER=none`, key or model missing, no outbound access, daily limit reached, provider error | `php artisan ai:ping`; fix `.env`; `config:cache`; look for "AI request failed" in the log |
| `permission denied` for artisan after an update | File created by another user | Repeat the `setfacl` commands in B12 |

Logs: `storage/logs/laravel-YYYY-MM-DD.log`, `/var/log/nginx/`, `/var/log/php8.2-fpm.log`, `/var/log/mysql/` (or `journalctl -u mariadb`), `/var/log/collabspace-backup.log`, `/var/log/letsencrypt/`.

---

## I. Security checklist before sharing the address

- [ ] `APP_DEBUG=false` and `APP_ENV=production` (`php artisan about --only=environment`).
- [ ] HTTPS works and HTTP redirects.
- [ ] Administrator password is long, unique and changed from the temporary one.
- [ ] No demo accounts with known passwords. Server only (as deploy):

```bash
php artisan tinker --execute='echo App\Models\User::where("email", "like", "%collabspace.test")->count();'
```

> Expect: `0`. (Option 2 uses demo accounts, so there you must have run the password reset in C6.)

- [ ] Database not reachable from the internet (B8 step 4; no Azure rule for 3306).
- [ ] Azure and ufw open only 22, 80, 443; SSH limited to your address.
- [ ] Option 2: `/phpmyadmin/` returns 403 through the tunnel.
- [ ] The SSH key and `.env` are not in git: `git ls-files | grep -E '\.pem$|^\.env$'` prints nothing.
- [ ] The Groq key and mail password exist only in the server `.env`.
- [ ] A backup has been taken **and restored once** to test it.
- [ ] Participants have read the privacy note.

**Privacy note (edit before use, and ask your supervisor whether a consent form is also required)**

> CollabSpace is a student final year project being tested. It stores your name, email, matric number, any CGPA entered for you, and what you do in it: tasks, messages, files, documents and activity counts. Group members and the subject's lecturer can see group work and contribution records; administrators manage accounts. It runs on <A Microsoft Azure server in Southeast Asia / the researcher's own laptop through Cloudflare>. Email is sent through Google. Pages load fonts from Google. If AI suggestions are on, activity counts and marking rubric text without your name, email, messages or documents are sent to <AI PROVIDER>. Please use test content only and do not enter sensitive information. Data will be deleted by <DATE>. Questions: <CONTACT_EMAIL>.
