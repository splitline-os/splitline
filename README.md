# Splitline

Self-hosted endurance and health telemetry app backed by a single SQLite database. Packaged as a multi-architecture Docker container with no external database or cache services.

Supports syncing from the **Garmin Connect Personal API** (`GARMIN_KEY`) and importing standalone `.fit`/`.zip` files via CLI or a watched folder (`AUTO_IMPORT_DIR`).

![Splitline overview: health dashboard, 3D wind-colored route map, running best efforts, and cycling power analytics](docs/screenshots/00-hero.png)

> More screenshots in [docs/screenshots](docs/screenshots/README.md).

## Features

- **Daily Health & Recovery**: Sleep stages, HRV, resting heart rate, Body Battery, stress, SpO2, weight, VO2 Max, and training readiness.
- **Training Load, Insights & Recap**: Performance Management Chart (CTL/ATL/TSB), sleep/HRV/weather correlations, and Year in Sport recaps.
- **FIT Telemetry & Comparison**: Local FIT archive caching, second-by-second streams with slice inspection, aerobic decoupling (Pa:Hr / Pw:Hr), efficiency factor, offline Best Efforts, and side-by-side activity comparison.
- **3D Maps, Heatmap & Explorer**: MapLibre GL maps with Mapterhorn 3D terrain and hillshading, GPS route heatmap, and Explorer tiles.
- **Routes & Segments**: Automatic matched route clustering, auto-detected climbs, custom segments with personal leaderboards, and Nominatim place naming.
- **Historical Weather & Wind**: Route-sampled Open-Meteo weather with headwind/crosswind/tailwind breakdowns, wind-colored routes, and wind arrows.
- **Sports & Disciplines**: Hubs for Running, Cycling, Hiking, Walking, Swimming, and Strength & Cardio, discipline reclassification, Eddington numbers, and activity exclusion.
- **Imports, Exports & Backups**: `.fit`/`.zip` folder auto-import, GPX/CSV/JSON/FIT exports, and live SQLite backups.
- **Read-Only MCP Server**: Built-in Model Context Protocol server (Streamable HTTP `/mcp` + stdio) with 12 read tools, 4 data resources, and 6 guided coaching prompts for external AI clients.
- **Units & Themes**: Metric/Imperial units and Light, Dark, or System themes.

## Quick Start

Pre-built `linux/amd64` and `linux/arm64` images are published to `ghcr.io/splitline-os/splitline` (`:latest`, semver tags such as `:1`, `:1.2`, `:1.2.3`, and `:edge` from `main`).

### 1. Download Compose files

```bash
mkdir splitline && cd splitline
curl -fsSLO https://raw.githubusercontent.com/splitline-os/splitline/main/deploy/docker/compose.yaml
curl -fsSLO https://raw.githubusercontent.com/splitline-os/splitline/main/deploy/docker/.env.example
cp .env.example .env
```

### 2. Configure and start

Set `TIMEZONE`, `APP_URL`, and `GARMIN_KEY` (or `AUTO_IMPORT_DIR` for local FIT files) in `.env`, then start the container:

```bash
docker compose up -d
```

Open `http://localhost:8080`. By default, `compose.yaml` binds to loopback only (`127.0.0.1:8080:8080`); for direct LAN access without a reverse proxy, change `ports` to `'8080:8080'`. On startup, Splitline creates `/data/database.sqlite`, runs migrations, and starts background workers and scheduled jobs.

> **Security**: Splitline serves plain HTTP on port `8080` with no built-in authentication or TLS. Restrict access and terminate HTTPS upstream; do not expose port `8080` directly to the internet. See [SECURITY.md](SECURITY.md).

### 3. Backfill history

```bash
docker exec -it splitline php artisan garmin:check
docker exec -it splitline php artisan garmin:sync --backfill
docker exec -it splitline php artisan garmin:sync-streams --queue
docker exec -it splitline php artisan weather:sync --queue
```

Route matching, climb detection, derived metrics, and reverse geocoding run automatically on startup and hourly, or can be queued from Settings.

### Building locally

