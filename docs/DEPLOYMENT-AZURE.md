# Deploying CollabSpace to the Azure VM

The runbook for **this** server: Ubuntu 24.04 LTS, 2 vCPU, 4 GiB RAM, 30 GB disk, East Asia, static public IP
`52.175.50.12`, user `azureuser`, SSH keys only, PHP 8.3, MySQL 8. It works on the IP over HTTP first, then on your
domain over HTTPS. The general guide is [DEPLOYMENT.md](DEPLOYMENT.md); backups are explained in [BACKUP.md](BACKUP.md).

It has not been run end to end yet. Do the steps in order and stop at the first "Expect" that does not match.

Every block says where it runs:

- **On my laptop**: Windows PowerShell, in `C:\Users\ASUS\collabspaceV2` unless it says otherwise.
- **On the server**: in the SSH session, as `azureuser`.

| Placeholder | Meaning |
| --- | --- |
| `<KEY_FILE>` | Your Azure SSH private key, for example `C:\Users\ASUS\.ssh\collabspace-vm_key.pem` |
| `<DOMAIN>` | Your Namecheap domain, for example `collabspace.me` |
| `<YOUR_EMAIL>` | Your email, for Let's Encrypt notices and the mail test |
| `<ADMIN_NAME>`, `<ADMIN_EMAIL>` | The first administrator (email in lower case) |
| `<RESOURCE_GROUP>`, `<VM_NAME>` | As shown in the Azure portal |

Never type a real password or key into this file, a chat, or anything in git.

## What the server runs

