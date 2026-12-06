# BRIEF: Deploy UMKM Market to AWS EC2 (Coolify)

## Goal

Containerize the UMKM Market PHP app and deploy it on an AWS EC2 host running Coolify, with persistent uploads, a MariaDB database, versioned migrations, and an env-driven admin seed.

## Application Analysis

| Item | Finding |
|---|---|
| Stack | PHP native (PDO), Bootstrap 5 and Chart.js via CDN, no Composer |
| PHP extensions | `pdo_mysql`; `fileinfo` (`mime_content_type`, built in) |
| Database | MariaDB 10.4 locally (XAMPP). 10 app tables. Deployed as `mariadb:10.11` (same SQL behavior; MySQL 8 `ONLY_FULL_GROUP_BY` could break queries) |
| Uploads | `uploads/products/` (relative path, written by `seller.php`; max 2 MB; JPG/PNG/WEBP) |
| Sessions | PHP default file sessions (single container) |
| Config | `config.php` previously hardcoded DB credentials. **Changed** to read env vars, with XAMPP fallbacks |

## Changes Made to the Codebase

1. `config.php` reads `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`. Defaults still work on local XAMPP.
2. `seller.php`: CSRF field renamed `csrf_token` to `csrf` (fixes "Permintaan tidak valid" on product forms).
3. `database.sql` **removed**: it was stale (missing `product_variants`, `marketing_campaigns`, `vouchers`). Replaced by `db/migrations/`.
4. `functions.php`: `verify_csrf()` now rejects a POST when the session has no CSRF token yet. Previously `hash_equals('', '')` let a token-less POST pass (found by the self-check).
5. `account.php` added: logged-in users (all roles) change their password (current password required, min 8 chars, CSRF-protected). Linked from the user name in the navbar (`header.php`).

## Deliverables

| File | Purpose |
|---|---|
| `Dockerfile` | `php:8.3-apache` + `pdo_mysql`; writable `uploads/`; migrations moved outside the web root (`/opt/db`) |
| `docker/entrypoint.sh` | Startup sequence: preflight, Apache/volume checks, migrations (fatal on failure), background self-check, Apache |
| `docker/preflight.php`, `docker/selfcheck.php` | Structured deploy report (see "Deployment log") |
| `docker/php.ini` | Upload limits (4M/8M), errors off, secure session cookies, timezone |
| `docker/apache-app.conf` | No directory listing; no script execution in `uploads/` |
| `docker-compose.yml` | Services `app` and `db`; volumes `uploads_data`, `db_data` |
| `db/migrate.php` | CLI migration runner + admin seed (returns 404 over HTTP) |
| `db/migrations/NNN_name.sql` | Ordered, versioned SQL migrations |
| `db/reset_password.php` | CLI password reset for any user (locked-out admin recovery); 404 over HTTP |
| `account.php` | In-app change-password page |
| `.env.example` | Variable template. Real values go in `.env` or Coolify |
| `.dockerignore`, `.gitignore`, `.gitattributes` | Exclude secrets/docs/uploads; force LF for shell and Docker files |

## Architecture

```
Internet -> Coolify Traefik (TLS, domain) -> app:80 (php-apache)
                                               |-- uploads_data -> /var/www/html/uploads
                                               '-- db:3306 (mariadb) -- db_data -> /var/lib/mysql
Container start: entrypoint -> migrate.php (wait for DB, apply migrations, seed admin) -> apache
```

- `db` has no published port; reachable only on the internal compose network.
- `app` waits for the `db` healthcheck, then `migrate.php` retries the connection for up to 60 s.

## Migrations

- Files live in `db/migrations/`, named `NNN_description.sql` (e.g. `002_add_xyz.sql`), applied in filename order.
- Applied versions are recorded in table `schema_migrations`. Each file runs once.
- Runs automatically on every container start; already-applied files are skipped.
- Format rules: plain SQL, each statement ends with `;` at end of line, no `;` inside string literals.
- Never edit an applied migration. Add a new file instead.
- `001_initial_schema.sql` uses `CREATE TABLE IF NOT EXISTS`, so it is safe on a database that already has the tables.
- Not transactional: MariaDB DDL auto-commits. A failed file may be partially applied; fix forward with a new migration or repair manually.
- Run manually (local XAMPP): `php db/migrate.php` with the env vars below.

## Admin Seed

