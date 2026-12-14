# Local deployment at the Barangay Happy Hallow hall

These steps install the RBIM census system on a Windows PC at the barangay hall. Once installed it runs **fully offline**. It uses no Laravel Cloud, Redis, queue worker, mail server or CDN.

There are two machines:

- **Build PC:** a PC with internet. It downloads the PHP packages and builds the screens.
- **Hall PC:** the PC at the hall. It runs MySQL and the app, and needs no internet.

---

## 1. What the hall PC needs

| Software | Version | Notes |
|---|---|---|
| PHP | 8.3 or newer (64-bit) | XAMPP's PHP is fine. |
| MySQL | 8.0 or newer | MariaDB is **not** supported: the database uses the `utf8mb4_0900_ai_ci` collation. |

Enable these extensions in `php.ini` by removing the leading `;`:

```
extension=fileinfo
extension=gd
extension=intl
extension=mbstring
extension=openssl
extension=pdo_mysql
extension=zip
```

Also set these in `php.ini`. Large backups and Excel exports need them.

```
memory_limit = 512M
max_execution_time = 180
upload_max_filesize = 64M
post_max_size = 64M
```

Node.js and Composer are **not** needed on the hall PC.

---

## 2. Prepare the bundle (on the build PC)

From the project folder (branch `deployment/happy-hallow`):

```bash
composer install --no-dev --optimize-autoloader
npm ci
npm run build
```

Copy the whole project folder to the hall PC, for example to `C:\rbim`. The copy must include:

- `vendor\`: PHP packages.
- `public\build\`: the built screens. The web font is bundled here.
- Everything else in the folder.

You can leave out `node_modules\`, `.git\` and `tests\`.

---

## 3. Create the database (hall PC)

> **If the hall already has the old system running, do section 4 instead.** It keeps the hall's newest records.

For a fresh installation, run this in a terminal from `C:\rbim`:

```bat
mysql -u root -p -e "CREATE DATABASE brgy_rbim CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;"
mysql -u root -p brgy_rbim < database\brgy_hall_deployment.sql
```

`database/brgy_hall_deployment.sql` is `database/brgy_defense.sql` with `database/scripts/01_defense_to_hall_deployment.sql` already applied. It contains:

- 1,292 residents and 324 households;
- the 3 user accounts and 8 personnel;
- the PSGC place lists;
- the new tables and settings this version needs.

---

## 4. Upgrade the hall's existing data (old system → this version)

Use this when the hall is running the **old** system, the one with the `database/brgy_deployment.sql` schema, and has records newer than our dumps.

1. **Back up the live database first, and keep the file somewhere safe (a USB drive):**
   ```bat
   mysqldump -u root -p --routines --triggers brgy_rbim > C:\rbim-backup\hall_before_upgrade.sql
   ```
   Replace `brgy_rbim` with the live database's name if it differs.

2. **Load that backup into a separate database called `brgy_old`.** This is the source; it is only read.
   ```bat
   mysql -u root -p -e "CREATE DATABASE brgy_old CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;"
   mysql -u root -p brgy_old < C:\rbim-backup\hall_before_upgrade.sql
   ```

3. **Create the new database.** Use a new name so the live one stays untouched until you switch over.
   ```bat
   mysql -u root -p -e "CREATE DATABASE brgy_rbim_v2 CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;"
   mysql -u root -p brgy_rbim_v2 < database\brgy_hall_deployment.sql
   ```

4. **Copy the hall's records across:**
   ```bat
   mysql -u root -p -t brgy_rbim_v2 < database\scripts\00_upgrade_from_brgy_deployment.sql
   ```

   **Pre-flight checks.** The script checks first and **stops without changing anything** if a record cannot be carried over. The message names the problem and the fix, for example a household without a head, or a certificate purpose longer than 100 characters. Fix it in the old system, back up again, and repeat from step 2.

   **The copy itself.** The script works in one transaction. Every table the two versions share is replaced with the hall's rows. Columns that changed shape are converted:
   - suffix text → the suffix list;
   - birthplace text → the PSGC lists;
   - death and low-income details → their own tables;
   - solo-parent signatories → Barangay Personnel;
   - skills training text → its own list.

   **Settings.** The hall's values are kept. New settings, such as the low-income threshold, keep their defaults.

   **At the end** the script prints old and new row counts for every table, and the two numbers should match on every line. It also prints **warnings** for values it could not match, such as a birthplace that is not in the PSGC list. Those rows are copied with that field blank.

5. **Point the app at the new database:** set `DB_DATABASE=brgy_rbim_v2` in `.env` (section 5).

6. Open the app and check a few residents and households. Keep `brgy_old` and the backup file until the hall is satisfied.

Tested against `database/brgy_deployment.sql`: every table's count matched. The result is identical to `brgy_defense.sql`, plus one restored birthplace (resident 1292, Baguio / Benguet / Philippines). The defense dump had lost that birthplace.

---

## 5. Configure the app (hall PC)

In `C:\rbim`, copy `.env.example` to `.env` and set:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=http://localhost:8000
APP_TIMEZONE=Asia/Manila

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=brgy_rbim          # or brgy_rbim_v2 after an upgrade
DB_USERNAME=root
DB_PASSWORD=<the MySQL password>

SESSION_DRIVER=file
CACHE_STORE=file
QUEUE_CONNECTION=sync
MAIL_MAILER=log
FILESYSTEM_DISK=local

# Every address people type in the browser, with its port.
SANCTUM_STATEFUL_DOMAINS=localhost,localhost:8000,127.0.0.1,127.0.0.1:8000
```