```bash
cd deploy/docker
cp .env.example .env
docker compose -f compose.yaml -f compose.local.yaml up -d --build
```

## Updating & Backups

### Updating

> **Back up before upgrading:** Migrations run automatically on container startup (`migrate --force`). Take a [live SQLite backup](#live-sqlite-backup) first before pulling a new image.

```bash
docker compose pull
docker compose up -d
```

Migrations and telemetry stream upgrades run automatically on startup. Persistent data lives in `splitline_data` (`/data`) and `splitline_fits` (`/var/www/html/storage/app/private`).

### Live SQLite backup

Download a live SQLite snapshot from **Settings**, or run `.backup` from the CLI (SQLite runs in WAL mode, so do not copy the file directly while running):

```bash
docker exec splitline sqlite3 /data/database.sqlite ".backup '/data/splitline-backup.sqlite'"
docker cp splitline:/data/splitline-backup.sqlite ./splitline-backup-$(date +%F).sqlite
docker exec splitline rm -f /data/splitline-backup.sqlite
```

Back up `splitline_fits` as well to keep cached FIT archives.

## MCP Server (AI Clients)

Splitline includes a built-in **read-only Model Context Protocol (MCP) server** exposing your local endurance, recovery, body-composition, and training-load telemetry to external AI assistants. It runs 100% locally against SQLite with zero mutations and zero external network calls, automatically omits excluded activities, and returns canonical metric/SI units alongside your preferred `unit_system`.

- **Primitives:** 12 read tools, 4 data resources/templates (`splitline://overview`, `splitline://athlete/profile`, `splitline://glossary`, `splitline://activities/{activityId}`), and 6 guided prompts (`correlate-lab-results`, `analyze-lifestyle-experiment`, `build-race-plan`, `review-activity`, `daily-training-guidance`, `weekly-training-brief`) with argument autocompletion.
- **Transports:**
    - **Streamable HTTP (`/mcp`):** Authenticated via `Authorization: Bearer <token>`. Fails closed (`401`) until you set `MCP_TOKEN` in `.env` or generate a token in **Settings → MCP Server**.
    - **Stdio (`mcp:start`):** Runs directly over standard input/output with `docker exec -i splitline php artisan mcp:start splitline` (Docker) or `php artisan mcp:start splitline` (local development).
        - **Local Stdio outside Docker:** When running `php artisan mcp:start splitline` directly on a host (outside the Docker image), set `APP_DEBUG=false` and `LOG_CHANNEL=stderr` so unhandled exceptions do not terminate long-lived stdio sessions and Laravel logs never corrupt `stdout` JSON-RPC frames.
- **Operational notes:**
    - **Rate-limit bookkeeping (`CACHE_STORE=database`):** Under the default SQLite `database` cache store, `throttle:mcp` writes lightweight rate-limit counter rows to the `cache` table on HTTP `/mcp` requests, while all domain telemetry tables remain strictly read-only.
    - **Browser clients & CORS:** `/mcp` includes narrow CORS headers (`config/cors.php`) aligned with `APP_URL`, loopback origins (`localhost`, `127.0.0.1`, `[::1]`), and `MCP_ALLOWED_ORIGINS` (no wildcard `*`, credentials disabled), and exposes `MCP-Session-Id`. MCP Inspector's local proxy also works out of the box.

### Hard-Ceiling Environment Variables

Environment flags act as **hard ceilings** that the unauthenticated `/settings` UI can only restrict further, never loosen:

```dotenv
MCP_ENABLED=true          # Set false to disable all MCP tools, resources, prompts, HTTP, and stdio
MCP_WEB_ENABLED=true      # Set false to lock the /mcp HTTP endpoint OFF (stdio still works)
MCP_TOKEN=                # Optional static Bearer token (locks token rotation/revocation in Settings)
MCP_ALLOWED_ORIGINS=      # Optional comma-separated trusted Origin values (never use *)
MCP_RATE_LIMIT=120        # Max HTTP /mcp requests per minute per client IP
```

Copy-pasteable client JSON snippets and one-time Bearer token generation are available in **Settings → MCP Server**.

### Client Support Matrix

| Client             | Recommended Transport  | Setup Notes                                                                                                                                                                                                                  |
| :----------------- | :--------------------- | :--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Claude Code**    | Streamable HTTP `/mcp` | Configure `mcpServers.splitline` with `"type": "http"`, `url`, and `Authorization: Bearer <TOKEN>` (or use stdio).                                                                                                           |
| **Cursor**         | Streamable HTTP `/mcp` | Configure `mcpServers.splitline` in `.cursor/mcp.json` with `"type": "http"`, `url`, and `Authorization: Bearer <TOKEN>`.                                                                                                    |
| **OpenCode**       | Streamable HTTP `/mcp` | Configure `mcp.splitline` in `opencode.json` with `"type": "remote"`, `url`, `"oauth": false`, and `headers.Authorization`.                                                                                                  |
| **VS Code**        | Streamable HTTP `/mcp` | Configure `servers.splitline` in `.vscode/mcp.json` with `"type": "http"`, `url`, and `headers.Authorization`.                                                                                                               |
| **Claude Desktop** | Docker Stdio / Bridge  | Use `docker exec -i splitline php artisan mcp:start splitline` (Claude Desktop does not support fixed Bearer headers on remote HTTP; alternatively bridge via `mcp-remote` with `--header "Authorization: Bearer <TOKEN>"`). |
| **ChatGPT Web**    | _(Not supported)_      | ChatGPT web connectors require OAuth 2.1 over public HTTPS and are intentionally out of scope.                                                                                                                               |

### Reverse-Proxy Setup for `/mcp`

Splitline's web UI has no built-in login, so `/settings` is only as protected as your reverse proxy or private network. The MCP Bearer token lets `/mcp` bypass interactive forward-auth login flows (Authelia, Authentik, Cloudflare Access, etc.) that MCP clients cannot complete, while keeping `/mcp` authenticated independently over HTTPS.

> **Warning — Keep Port `8080` Isolated in Docker Compose:** Forward-auth does **not** protect `/settings` if Docker publishes `8080:8080` on all host interfaces (`0.0.0.0`), because any client reaching the host on port `8080` directly bypasses your reverse proxy. `deploy/docker/compose.yaml` defaults to loopback-only binding:
>
> - **Host-local proxy (Caddy/Nginx running on the host):** keep the default loopback binding:
>     ```yaml
>     ports:
>         - '127.0.0.1:8080:8080'
>     ```
> - **Containerized proxy on a shared internal Docker network:** remove `ports:` entirely from the `splitline` service and proxy directly to `http://splitline:8080`.

> **Warning — Do Not Place HTTP Basic Auth in Front of `/mcp`:** Basic Auth consumes the HTTP `Authorization` header and breaks `Authorization: Bearer <token>`. Exempt **only `/mcp`** from upstream proxy auth over HTTPS while keeping `/*` (including `/settings`) protected.

Also configure these `.env` variables carefully when serving behind a reverse proxy:

- `APP_URL`: Set to your real public URL (e.g. `https://splitline.example.com`) so Laravel MCP's `ValidateOrigin` middleware matches incoming origins and generates accurate endpoint snippets. Behind a TLS-terminating proxy (e.g. Cloudflare Tunnel/Access, Caddy, Nginx, Traefik, Tailscale Serve), an `https://` `APP_URL` also forces generated links, redirects, and asset preload headers to use `https://` even when the proxy forwards plain HTTP to the container and `TRUSTED_PROXIES` is unset — otherwise browsers block those `http://` URLs as mixed content.
- `TRUSTED_PROXIES`: Set to your reverse proxy IP/CIDR so Laravel trusts `X-Forwarded-*` headers for accurate client IPs and per-IP `throttle:mcp` / `throttle:web-sync` rate limiting tracks real client IPs instead of lumping every client into one shared proxy bucket. **Security warning:** `TRUSTED_PROXIES=*` should **only** be used when the Splitline container is network-isolated behind your reverse proxy; otherwise clients hitting port `8080` directly can spoof `X-Forwarded-For` headers to bypass `throttle:mcp`.
- `MCP_ALLOWED_ORIGINS`: Only list specific trusted origins (comma-separated, e.g. `https://inspector.example.com`). **Security warning:** Setting `MCP_ALLOWED_ORIGINS=*` disables `ValidateOrigin` origin validation completely — never use `*`.

**Caddy example (forward-auth on `/*`, `/mcp` exempted over HTTPS):**

```caddyfile
splitline.example.com {
    @mcp path /mcp
    handle @mcp {
        reverse_proxy splitline:8080
    }

    handle {
        forward_auth authelia:9091 {
            uri /api/authz/forward-auth
            copy_headers Remote-User Remote-Groups
        }
        reverse_proxy splitline:8080
    }
}
```

**Nginx example (auth_request on `/`, `/mcp` exempted over HTTPS):**

```nginx
server {
    listen 443 ssl http2;
    server_name splitline.example.com;

    # Internal forward-auth subrequest (replace proxy_pass with your Authelia/Authentik endpoint)
    location = /_auth {
        internal;
        proxy_pass http://authelia:9091/api/authz/auth-request;
        proxy_pass_request_body off;
        proxy_set_header Content-Length "";
        proxy_set_header X-Original-Method $request_method;
        proxy_set_header X-Original-URL $scheme://$http_host$request_uri;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-Host $http_host;
    }

    location = /mcp {
        auth_request off;
        proxy_pass http://splitline:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_buffering off;
    }

    location / {
        auth_request /_auth;
        proxy_pass http://splitline:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
```

## Artisan Commands

Prefix commands with `docker exec -it splitline` when running in Docker.

| Command                                                                                           | Description                                                                         |
| :------------------------------------------------------------------------------------------------ | :---------------------------------------------------------------------------------- |
| `php artisan garmin:check [--refresh]`                                                            | Verify `GARMIN_KEY` and Garmin Connect Personal API connectivity.                   |
| `php artisan garmin:sync [--days=7]`                                                              | Incremental sync of health summaries and activities (runs every 30 min).            |
| `php artisan garmin:sync --backfill [--from=YYYY-MM-DD] [--until=YYYY-MM-DD]`                     | Resumable history backfill from Garmin.                                             |
| `php artisan garmin:sync-streams [--limit=N] [--activity=ID] [--force] [--redownload] [--queue]`  | Download, cache, and parse FIT streams, GPS routes, and Best Efforts.               |
| `php artisan weather:sync [--limit=N] [--activity=ID] [--force] [--upgrade-only] [--queue]`       | Fetch historical Open-Meteo weather for outdoor activities.                         |
| `php artisan routes:match [--rebuild] [--queue] [--chunk=100]`                                    | Fingerprint outdoor GPS polylines and cluster matched routes (runs hourly).         |
| `php artisan segments:scan [--rebuild] [--queue] [--chunk=50]`                                    | Detect climbs and match personal segments across outdoor streams (runs hourly).     |
| `php artisan activities:compute-derived-metrics [--activity=ID] [--force] [--queue] [--chunk=25]` | Compute aerobic decoupling (Pa:Hr / Pw:Hr), EF, and pacing metrics (runs hourly).   |
| `php artisan activities:reprocess-streams [--queue] [--limit=N] [--force]`                        | Re-parse outdated FIT streams from cached archives after telemetry upgrades.        |
| `php artisan geocode:sync [--queue] [--limit=50] [--force]`                                       | Reverse-geocode routes, segments, and activities missing place names (runs hourly). |
| `php artisan import:fit <paths...>`                                                               | Import standalone `.fit` or `.zip` files or directories.                            |
| `php artisan import:scan [--dir=PATH] [--mode=keep\|archive] [--no-age-check]`                    | Scan `AUTO_IMPORT_DIR` for new `.fit` and `.zip` files (runs every 5 min).          |
| `php artisan mcp:start splitline`                                                                 | Start the read-only Splitline MCP server over stdio (use `docker exec -i`).         |
| `php artisan demo:seed [--database=PATH] [--force] [--days=730]`                                  | Build an isolated synthetic SQLite demo database.                                   |

## Configuration

All variables are optional unless you want to override defaults. Set `GARMIN_KEY` for Garmin syncing or `AUTO_IMPORT_DIR` for folder auto-import.

| Variable                           | Default                               | Description                                                                                                        |
| :--------------------------------- | :------------------------------------ | :----------------------------------------------------------------------------------------------------------------- |
| `APP_URL`                          | `http://localhost:8080`               | Public URL of your instance (`https://...` behind TLS termination).                                                |
| `APP_KEY`                          | _(auto-generated)_                    | Laravel encryption key; persisted to `/data/.app_key` if omitted.                                                  |
| `TIMEZONE`                         | `UTC`                                 | IANA timezone for dates, streaks, and daily rollups (falls back to `TZ`).                                          |
| `DEFAULT_UNITS`                    | `metric`                              | Initial unit system (`metric` or `imperial`); overridable in Settings.                                             |
| `DEFAULT_SPORTS_MODE`              | `auto`                                | Initial Sports & Disciplines navigation mode (`auto` or `custom`).                                                 |
| `GARMIN_KEY`                       | _(empty)_                             | Garmin Connect Personal API key.                                                                                   |
| `GARMIN_AUTO_SYNC_STREAMS`         | `true`                                | Auto-queue FIT stream downloads for newly synced activities (caches archives in `splitline_fits`).                 |
| `TRUSTED_PROXIES`                  | _(empty)_                             | Reverse proxy IP/CIDR list for forwarded headers (only use `*` when port `8080` is network-isolated).              |
| `SESSION_SECURE_COOKIE`            | _(auto: `true` on HTTPS)_             | Auto-enabled when `APP_URL` starts with `https://` or on HTTPS requests; set `true` or `false` to override.        |
| `SECURITY_FRAME_OPTIONS`           | `SAMEORIGIN`                          | `X-Frame-Options` response header (`SAMEORIGIN`, `DENY`, or `none` to allow dashboard iframe embedding).           |
| `LOG_CHANNEL`                      | `stderr` _(Docker)_ / `stack` _(dev)_ | Log destination (`stderr` for `docker logs`).                                                                      |
| `DB_DATABASE`                      | `/data/database.sqlite` _(Docker)_    | SQLite database file path.                                                                                         |
| `DB_SQLITE_JOURNAL_MODE`           | `WAL` _(Docker)_                      | SQLite journal mode.                                                                                               |
| `DB_SQLITE_BUSY_TIMEOUT`           | `5000` _(Docker)_                     | SQLite busy timeout in milliseconds.                                                                               |
| `OPEN_METEO_ENABLED`               | `true`                                | Enable historical activity weather lookups.                                                                        |
| `OPEN_METEO_AUTO_SYNC`             | `true`                                | Auto-queue weather lookups for newly synced outdoor activities.                                                    |
| `NOMINATIM_ENABLED`                | `true`                                | Enable reverse geocoding for routes, segments, and activities missing `location_name`.                             |
| `NOMINATIM_AUTO_SYNC`              | `true`                                | Auto-queue reverse geocoding in the background.                                                                    |
| `NOMINATIM_BASE_URL`               | `https://nominatim.openstreetmap.org` | Nominatim endpoint URL (set to a self-hosted instance to lift public rate limits).                                 |
| `NOMINATIM_RATE_LIMIT_MS`          | `1100`                                | Minimum ms between Nominatim requests (enforces >=1000ms on the public OSMF host; `0` for self-hosted).            |
| `NOMINATIM_USER_AGENT`             | _(Splitline/version)_                 | Custom HTTP `User-Agent` header.                                                                                   |
| `NOMINATIM_REFERER`                | _(empty)_                             | Optional HTTP `Referer` header sent to Nominatim.                                                                  |
| `NOMINATIM_EMAIL`                  | _(empty)_                             | Contact email for Nominatim; recommended on the public OSMF endpoint per their usage policy.                       |
| `NOMINATIM_TIMEOUT`                | `15`                                  | HTTP timeout in seconds for Nominatim requests.                                                                    |
| `NOMINATIM_MAX_RETRIES`            | `2`                                   | Max retry attempts for transient connection/5xx errors.                                                            |
| `NOMINATIM_NEGATIVE_CACHE_DAYS`    | `30`                                  | Days to cache unresolved coordinates before retrying.                                                              |
| `NOMINATIM_RETRY_FAILED_DAYS`      | `7`                                   | Days before retrying a failed place lookup.                                                                        |
| `MAPS_ENABLED`                     | `true`                                | Master switch for external map tiles and 3D/hillshade terrain (`false` plots routes & profiles locally only).      |
| `MAP_TILES_ENABLED`                | _(inherits `MAPS_ENABLED`)_           | Enable basemap vector tiles independently of terrain.                                                              |
| `MAP_TERRAIN_ENABLED`              | _(inherits `MAPS_ENABLED`)_           | Enable DEM hillshading and 3D terrain independently of basemap tiles.                                              |
| `MAP_STYLE_LIGHT_URL`              | OpenFreeMap Positron                  | MapLibre light style JSON URL (override for self-hosted vector tiles).                                             |
| `MAP_STYLE_DARK_URL`               | OpenFreeMap Dark                      | MapLibre dark style JSON URL (override for self-hosted vector tiles).                                              |
| `MAP_TERRAIN_TILEJSON_URL`         | Mapterhorn TileJSON                   | Raster-DEM TileJSON URL for hillshade and 3D terrain (override for self-hosted DEM tiles).                         |
| `AUTO_IMPORT_DIR`                  | _(empty)_                             | Drop folder scanned every 5 minutes for `.fit` and `.zip` files (e.g., `/data/imports`).                           |
| `AUTO_IMPORT_MODE`                 | `keep`                                | `keep` (deduplicates via inner-FIT SHA-256) or `archive` (moves to `processed/` or `failed/`).                     |
| `AUTO_IMPORT_MIN_FILE_AGE_SECONDS` | `5`                                   | Minimum file age in seconds before importing; files must also be unchanged across scans, and symlinks are skipped. |
| `MCP_ENABLED`                      | `true`                                | Hard-ceiling master switch for the read-only MCP server (tools, resources, prompts, HTTP, and stdio).              |
| `MCP_WEB_ENABLED`                  | `true`                                | Hard-ceiling switch for the Streamable HTTP `/mcp` endpoint (`false` locks it OFF in Settings; stdio unaffected).  |
| `MCP_TOKEN`                        | _(empty)_                             | Optional static Bearer token for `/mcp` (overrides and locks token management in Settings; recommend >= 32 chars). |
| `MCP_ALLOWED_ORIGINS`              | _(empty)_                             | Comma-separated extra `Origin` values allowed by `ValidateOrigin` (never `*`, which disables origin validation).   |
| `MCP_RATE_LIMIT`                   | `120`                                 | Maximum `/mcp` HTTP requests per minute per client IP (`throttle:mcp`).                                            |

### Purely Offline Mode

To run Splitline with zero outbound network calls (local FIT imports + local route/heatmap/profile plotting), leave `GARMIN_KEY` unset and disable external services in `.env`:

```dotenv
GARMIN_KEY=
OPEN_METEO_ENABLED=false
NOMINATIM_ENABLED=false
MAPS_ENABLED=false
```

## Development

See [CONTRIBUTING.md](CONTRIBUTING.md) for local setup, CI checks, and contribution guidelines.

## Attribution & Disclaimer

- **Weather**: [Open-Meteo.com](https://open-meteo.com/), licensed under [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/).
- **Maps & Terrain**: [OpenFreeMap](https://openfreemap.org/) vector tiles, [OpenStreetMap](https://www.openstreetmap.org/copyright) data, and [Mapterhorn](https://mapterhorn.com/) elevation tiles.
- **Geocoding**: [OpenStreetMap Nominatim](https://nominatim.openstreetmap.org/), place names © OpenStreetMap contributors ([ODbL](https://www.openstreetmap.org/copyright)).
- **Disclaimer**: Splitline is an independent open-source project and is not affiliated with, endorsed by, or sponsored by Garmin Ltd. or its subsidiaries. Garmin and Garmin Connect are trademarks of Garmin Ltd. or its subsidiaries.

## License

Licensed under the [MIT License](LICENSE).