- `migrate.php` creates an admin user from `ADMIN_EMAIL`, `ADMIN_NAME`, `ADMIN_PASSWORD` (password hashed with `password_hash`).
- Idempotent: if a user with `ADMIN_EMAIL` exists, it is left untouched. Changing the variables later does **not** update the account; change the password in the app instead.
- Validation: valid email, non-empty name, password at least 8 characters. Failure aborts startup.
- Fails if no admin exists and the variables are unset.

## Password Management

- **In app:** click the user name in the navbar -> `account.php` -> change password.
- **Locked out / forgotten (CLI):** in the Coolify terminal of the `app` container:

  ```sh
  NEW_PASSWORD='new-min-8-chars' php /opt/db/reset_password.php user@example.com
  ```

  The password is read from `NEW_PASSWORD` (not argv) to keep it out of process lists. Locally: `php db/reset_password.php <email>`.
- Email-based "forgot password" is not implemented (needs SMTP and a token table).

## Environment Variables

| Variable | Required | Default | Notes |
|---|---|---|---|
| `DB_NAME` | no | `umkm_market` | |
| `DB_USER` | no | `umkm` | App DB user (non-root) |
| `DB_PASSWORD` | **yes** | none | Compose fails if unset |
| `DB_ROOT_PASSWORD` | **yes** | none | MariaDB root |
| `ADMIN_EMAIL` | **yes** | none | Seed admin login email |
| `ADMIN_NAME` | **yes** | none | Seed admin full name |
| `ADMIN_PASSWORD` | **yes** | none | At least 8 characters |

## Coolify Setup Guide

Validation note: the stack was never run with Docker locally. Coolify build and container logs are the first real test; the app prints a structured deploy report (section 7) to make that log easy to verify.

### 0. Prerequisites

| Item | Requirement |
|---|---|
| EC2 | Coolify installed and the server shows **Reachable/Validated**. Elastic IP attached (public IP must not change) |
| Security group | Inbound `22` (SSH, your IP only), `80`, `443` (anywhere). `8000` (Coolify UI) only if you do not serve Coolify on its own domain |
| DNS | `A` record for the app domain (e.g. `shop.example.com`) -> the EC2 Elastic IP. Must resolve before deploy, or TLS issuance fails |
| Git | Repo pushed to GitHub (branch `main`). Private repo: connect the GitHub App or a deploy key in Coolify under **Sources / Keys & Tokens** |
| Secrets | Generate three strong values (see step 3). Never commit them |

### 1. Create the resource

1. **Projects -> (your project) -> + New Resource**.
2. Choose **Public Repository** or **Private Repository (GitHub App / Deploy Key)**; select the server and destination (the default `coolify` network is fine).
3. Repository: this repo, branch `main`.
4. **Build Pack: Docker Compose**. Base Directory `/`. Docker Compose Location `/docker-compose.yml`. Continue.

### 2. Domain

- Open the resource and find the `app` service in the compose view. Set **Domains for app** to `https://shop.example.com:80`.
- The `:80` is the container port Traefik forwards to; visitors still use `https://` on 443. Coolify issues the Let's Encrypt certificate automatically.
- Do **not** set a domain on `db`. It has no published port and is reachable only on the internal network.

### 3. Environment variables

Coolify reads `${VAR}` references from `docker-compose.yml` and lists them under **Environment Variables**. Set all seven:

| Variable | Example | Notes |
|---|---|---|
| `DB_NAME` | `umkm_market` | Optional (has default) |
| `DB_USER` | `umkm` | Optional (has default) |
| `DB_PASSWORD` | random | Required. App DB user password |
| `DB_ROOT_PASSWORD` | random | Required. MariaDB root password |
| `ADMIN_EMAIL` | `admin@yourdomain.com` | Required. Admin login |
| `ADMIN_NAME` | `Your Name` | Required. Admin full name |
| `ADMIN_PASSWORD` | random, 8+ chars | Required. Admin login password |

- Enter values without quotes. Avoid `$` in passwords (compose treats it as interpolation). Generate safe values with:

  ```sh
  openssl rand -base64 24 | tr -d '/+=$'
  ```

- Mark the password variables as secret/hidden if the UI offers it.
- **Set `DB_PASSWORD` and `DB_ROOT_PASSWORD` before the first deploy and do not change them afterwards** (see Troubleshooting: MariaDB applies them only when the data volume is first created).

### 4. Storage

- No manual setup. `uploads_data` and `db_data` are named volumes declared in the compose file; they appear under **Storage** and persist across redeploys.
- Do not delete them in the UI: `db_data` holds all data, `uploads_data` holds all product images.

