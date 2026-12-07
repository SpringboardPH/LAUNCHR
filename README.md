# LAUNCHR

LAUNCHR is an HRMS for small and medium enterprises. It covers employees, attendance, leave, payroll, and related admin settings. The API is Laravel 13. The UI is a React SPA.

Modules, roles, and payroll rules are in [Technical Documentation](docs/TECHNICAL_DOCUMENTATION.md).

## Production: Docker images + `.env`

On the server you need Docker Engine with the Compose plugin, an external MySQL, and a sibling Caddy (or other proxy) on a shared Docker network. You do **not** clone this repo onto the server.

Object storage / CDN (for example DigitalOcean Spaces) is not wired yet. Uploads persist in the Compose volume `php_storage`.

### 1. Create the proxy network (once)

```bash
docker network create proxy
```

Use another name if your Caddy stack already has one. Put that name in `PROXY_NETWORK` below.

### 2. Fetch the deploy bundle

Pick a released tag (example `v1.2.3`) that published images to GHCR. Copy only these two files into an empty directory on the server (for example `/opt/launchr`):

```bash
TAG=v1.2.3
mkdir -p /opt/launchr && cd /opt/launchr
curl -fsSL -o compose.yaml \
  "https://raw.githubusercontent.com/SpringboardPH/LAUNCHR/${TAG}/deploy/compose.yaml"
curl -fsSL -o .env.example \
  "https://raw.githubusercontent.com/SpringboardPH/LAUNCHR/${TAG}/deploy/.env.example"
cp .env.example .env
```

### 3. Fill `.env`

Required:

- `COMPOSE_PROJECT_NAME=launchr` (keeps volume names stable)
- `IMAGE_TAG` = the same release tag (pin a real tag; do not rely on floating `latest` in production)
- `PROXY_NETWORK` = the Docker network Caddy uses
- `APP_KEY` — generate once and keep forever: `echo "base64:$(openssl rand -base64 32)"`. Empty `APP_KEY` makes the containers exit on start.
- `APP_URL`, `FRONTEND_URL`, `SANCTUM_STATEFUL_DOMAINS` = the public HTTPS hostname Caddy serves
- `SESSION_SECURE_COOKIE=true` and `LOG_CHANNEL=stderr` (so cookies stay HTTPS-only and logs show in `docker compose logs`)
- `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` — external MySQL only. Do not leave `DB_HOST` empty.
- If the DB requires TLS, set `MYSQL_ATTR_SSL_CA` to a path **inside** the php container and bind-mount the host CA PEM onto that path
- `MAIL_*` for real email (OTP and password-reset mail need a running queue worker, which this stack starts)

### 4. Log in to GHCR and start

Images are private. Create a GitHub PAT (or use a bot account) with `read:packages`, then:

```bash
echo "$GHCR_TOKEN" | docker login ghcr.io -u YOUR_GITHUB_USER --password-stdin
docker compose pull
docker compose up -d
```

First boot runs a one-shot `migrate` service (`storage:link` + `migrate --force`). It does not seed. Never run `migrate:fresh` or `migrate --seed` against a live company.

This compose file publishes **no host ports**. Reachability is only on `PROXY_NETWORK`.

### 5. Point Caddy at LAUNCHR

Caddy must join the same Docker network (`PROXY_NETWORK`). Proxy to the alias `launchr-web` on port 80.

**Deploying agent contract (required for login throttle and client IP):**

1. Caddy must set `X-Forwarded-For` to the **connecting client** (Caddy’s default `reverse_proxy` does this). Do not forward a browser-supplied spoofed chain unchanged in a way that skips the real client.
2. Attach only Caddy and trusted ops containers to `PROXY_NETWORK`. Untrusted workloads on that network can hit `launchr-web:80` directly and forge `X-Forwarded-For`.
3. LAUNCHR nginx passes Caddy’s `X-Forwarded-For` into PHP. Laravel trusts private/loopback proxies via `TRUSTED_PROXIES` (see `.env.example`). Login rate limits use `Request::ip()` from that header.

```caddy
hr.example.com {
    reverse_proxy launchr-web:80
}
```

Caddy owns 80/443 and TLS. LAUNCHR’s nginx stays internal. This stack publishes no host ports.

Smoke-test from another container on that network:

```bash
docker run --rm --network proxy curlimages/curl:8.5.0 -sfS http://launchr-web/up
```

### 6. Upgrade

Set `IMAGE_TAG` to the new release tag, refresh `compose.yaml` from that tag if it changed, then:

```bash
docker compose pull
docker compose up -d
```

The `migrate` service runs again on recreate (idempotent). Keep `APP_KEY` and the `php_storage` volume.

Scale later with `docker compose up -d --scale php=N` or `--scale queue=N`. Keep **scheduler at 1**.

### 7. Publish path: merge to `main`

Pushing (or merging) to **`main`** runs [Publish Docker images](.github/workflows/docker-publish.yml) and pushes `ghcr.io/springboardph/launchr-web` and `launchr-php` with tags `latest` and `sha-<short>`. Version tags (`v*`) and Actions `workflow_dispatch` still publish as well.

1. Set GHCR package visibility for both packages once (org settings; keep private unless you intend public pulls).
2. Merge the release into `main`. Wait for the workflow to finish green.
3. On the server, set `IMAGE_TAG=latest` (or a `sha-…` / `v…` pin), `docker login ghcr.io`, then `docker compose pull && up -d`.
4. Smoke from `PROXY_NETWORK`: `curl -sfS http://launchr-web/up` must return 200 before pointing DNS/TLS at Caddy.

Merging only to `development` does **not** publish images. `PROXY_NETWORK` isolation is operational policy, not enforced by this compose file. Do not attach untrusted containers to that network.

---

## Local development

### Docker Compose (repo checkout)

For day-to-day work from a clone, use the root compose files and `scripts/compose.sh` (dev bind mounts, optional bundled MySQL when `DB_HOST` is empty, optional `APP_PORT` publish). That path is for developers, not the production server layout above. `scripts/compose.sh` `source`s the root `.env` in the shell, so values containing `$()` are unsafe there.

```bash
cp .env.example .env
# set APP_KEY; leave DB_HOST empty for bundled MySQL, or point at a host DB
APP_PORT=8080 ./scripts/compose.sh up --build
```

`COMPOSE_MODE=prod` still builds local `compose.prod.yaml` images for experiments. Production hosts should use [`deploy/compose.yaml`](deploy/compose.yaml) and GHCR pulls instead.

Legacy host cutover (importing an existing `backend/storage` tree into `php_storage`) remains in [`scripts/import-host-storage.sh`](scripts/import-host-storage.sh). Prefer a fresh external DB + the deploy bundle for new servers.

### Native PHP / Node

Standalone PHP, Node, MySQL, nginx, cron, and supervisor are in [Technical Documentation section 10](docs/TECHNICAL_DOCUMENTATION.md#10-deploying-for-a-new-company). Updating a live standalone host is [section 11](docs/TECHNICAL_DOCUMENTATION.md#11-how-to-update-a-live-standalone-host).

```bash
cd backend && composer run dev
```
