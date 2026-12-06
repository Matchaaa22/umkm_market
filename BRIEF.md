# BRIEF: Deploy UMKM Market to AWS EC2 (Coolify)

## Goal

Containerize the UMKM Market PHP app and deploy it on an AWS EC2 host running Coolify, with persistent uploads and a managed MySQL-compatible database.

## Application Analysis

| Item | Finding |
|---|---|
| Stack | PHP native (PDO), Bootstrap 5 and Chart.js via CDN, no Composer |
| PHP extensions | `pdo_mysql`; `fileinfo` (`mime_content_type`, built in) |
| Database | MariaDB 10.4 (local XAMPP). 10 tables. Deployed as `mariadb:10.11` |
| Uploads | `uploads/products/` (relative path, written by `seller.php`; max 2 MB; JPG/PNG/WEBP) |
| Sessions | PHP default file sessions (single container, no sharing needed) |
| Config | `config.php` hardcoded DB credentials. **Changed** to read env vars, with XAMPP fallbacks |

## Changes Made to the Codebase

1. `config.php` reads `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`. Defaults still work on local XAMPP.
2. `db/init/01-schema.sql` is the schema exported from the working local DB.
3. `seller.php`: CSRF field renamed `csrf_token` to `csrf` (fixes "Permintaan tidak valid" on product forms).

> **Known issue:** `database.sql` is stale. It lacks `product_variants`, `marketing_campaigns`, and `vouchers`, which the code requires. Do not use it for deployment. Use `db/init/01-schema.sql`.

## Deliverables

| File | Purpose |
|---|---|
| `Dockerfile` | `php:8.3-apache` + `pdo_mysql`; writable `uploads/` |
| `docker/php.ini` | Upload limits (4M/8M), errors off, secure session cookies, timezone |
| `docker-compose.yml` | Services `app` and `db`; volumes `uploads_data`, `db_data` |
| `db/init/01-schema.sql` | Schema + seed (admin, `HEMAT10` voucher); runs on first boot only |
| `.env.example` | Variable template. Real values go in `.env` or Coolify |
| `.dockerignore`, `.gitignore` | Exclude secrets, docs, and local uploads from the image/repo |

## Architecture

```
Internet -> Coolify Traefik (TLS, domain) -> app:80 (php-apache)
                                               |-- uploads_data -> /var/www/html/uploads
                                               '-- db:3306 (mariadb) -- db_data -> /var/lib/mysql
```

- `db` has no published port; reachable only on the internal compose network.
- `app` waits for the `db` healthcheck before starting.

## Environment Variables

| Variable | Required | Default | Notes |
|---|---|---|---|
| `DB_NAME` | no | `umkm_market` | |
| `DB_USER` | no | `umkm` | App DB user |
| `DB_PASSWORD` | **yes** | none | Compose fails if unset |
| `DB_ROOT_PASSWORD` | **yes** | none | MariaDB root |

## Deploy Steps (Coolify)

1. Push the repo to GitHub.
2. In Coolify: **New Resource -> Docker Compose** (from Git repository), select this repo and branch `main`.
3. Set variables from `.env.example` under **Environment Variables**. Use strong, unique passwords.
4. Assign a domain to the `app` service on port `80`. Coolify provisions TLS.
5. Deploy. First boot imports the schema into the empty `db_data` volume.
6. Log in as `admin@ummarket.test` / `password` and **change the password immediately**.

Validation: no local Docker run. Coolify builds and starts the stack; read its build and container logs to catch errors.

## Operations

- **Schema init runs once.** Changing `db/init/*.sql` after the first boot has no effect. Apply changes manually or reset `db_data` (this destroys data).
- **Backups:** back up both volumes (`db_data`, `uploads_data`). Use Coolify scheduled backups or `mysqldump`. Uploads are referenced by path in `products.image_url`, so DB and files must stay consistent.
- **Persistence:** redeploys keep volumes. Do not delete volumes in the Coolify UI.
- **Sessions:** file-based inside the container; users are logged out on redeploy. Acceptable for a single instance. Do not scale `app` beyond 1 replica without shared sessions.

## Risks and Notes

- **Default admin password** is public in the repo. Change it on first login.
- **Demo accounts** (`penjual@`, `pembeli@`, ...) exist only in the local DB, not in the seed.
- **CDN dependency:** Bootstrap and Chart.js load from `cdn.jsdelivr.net`; the client needs internet access.
- **QRIS** is a simulation only; no payment gateway or secrets are involved.
- **Not verified:** the image build and compose stack were never run locally (by design). Only the SQL import was tested, against local MariaDB 10.4. First validation happens on the Coolify deploy; report any build or runtime error from its logs.
- **EC2 sizing:** `t3.small` (2 GB) or larger recommended alongside Coolify's own services.