### 5. Deploy

1. Click **Deploy** and open the deployment logs.
2. Expected sequence: image build -> `db` becomes healthy -> `app` starts and logs:

   ```
   [migrate] applying 001_initial_schema (12 statements)
   [migrate] schema up to date
   [migrate] admin account created
   [migrate] done
   ```

3. Restarts and redeploys log `schema up to date` and `admin seed skipped`, which is normal.
4. Optional: enable **Auto Deploy** (webhook) so a push to `main` redeploys.

### 6. Post-deploy verification

- [ ] `https://shop.example.com` loads with a valid certificate.
- [ ] Log in with `ADMIN_EMAIL` / `ADMIN_PASSWORD`; the admin dashboard opens.
- [ ] Register a seller, add a product with an image; the image displays.
- [ ] Redeploy, then confirm the product and image still exist (volumes persist).
- [ ] `https://shop.example.com/uploads/` returns 403 or 404 (no directory listing).
- [ ] `/Dockerfile`, `/db/migrate.php`, `/docker-compose.yml`, `/.env.example` all return 404.
- [ ] Change the admin password at `account.php` if `ADMIN_PASSWORD` was shared anywhere.

### 7. Deployment log (what to read and what to send back)

Every container start prints a structured report in the `app` runtime log. Lines are `[timestamp] [deploy|migrate] LEVEL message` with levels `PASS`, `FAIL`, `WARN`, `INFO`. No secrets are printed (passwords appear only as "set"; the admin email is masked).

| Stage | Source | What it verifies |
|---|---|---|
| `1/3 PREFLIGHT` | `docker/preflight.php` | commit id, PHP version and extensions, `php.ini` applied, env presence and validity, web root contains no sensitive files, migration files present, TCP reachability of the DB |
| (between 1 and 2) | `docker/entrypoint.sh` | Apache config test, `uploads` is a mounted volume, owner/mode/free disk, writable by `www-data` |
| `2/3 MIGRATE` | `db/migrate.php` | DB server version, user, charset, applied/skipped migrations, admin seed result, table count, users by role |
| `3/3 SELFCHECK` | `docker/selfcheck.php` | HTTP probes from inside the container: home page and DB, login, static asset, auth redirect, CSRF enforcement, sensitive paths return 403/404, no directory listing |

The log starts at `===== DEPLOY REPORT START =====` and ends with `===== DEPLOY REPORT END (overall: READY) =====`. `DEGRADED` means at least one `FAIL`; `FAILED` means migrations failed or Apache never answered (the container exits in the migrations case).

**How to collect (Coolify):**

1. **Build log:** resource -> **Deployments** -> latest deployment -> **Show Debug Logs** (copy everything).
2. **Runtime logs:** resource -> **Logs** tab, select service `app`, then `db`. Copy `app` from `===== DEPLOY REPORT START =====` to `===== DEPLOY REPORT END`. Copy the `db` startup lines too (MariaDB init and "ready for connections").
3. Send the three pieces (build, `app`, `db`) back for analysis. Redact the domain if you prefer; there are no secrets in them.

**Healthy `app` log, condensed:**

```
===== DEPLOY REPORT START =====
===== DEPLOY REPORT: 1/3 PREFLIGHT =====
[..] [deploy] INFO commit=<git sha>
[..] [deploy] PASS php extension pdo_mysql loaded
[..] [deploy] PASS docker/php.ini applied (upload_max_filesize=4M)
[..] [deploy] PASS env ADMIN_EMAIL valid (a***@yourdomain.com)
[..] [deploy] PASS web root must not contain Dockerfile absent
[..] [deploy] PASS tcp db:3306 reachable (..ms)
[..] [deploy] INFO preflight finished: 0 fail, 0 warn
[..] [deploy] PASS apache config: Syntax OK
[..] [deploy] PASS uploads is a mounted volume: /dev/... (ext4)
[..] [deploy] PASS uploads writable by www-data
===== DEPLOY REPORT: 2/3 MIGRATE =====
[..] [migrate] connected: server=10.11.x-MariaDB user=umkm@... db=umkm_market
[..] [migrate] applying 001_initial_schema (12 statements)      (later deploys: "skip ... (already applied)")
[..] [migrate] admin account created                            (later deploys: "admin seed skipped")
[..] [migrate] state: tables=11 migrations_applied=1 pending=0 [001_initial_schema]
===== DEPLOY REPORT: 3/3 SELFCHECK (HTTP, from inside the container) =====
[..] [deploy] PASS ... (16 checks)
[..] [deploy] INFO selfcheck finished: 16/16 passed; preflight fails=0
===== DEPLOY REPORT END (overall: READY) =====
```

