# Running LT-VRM with Docker

The Compose stack runs three containers:

| Service | What it does |
|---|---|
| `db` | MariaDB 11.4, data on the `db-data` volume |
| `app` | PHP 8.3 + Apache. On start it installs the database (first run) or applies pending migrations |
| `scheduler` | Recomputes every vendor's risk score once a day, because scores change with time alone (assessments age, documents and contracts expire) |

## First start

1. Copy the settings file:
   ```bash
   cp .env.example .env
   chmod 600 .env
   ```
2. Fill in `.env`:
   - `VRM_DB_PASSWORD` and `MARIADB_ROOT_PASSWORD`: generate each with `openssl rand -base64 24`
   - `VRM_ADMIN_EMAIL` and `VRM_ADMIN_PASSWORD` (10+ characters): the first admin account
   - `VRM_DEMO_DATA=1` if you want the 52-vendor demo dataset
3. Start it:
   ```bash
   docker compose up -d --build
   ```
4. Open http://localhost:8080 and sign in with the admin account.
5. Remove `VRM_ADMIN_PASSWORD` from `.env` once you can sign in. It is only read on the first install.

## Upgrading

```bash
git pull
docker compose up -d --build
```

The app container applies database migrations on start (`bin/install.php` is idempotent) and recomputes scores after a migration.

## Exposing it beyond your machine

The app listens on `127.0.0.1:8080` only. Before other people or vendors use it:

1. Put a TLS reverse proxy in front (Caddy, Traefik, nginx, Nginx Proxy Manager).
2. Set `VRM_APP_URL` to the public `https://` address, so emailed portal links are right.
3. Set `VRM_BIND=0.0.0.0` only if the proxy runs on another host.

The vendor portal (`portal.php`) must be reachable by vendors. Everything else can stay internal.

## Backups

```bash
# Database
docker compose exec db sh -c 'mariadb-dump -uroot -p"$MARIADB_ROOT_PASSWORD" lt_vrm' > lt-vrm-$(date +%F).sql
# Uploaded evidence and documents
docker run --rm -v lt-vrm_uploads:/u -v "$PWD":/b alpine tar czf /b/uploads-$(date +%F).tar.gz -C /u .
```

## What the image blocks

Apache denies `/bin`, `/database`, `/install`, `/uploads`, `/docs`, `config.php`, `.env*` and Markdown files. The web installer is replaced by `bin/install.php`. Uploads are only served through the permission-checked `index.php?p=download`.

## Command-line scripts

```bash
docker compose exec app php bin/recompute.php   # recompute all scores now
docker compose exec app php bin/install.php     # install or migrate (runs on every start)
```

On XAMPP, schedule `php bin/recompute.php` daily with cron or Task Scheduler.