If other PCs on the hall network will use the system:

- add the hall PC's LAN address to `SANCTUM_STATEFUL_DOMAINS`, for example `192.168.1.10:8000`;
- set `APP_URL` to that address.

Then run:

```bat
php artisan key:generate
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

> `key:generate` is needed **once**. Do not run it again later: database backups are signed with this key, and the Restore page only accepts backups signed with the current key.

> After any change to `.env`, run `php artisan config:cache` again.

---

## 6. Run it

Make a `start-rbim.bat` in `C:\rbim`:

```bat
@echo off
cd /d C:\rbim
php artisan serve --host=0.0.0.0 --port=8000
```

- Double-click it and open **http://localhost:8000** (or `http://<hall PC IP>:8000` from another PC).
- Keep the window open while the system is in use.
- Put a shortcut to the `.bat` in the Startup folder (`shell:startup`) to start it automatically.

Log in with the existing accounts (ellen, laila, deborah).

---

## 7. Daily job: transients become migrants

The system re-classifies transients who have stayed 6 months as migrants, which feeds the dashboard's "Transient promoted to Migrant" notice. Laravel's scheduler runs this daily at 00:05, but only if something calls the scheduler.

In **Windows Task Scheduler**, create a task:

- **Program:** `C:\path\to\php.exe`
- **Arguments:** `artisan schedule:run`
- **Start in:** `C:\rbim`
- **Triggers:**
  - *Daily*, repeating every 1 minute for 1 day.
  - *At log on*, so it catches up if the PC was off at midnight.

If you prefer a single daily run, use the arguments `artisan rbim:promote-transients` with a daily trigger plus an at-log-on trigger.

---

## 8. Backups

Use **Settings → Database Backup** in the app (SQL, Excel or PDF). It needs no `mysqldump`.

For a full copy outside the app, run:

```bat
mysqldump -u root -p --routines --triggers brgy_rbim > D:\backups\rbim_YYYYMMDD.sql
```

---

## 9. Updating the code later

1. Copy the new code over `C:\rbim`, keeping `.env` and `storage\`.
2. Run:
   ```bat
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
3. Run any new script under `database\scripts\` in number order, **after taking a backup**.

---

## Troubleshooting

| Symptom | Fix |
|---|---|
| Login page reloads, or "CSRF token mismatch" | Add the exact address and port from the browser bar to `SANCTUM_STATEFUL_DOMAINS`, then run `php artisan config:cache`. |
| "Unknown collation utf8mb4_0900_ai_ci" | The server is MariaDB or MySQL 5.7. Install MySQL 8. |
| Blank page | `public\build` is missing. Copy it from the build PC. |
| Report PDF says "too many records" | Narrow the filters, or download Excel/CSV. PDF is meant for short lists. |
| Errors | See `storage\logs\laravel.log`. |