| Part | Detail |
| --- | --- |
| Web | nginx, root `/var/www/collabspace/public`, site file `deploy/nginx-collabspace.conf` |
| PHP | 8.3 from Ubuntu (PHP-FPM). `composer.json` asks for `^8.2`; no installed package excludes 8.3 |
| Database | MySQL 8, database and user `collabspace`, listening on 127.0.0.1 only |
| Build | Node.js 22 LTS from NodeSource, only to build CSS and JS on the server (`npm run build`) |
| Queue worker | **None.** Nothing in the app is queued; mail is sent during the request |
| Scheduler | cron every minute, as `www-data`; one task: deadline reminders at 07:00 |
| Backups | nightly 02:30 to `/var/backups/collabspace`, 14 days |
| Uploads | PHP `upload_max_filesize 12M`, `post_max_size 16M`; nginx `client_max_body_size 20M` (the app's largest file is 10 MB) |
| Reference data | **None needed.** Contribution weights, marking and notification rules are config files. Subjects, sections, assessments and accounts are created in the app. Never run `DatabaseSeeder` here: it makes demo accounts with a known password |

Building on the VM is fine: Vite and Tailwind need a few hundred MB, the VM has 4 GiB plus 2 GB swap. If a build ever
runs out of memory, run `npm run build` on your laptop and copy `public/build` over with `scp -r`.

---

## A. First SSH from Windows

**On my laptop**

1. Keep the key where only you can read it (once).

```powershell
icacls "<KEY_FILE>" /inheritance:r
icacls "<KEY_FILE>" /grant:r "$($env:USERNAME):(R)"
```

> Expect: `Successfully processed 1 files` twice. Without this, ssh refuses the key ("UNPROTECTED PRIVATE KEY FILE").

2. Connect.

```powershell
ssh -i "<KEY_FILE>" azureuser@52.175.50.12
```

> The first time, check the fingerprint and type `yes`. Expect: a prompt like `azureuser@<VM_NAME>:~$`. Type `exit` to
> leave.

Optional, so later you can type just `ssh collabspace`: add to `C:\Users\ASUS\.ssh\config`

```text
Host collabspace
    HostName 52.175.50.12
    User azureuser
    IdentityFile <KEY_FILE>
```

## B. Provision the server

**On my laptop**: copy the `deploy` folder to the server.

```powershell
scp -i "<KEY_FILE>" -r deploy azureuser@52.175.50.12:~/
```

> Expect: eight files listed. (Once `deploy/` is pushed to GitHub you can instead run, on the server,
> `git clone https://github.com/alifaiman3160/CollabSpace.git ~/cs-setup` and use `~/cs-setup/deploy/provision.sh`.)

**On the server**

```bash
sudo SERVER_NAME=52.175.50.12 bash ~/deploy/provision.sh
```

> Does: updates Ubuntu, adds 2 GB swap, installs nginx, PHP 8.3 with its extensions, MySQL 8, Composer, Node 22,
> certbot, ufw, automatic security updates; turns off SSH passwords; creates the database and its user; installs the
> nginx site, PHP limits, cron jobs, log rotation and the backup script. Takes 5 to 10 minutes.
>
> Expect: it ends with a box showing **the database password, once**. Put it in your password manager now. It is not
> saved anywhere. Lost it? `sudo RESET_DB_PASSWORD=1 SERVER_NAME=52.175.50.12 bash ~/deploy/provision.sh` makes a new one.
>
> If it stops with `$'\r': command not found`, the files got Windows line endings: `sed -i 's/\r$//' ~/deploy/*`,
> then run it again. It is safe to run again at any time.

Check:

```bash
php -v | head -1; node -v; composer --version; mysql --version; sudo ufw status
```

> Expect: PHP 8.3.x, Node v22.x, Composer 2.x, MySQL 8.0.x, and ufw allowing OpenSSH, 80 and 443.

## C. Get the code

The repository is **public** (checked on 3 December 2026), so no key is needed.

**On the server**

```bash
git clone https://github.com/alifaiman3160/CollabSpace.git /var/www/collabspace
cd /var/www/collabspace && git log --oneline -1
```

> Expect: the latest commit you pushed. `/var/www/collabspace` must be empty; provision.sh created it that way.

**If you make the repository private later**, use a read-only deploy key made on the server (never a token).

```bash
ssh-keygen -t ed25519 -C "collabspace-vm" -f ~/.ssh/id_ed25519 -N ""
cat ~/.ssh/id_ed25519.pub
```

On GitHub: repository > **Settings > Deploy keys > Add deploy key**, paste that one line, leave **Allow write access**
unticked. Then on the server:

```bash
ssh -T git@github.com
cd /var/www/collabspace && git remote set-url origin git@github.com:alifaiman3160/CollabSpace.git
```

> Expect: "You've successfully authenticated, but GitHub does not provide shell access." (compare the fingerprint
> with GitHub's published one before typing `yes`).

## D. Create .env and the app key

**On the server**

```bash
cd /var/www/collabspace
cp deploy/env.production.example .env
chmod 640 .env
nano .env
```

Fill in (save with Ctrl+O, Enter, Ctrl+X):

| Setting | Value now |
| --- | --- |
| `APP_URL` | `http://52.175.50.12` |
| `DB_PASSWORD` | the password from step B, inside the quotes |
| `SESSION_SECURE_COOKIE` | `false` (HTTPS comes in part G) |
| `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | your Gmail address and a Google App Password |
| `AI_DRIVER` | `none`, or `groq` with `AI_COMPAT_API_KEY` and `AI_COMPAT_MODEL` |

Leave `APP_KEY=` empty. Then:

```bash
composer install --no-dev --optimize-autoloader --no-interaction
php artisan key:generate --force
grep -c '^APP_KEY=base64:' .env
```

> Expect: "Application key set successfully." and `1`. Do this once only: a new key later signs everyone out.

## E. First deploy

**On the server**

```bash
bash /var/www/collabspace/deploy/deploy.sh
```

> Does: PHP packages, `npm ci` and `npm run build`, folder permissions, a backup, `migrate --force`, the caches,
> PHP-FPM reload. Never seeds.
>
> Expect: it ends with `Done:`, an Environment table showing **production** and **Debug Mode OFF**. Then, from your
> laptop's browser, `http://52.175.50.12` shows the styled sign-in page.

```bash
cd /var/www/collabspace
php artisan migrate:status | tail -3
php artisan mail:test <YOUR_EMAIL>
php artisan ai:ping
```

> Expect: every migration `Ran`; the test email arrives (fix mail before part F if it does not); `ai:ping` says AI is
> off or shows the provider and response time.

## F. The first administrator

**On the server**

```bash
cd /var/www/collabspace && php artisan tinker
```

Paste these three lines (with your values), then type `exit`:

```php
$p = App\Support\TemporaryPassword::generate();
App\Models\User::create(['name' => '<ADMIN_NAME>', 'email' => '<ADMIN_EMAIL>', 'password' => $p, 'role' => 'admin', 'must_change_password' => true, 'is_active' => true]);
echo $p;
```

> Does: creates one administrator with a random temporary password, printed once. CollabSpace forces a new password at
> the first sign-in. Sign in at `http://52.175.50.12` now and change it. Everyone else is created inside the app
> (Administrator > Users); their temporary passwords go out by email.

Never run `php artisan db:seed`, `migrate --seed`, `migrate:fresh` or `migrate:rollback` on this server.

## G. Move to the domain with HTTPS

1. **In Namecheap**: Domain List > your domain > **Manage** > **Advanced DNS**. Delete the parking records (the
   `CNAME www` and `URL Redirect` ones), then **Add new record**: type `A Record`, host `@`, value `52.175.50.12`,
   TTL Automatic. Optional: a second A record, host `www`, same IP.

2. **On my laptop**: wait until the name points to the VM (minutes, sometimes an hour).

```powershell
Resolve-DnsName <DOMAIN> -Type A
```

> Expect: `52.175.50.12`.

3. **On the server**: tell nginx the name, then get the certificate.

```bash
sudo sed -i 's/server_name 52\.175\.50\.12;/server_name <DOMAIN>;/' /etc/nginx/sites-available/collabspace
sudo nginx -t && sudo systemctl reload nginx
sudo certbot --nginx -d <DOMAIN> -m <YOUR_EMAIL> --agree-tos --no-eff-email --redirect
sudo certbot renew --dry-run
```

> Expect: "Successfully deployed certificate", then "all simulated renewals succeeded". (Add `-d www.<DOMAIN>` to the
> certbot line only if you made the `www` record and changed `server_name` to list both names.) Renewal is automatic
> (`systemctl list-timers | grep certbot`). From now on `http://52.175.50.12` no longer answers: that is intended.

4. **On the server**: switch the app to HTTPS.

```bash
cd /var/www/collabspace
sed -i 's#^APP_URL=.*#APP_URL=https://<DOMAIN>#; s#^SESSION_SECURE_COOKIE=.*#SESSION_SECURE_COOKIE=true#' .env
php artisan config:cache
sudo systemctl reload php8.3-fpm
grep -E '^(APP_URL|SESSION_SECURE_COOKIE)=' .env
```

> Expect: the two lines with `https://<DOMAIN>` and `true`. Open `https://<DOMAIN>`: padlock, styled page, sign-in
> works. Everyone must sign in again once.

5. **On the server** (optional, recommended): refuse HTTPS for any other name (for example `https://52.175.50.12`).

```bash
printf 'server {\n    listen 443 ssl default_server;\n    listen [::]:443 ssl default_server;\n    ssl_reject_handshake on;\n}\n' | sudo tee /etc/nginx/sites-available/00-reject-https
sudo ln -sfn /etc/nginx/sites-available/00-reject-https /etc/nginx/sites-enabled/00-reject-https
sudo nginx -t && sudo systemctl reload nginx
```

## H. Smoke test

Run it after the first deploy, again after part G, and after every update. Use test accounts, then deactivate them.

| Done | Check | How |
| --- | --- | --- |
| [ ] | Sign-in page loads, styled, no red errors in the browser console (F12) | Open the site |
| [ ] | Admin sign-in; the forced password change appears the first time | Part F |
| [ ] | Admin creates a lecturer and two students; the emails arrive | Administrator > Users |
| [ ] | Admin creates a subject with a section, gives it to the lecturer, enrols the students | Administrator > Subjects |
| [ ] | Lecturer **Dashboard** and **My Subjects** open (they had the MySQL 8 bug, fixed in `66c8fcf`) | Sign in as the lecturer |
| [ ] | Lecturer forms a group | Groups |
| [ ] | Lecturer uploads a subject file of about 9 MB; a student downloads it and it opens | Subject > Course materials |
| [ ] | Student sends a chat file; a file over 10 MB is refused with the app's message | Group chat |
| [ ] | Student writes a document with a picture and downloads it as PDF | Documents > Download PDF |
| [ ] | Group submits a report PDF; the lecturer opens it | Documents > Submit report |
| [ ] | Contribution report export downloads | Lecturer > Contribution reports > Export |
| [ ] | Scheduler is wired up | `sudo -u www-data php /var/www/collabspace/artisan schedule:list` shows the reminder at 07:00; `journalctl -u cron --since "5 min ago" \| grep schedule:run` shows a run each minute |
| [ ] | Backup works | `sudo /usr/local/sbin/collabspace-backup` prints `Backup OK`; `sudo ls -l /var/backups/collabspace` |
| [ ] | A 404 shows a plain page | Open `/no-such-page` |
| [ ] | Errors show no internals | `curl -s -X POST -H "Accept: application/json" https://<DOMAIN>/dashboard` returns only a short `message`, no `exception` or `trace`; `php artisan config:show app.debug` says `false` |
| [ ] | A real 500 shows no internals (only before people use the site) | `sudo systemctl stop mysql`, reload any page: a plain "Server Error" page; then `sudo systemctl start mysql` |
| [ ] | Secret files are hidden | `curl -sI https://<DOMAIN>/.env \| head -1` gives 403; so do `/.git/config` and `/storage/` |

When something fails, read the logs:

```bash
sudo tail -n 60 /var/www/collabspace/storage/logs/laravel.log
sudo tail -n 40 /var/log/nginx/error.log
sudo journalctl -u php8.3-fpm --since "15 min ago"
```

## I. Updating

**On my laptop**: commit, run the tests, push.

**On the server**

```bash
bash /var/www/collabspace/deploy/deploy.sh
```

> Does: maintenance mode on, `git pull` (fast-forward only), packages, build, backup, migrations, caches, PHP-FPM
> reload, maintenance mode off. Stops at the first error and leaves the site in maintenance mode. Each run is logged in
> `~/collabspace-deploys.log`. Then do the smoke test.

## J. Rollback

**On the server**

1. Find the previous commit.

```bash
tail -n 5 ~/collabspace-deploys.log
```

> Each line reads `<time>  <old> -> <new>  main`. The `<old>` of the last line is where you go back to. deploy.sh also
> printed it at the end ("Roll back with: ...").

2. Deploy that commit.

```bash
bash /var/www/collabspace/deploy/deploy.sh <OLD_COMMIT>
```

3. If the bad update **changed the database** (it ran new migrations), also restore the backup deploy.sh took just
   before migrating (part "Restore a backup" below; the folder is the newest one older than the bad deploy). Anything
   entered after that backup is lost.

4. Later, a plain `bash /var/www/collabspace/deploy/deploy.sh` returns to the latest `main`.

### Restore a backup

**On the server.** This replaces the database and the uploaded files. Check the folder name twice.

```bash
sudo ls -l /var/backups/collabspace
B=/var/backups/collabspace/<BACKUP_FOLDER>
cd /var/www/collabspace
(cd "$B" && sudo sha256sum -c SHA256SUMS)
php artisan down
sudo mysqldump --single-transaction --no-tablespaces --result-file=/var/backups/before-restore.sql collabspace
sudo mysql -e "DROP DATABASE collabspace; CREATE DATABASE collabspace CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
sudo sh -c "gunzip -c '$B/collabspace.sql.gz' | mysql collabspace"
sudo mv storage/app/private "storage/app/private.before-restore.$(date +%s)"
sudo tar -C storage/app -xzf "$B/private.tar.gz"
sudo setfacl -R -m u:www-data:rwX,u:azureuser:rwX storage/app/private
sudo setfacl -dR -m u:www-data:rwX,u:azureuser:rwX storage/app/private
php artisan config:cache
php artisan up
```

> Expect: both checksums `OK`, no errors. Sign in, open a document with a picture and a submitted PDF. When you are
> satisfied, delete `storage/app/private.before-restore.*` and `/var/backups/before-restore.sql`. The database user and
> its privileges are not touched, because they live outside the database.

Copy the backups off the server at least once a week.

**On the server**

```bash
sudo tar -C /var/backups -czf ~/collabspace-backups.tgz collabspace
sudo chown azureuser ~/collabspace-backups.tgz
```

**On my laptop** (the folder must exist, outside the project)

```powershell
scp -i "<KEY_FILE>" azureuser@52.175.50.12:collabspace-backups.tgz "D:\collabspace-backups\vm-$(Get-Date -Format yyyy-MM-dd).tgz"
```

**On the server**: `rm ~/collabspace-backups.tgz`

> Keep these copies private: they hold every user's data. (Do not use `ssh ... > file` in Windows PowerShell 5.1:
> it re-encodes binary output and corrupts the archive.)

## K. Cost control

- **Stop from the Azure portal, not from Ubuntu.** Virtual machines > `<VM_NAME>` > **Stop**, then wait for
  **Stopped (deallocated)**. `sudo shutdown` inside Ubuntu leaves it allocated and **still billed for compute**.
- While deallocated you still pay for the disk and the static public IP (small amounts).
- Nightly backups (02:30) and deadline reminders (07:00) only run while it is on. After starting it again, run
  `sudo /usr/local/sbin/collabspace-backup` and check `https://<DOMAIN>/up`.
- Optional: VM > **Auto-shutdown**. If you use it, move the backup time in `/etc/cron.d/collabspace` to before it.
- Credit: portal search **Education** (Azure for Students) or **Cost Management > Cost analysis**. Add a **Budget**
  with an email alert. Look weekly.

**When the project is finished**

- [ ] Take a final backup and copy it off the server; check it opens.
- [ ] Portal > **Resource groups** > `<RESOURCE_GROUP>` > **Delete resource group** (type its name to confirm). This
  removes the VM, disk, IP, network and NSG together.
- [ ] **All resources** shows nothing left; check cost again a few days later.
- [ ] Remove the Namecheap A record(s).
- [ ] Revoke the Gmail App Password and the Groq key; remove the GitHub deploy key if you made one.
- [ ] Delete participant data and off-server backups on the date you promised them.

## L. Security checklist

Check each before you share the address.

| Done | Item | How to check (on the server) |
| --- | --- | --- |
| [ ] | SSH keys only, no root login | `sudo sshd -T \| grep -Ei '^(passwordauthentication\|kbdinteractiveauthentication\|permitrootlogin) '` shows `no` three times |
| [ ] | SSH open only to you | Azure portal > VM > **Networking**: the port 22 rule's **Source** is your own IP, not Any |
| [ ] | Firewall on, only 22, 80, 443 | `sudo ufw status` |
| [ ] | MySQL not reachable from outside | `sudo ss -ltnp \| grep -E ':3306\|:33060'` shows only `127.0.0.1`; the NSG has no 3306 rule |
| [ ] | No phpMyAdmin or other admin tools | `dpkg -l \| grep -i phpmyadmin` prints nothing |
| [ ] | Debug off | `php artisan config:show app.debug` is `false`; `APP_ENV=production` |
| [ ] | HTTPS and secure cookie | `https://` with padlock; `SESSION_SECURE_COOKIE=true` |
| [ ] | `.env` private | `ls -l /var/www/collabspace/.env` shows `-rw-r----- azureuser www-data` |
| [ ] | No demo accounts | `php artisan tinker --execute='echo App\Models\User::where("email","like","%collabspace.test")->count();'` prints `0` |
| [ ] | Automatic security updates | `cat /etc/apt/apt.conf.d/20auto-upgrades` shows both lines `"1"`; `systemctl is-active unattended-upgrades` |
| [ ] | Reboot after kernel updates | `ls /var/run/reboot-required` exists? then `sudo reboot` at a quiet time |
| [ ] | Backups run and one has been restored once | Part J |
| [ ] | Optional: fail2ban | `sudo apt install -y fail2ban` (its default jail protects SSH); `sudo fail2ban-client status sshd` |
| [ ] | Keys and passwords only in the server `.env` | Not in git, chat, screenshots or the thesis |
