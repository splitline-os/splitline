# Security Policy

## Reporting a Vulnerability

Report security vulnerabilities privately via [GitHub Security Advisories](https://github.com/splitline-os/splitline/security/advisories/new) rather than opening a public issue. Include steps to reproduce, affected versions or commits, and potential impact.

## Deployment Security

Splitline stores sensitive biometrics and GNSS routes that can reveal home and workplace locations. When self-hosting, you are responsible for securing access to your instance:

- **Authentication & TLS**: Splitline has no built-in login and serves plain HTTP on port `8080`. Never expose port `8080` directly to the public internet; restrict access and terminate HTTPS upstream. `deploy/docker/compose.yaml` defaults to loopback-only binding (`127.0.0.1:8080:8080`) so a host-local reverse proxy is the only way in; for a containerized proxy on a shared internal Docker network, remove `ports:` entirely and proxy to `http://splitline:8080`.
- **Reverse proxy headers**: When serving behind HTTPS termination (e.g. Cloudflare Tunnel/Access, Caddy, Nginx, Traefik, Tailscale Serve), set `APP_URL` (using `https://`) and `TRUSTED_PROXIES` in `.env` (`SESSION_SECURE_COOKIE` enables automatically when `APP_URL` starts with `https://` or on HTTPS requests, and can be overridden explicitly with `true`/`false`). An `https://` `APP_URL` also forces generated links, redirects, and asset preload headers to use `https://` even when the proxy forwards plain HTTP and `TRUSTED_PROXIES` is unset. Still configure `TRUSTED_PROXIES` with your proxy's specific IP/CIDR so Laravel trusts `X-Forwarded-*` headers for accurate client IPs and per-IP `throttle:mcp` / `throttle:web-sync` rate limiting; **only** use `TRUSTED_PROXIES=*` when the Splitline container is network-isolated behind your reverse proxy (otherwise clients able to reach port `8080` directly can spoof `X-Forwarded-For` headers to bypass `throttle:mcp`):

```dotenv
APP_URL=https://splitline.example.com
# Prefer your proxy IP/CIDR (e.g. 172.18.0.0/16 or 127.0.0.1); only use * when port 8080 is network-isolated
TRUSTED_PROXIES=127.0.0.1
```

- **Secrets**: Keep `GARMIN_KEY` in a host `.env` (`chmod 600 .env`) or secret manager; never commit it or bake it into an image. Keep `/data/.app_key` (`0600`) private and back it up alongside your database.
- **Backups**: Encrypt offsite backups of `splitline_data` (`/data/database.sqlite`) and `splitline_fits` (`/var/www/html/storage/app/private`).
- **Updates**: Keep your container image updated for OS, runtime, and dependency security patches.

## MCP Server Security

Splitline's built-in MCP server is strictly **read-only** (zero data mutations and zero outbound network calls), but exposes sensitive health and activity telemetry and follows a defense-in-depth model:

- **Web UI vs. `/mcp` Boundary & Port Isolation**: Because Splitline's web UI has no built-in login, `/settings` (including UI token management) is only as protected as the upstream reverse proxy or private network in front of Splitline. Never expose the web UI without upstream authentication. `deploy/docker/compose.yaml` defaults to loopback (`127.0.0.1:8080:8080`) for host-local proxies — do not change it to `8080:8080` on `0.0.0.0` alongside forward-auth, and for a containerized proxy on a shared internal Docker network remove `ports:` entirely. In contrast, the Streamable HTTP `/mcp` endpoint enforces its own Bearer token authentication (`Authorization: Bearer <token>`) and **fails closed** (`401 Unauthorized`) whenever no token is configured (and returns `404` when disabled).
- **SHA-256 Token Hashing & One-Time Reveal**: Stored tokens generated in Settings (`spl_...`) are persisted in `app_settings` **only** as a SHA-256 hash plus a masked last-4 preview (`spl_••••xxxx`), so database read access does not reveal plaintext tokens and rotating `APP_KEY` never invalidates tokens. On generation or rotation, the one-time plaintext reveal is delivered via an encrypted, short-lived session payload consumed only on `/settings` with `Cache-Control: no-store` response headers. When `MCP_TOKEN` is set in `.env`, it takes precedence, locks UI token rotation/revocation, and is compared using constant-time SHA-256 `hash_equals` (use a high-entropy secret of at least 32 characters).
- **Environment Hard Ceilings**: `MCP_ENABLED` and `MCP_WEB_ENABLED` act as hard ceilings. Setting `MCP_ENABLED=false` or `MCP_WEB_ENABLED=false` in `.env` cannot be overridden or loosened from `/settings`.
- **Origin Validation (`ValidateOrigin`)**: `/mcp` validates browser `Origin` headers against `localhost`, `127.0.0.1`, `[::1]`, `APP_URL`, and any comma-separated origins listed in `MCP_ALLOWED_ORIGINS`. Set `APP_URL` to your real HTTPS origin and only list specific trusted origins. **Never set `MCP_ALLOWED_ORIGINS=*`** — a wildcard disables `ValidateOrigin` origin validation completely.
- **Rate Limiting**: `/mcp` is protected by the `throttle:mcp` rate limiter (`MCP_RATE_LIMIT`, default `120` requests/minute per IP). Configure `TRUSTED_PROXIES` behind a reverse proxy so each client receives its own IP bucket. **Warning:** Only set `TRUSTED_PROXIES=*` when the Splitline container is network-isolated behind your reverse proxy; if clients can reach port `8080` directly, they can spoof `X-Forwarded-For` headers to bypass `throttle:mcp`.
- **Do Not Place HTTP Basic Auth in Front of `/mcp`**: HTTP Basic Auth consumes the `Authorization` header and breaks `Authorization: Bearer <token>`. When using a reverse proxy with forward-auth (Authelia, Authentik, Cloudflare Access, etc.), isolate port `8080` (loopback or internal Docker network without published `ports:`), protect `/*` (including `/settings`), and exempt **only `/mcp`** over HTTPS.
