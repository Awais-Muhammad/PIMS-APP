# Deploying to cPanel (PHP + MySQL only - no Python on the server)

Requirements: PHP **8.0+** (8.1/8.2 recommended), MySQL 5.7+/8 or MariaDB 10.3+, HTTPS (AutoSSL / Let's Encrypt), extensions `pdo_mysql`, `mbstring`, `fileinfo`, `zip`, `openssl` (cPanel → *Select PHP Version → Extensions*). `exec()`/`mysqldump` are **not** needed.

## 1. Upload
Run `python scripts/package_server.py` on your PC → `dist/public_html.zip` and `dist/uni_private.zip` (or zip `server/public_html` and `server/uni_private` yourself).

cPanel File Manager:
1. Upload & extract **`uni_private.zip` into your home folder** → `/home/USER/uni_private/` (**outside** `public_html`; it holds code, `.env`, uploads, backups, APKs).
2. Upload & extract **`public_html.zip` into `/home/USER/public_html/`** → you get `api/`, `admin/`, `install/`, `download/`, `_path.php`, `.htaccess`.
3. Make `uni_private/storage` and its sub-folders writable (permissions 755/775 - on most hosts already OK).

Using an add-on domain/subdomain (e.g. `uni.example.com`)? Extract `public_html.zip` into that domain's document root; keep `uni_private` as a sibling of that folder (or inside it - `_path.php` finds `../uni_private`, `../../uni_private`, or `./uni_private`; inside the web root is **not recommended**).

## 2. Database
cPanel → *MySQL® Databases*: create a database, a user with a strong password, and add the user to the database with **ALL PRIVILEGES**. Note the full names (`cpuser_unidb`, `cpuser_uniuser`).

## 3. Install (web installer)
Open `https://YOUR-DOMAIN/install/`. It checks requirements, tests the DB connection, writes `uni_private/.env` (random `APP_KEY`), creates all tables, seeds roles/modules/permissions/grade scale, and creates your **first Super Admin** (you choose the username/password - nothing is pre-set).
Then **delete the `install` folder**. (Alternative: SSH/Terminal: copy `.env.example` to `.env`, `php bin/gen_key.php`, fill DB values, `php bin/migrate.php`, `php bin/create_admin.php admin "Your Name"`.)

Check: `https://YOUR-DOMAIN/api/app/version` shows JSON; `https://YOUR-DOMAIN/admin/` shows the login.

## 4. Cron jobs (cPanel → Cron Jobs)
| When | Command |
|---|---|
| every 5 minutes | `/usr/local/bin/php /home/USER/uni_private/cron/minutely.php` (sends queued push notifications, closes forgotten attendance sessions) |
| daily 02:30 | `/usr/local/bin/php /home/USER/uni_private/cron/daily.php` (database backup, keep 14, purge expired tokens) |

(Use the PHP path cPanel shows; e.g. `/opt/cpanel/ea-php82/root/usr/bin/php`.)

## 5. Large APK uploads
Default PHP limits (often 32-64 MB) may be below your APK size. cPanel → *MultiPHP INI Editor* → raise `upload_max_filesize` and `post_max_size` (e.g. 100M). If the host refuses: upload the APK with File Manager into `uni_private/storage/apk/` and in the admin panel use *APK Versions → Upload* with the `server_file` field = file name.

## 6. Settings to review (Admin panel → System Settings)
QR refresh (default 30 s) and expiry (45 s), late-after minutes, station geofence radius/accuracy, mock-location policy, upload size, minimum attendance %, token lifetimes.

## 7. Security checklist
- HTTPS only (root `.htaccess` redirects; HSTS is sent by the API).
- `uni_private` outside web root; `.env` mode 640; every sub-folder has `.htaccess` deny.
- `APP_KEY` signs JWTs, QR tokens and download links: back it up and never change it after go-live (changing it logs everybody out and invalidates pending download links; printed station QR codes are stored in the database and keep working).
- Passwords: Argon2id (bcrypt fallback). Login lock after 5 failures. Refresh-token reuse revokes the session family.
- Keep an **off-server copy** of backups (Admin → Backups → Download) and of `.env`.
- Delete `install/` after setup.

## 8. Updating the server later
Back up first (Admin → Backups). Upload changed files over the old ones (never overwrite `.env` or `storage/`). If the release contains a new migration file, run `php /home/USER/uni_private/bin/migrate.php` from cPanel *Terminal*, or create a one-time Cron Job with that command and remove it afterwards. Applied migrations are tracked in `schema_migrations` and skipped.

## Troubleshooting
| Problem | Fix |
|---|---|
| API returns 401 for every request | Host strips the Authorization header. `api/.htaccess` already adds the rewrite; on LiteSpeed/CGI also make sure `.htaccess` is read (AllowOverride). |
| 500 error | Look in `uni_private/storage/logs/app-YYYYMMDD.log`; wrong DB credentials or PHP < 8.0 are the usual cause. |
| `server_misconfigured` | `uni_private` not found: it must sit next to `public_html`. |
| Cron not sending push | Check `FCM_SERVICE_ACCOUNT` path and that Firebase Cloud Messaging API (V1) is enabled for the project. |