Expected and harmless: a `WARN` about `tcp db:3306 not reachable yet` if `db` is slightly slower (the migrate stage retries for 60 s). Apache access-log lines from the self-check (`127.0.0.1 ... GET /Dockerfile 404`) also appear and are expected.

Not covered by the log (check in a browser): the public URL, TLS certificate, and Traefik routing, i.e. the post-deploy checklist in step 6.

### 8. Troubleshooting

| Symptom | Likely cause | Fix |
|---|---|---|
| Deploy fails: `DB_PASSWORD is required` (or another `*_is required`) | Variable not set in Coolify | Add it under Environment Variables and redeploy |
| 502 / Bad Gateway | Domain missing `:80`, or `app` container crashed/unhealthy | Check the domain field; read `app` logs for `[migrate] ERROR` |
| `[migrate] ERROR: no admin exists...` / `ADMIN_EMAIL is not a valid email` / `ADMIN_PASSWORD must be at least 8 characters` | Missing or invalid `ADMIN_*` | Fix the variable and redeploy |
| `[migrate] database not ready (... Access denied ...)` repeating, then abort | `DB_PASSWORD` changed after `db_data` was created | Restore the original value, or `ALTER USER` inside the `db` container, or delete `db_data` (**destroys all data**) |
| `database not ready (... Connection refused / unknown host db)` | `db` not up yet or crashed | Read `db` logs; the runner retries for 60 s |
| `db` container unhealthy | MariaDB init error or `healthcheck.sh` unavailable | Read `db` logs; confirm image `mariadb:10.11` |
| "Gagal menyimpan gambar" on upload | Volume not writable by `www-data` | In the `app` terminal: `chown -R www-data:www-data /var/www/html/uploads` |
| TLS certificate not issued | DNS not pointing at the Elastic IP, or ports 80/443 closed | Fix DNS / security group, then redeploy |

Useful commands in the `app` container terminal:

```sh
php /opt/db/migrate.php                                                   # re-run migrations
NEW_PASSWORD='new-min-8-chars' php /opt/db/reset_password.php user@example.com   # reset a password
```

## Operations

- **Schema changes:** add a new migration file and redeploy.
- **Backups:** both volumes (`db_data`, `uploads_data`) must be backed up together, because uploads are referenced by path in `products.image_url`. Coolify's built-in database backups target standalone database resources and may not cover a database defined in a compose file; verify in the UI. Reliable fallback: scheduled **EBS snapshots** of the EC2 volume (AWS Data Lifecycle Manager), which capture both volumes. Test a restore at least once.
- **Persistence:** redeploys keep volumes. Do not delete volumes in the Coolify UI.
- **Sessions:** file-based inside the container; users are logged out on redeploy. Do not scale `app` beyond 1 replica without shared sessions.

## Risks and Notes

- **No default credentials** ship in the repo; the admin comes only from env.
- **No seed data** besides the admin (the sample voucher `HEMAT10` is gone). Create vouchers through SQL or a new migration if needed.
- **CDN dependency:** Bootstrap and Chart.js load from `cdn.jsdelivr.net`; the client needs internet access.
- **QRIS** is a simulation only; no payment gateway or secrets are involved.
- **Verified (simulated without Docker, PHP built-in server + local MariaDB):** env-based config with a non-root DB user; migration runner on an empty DB, on re-run, and on a copy of the existing local DB; failure cases (no admin env, invalid email, short password, bad DB credentials); admin seed login; change password in app (wrong current, too short, mismatch, same as current, success, no-CSRF 419, old password rejected after change); CLI reset (success, unknown email, short password); seller add-product with upload; buyer cart/checkout with voucher; admin/analytics/campaign pages; `migrate.php` returns 404 over HTTP.
- **Deploy report verified locally:** preflight, migrate report and HTTP self-check ran against a layout mimicking the image: healthy run = READY (16/16); sabotaged run (leaked files, bad admin env, DB unreachable) = FAIL lines as intended.
- **Not verified:** image build, entrypoint, Apache config, volumes, and MariaDB healthcheck were never run (by design). First validation happens on the Coolify deploy; report any build or runtime error from its logs.
- **EC2 sizing:** `t3.small` (2 GB) or larger recommended alongside Coolify's own services.
