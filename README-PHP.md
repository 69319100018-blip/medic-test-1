# Medic Shift Log — PHP migration preview

This branch ports the application backend from Node.js to PHP 8.4 + FrankenPHP. The existing browser UI remains HTML/CSS/JavaScript, because PHP runs on the server and cannot replace browser interaction or animation code.

## What changes

- `api/index.php` replaces the Node.js serverless API and preserves the `/api/*` contract used by `js/api-client.js`.
- PDO PostgreSQL connects to the existing Neon database. The existing `schema.sql` remains unchanged; no migration or seed is required.
- PHP `password_verify()` supports the current bcrypt hashes. JWT remains HS256 with the same claims and 12-hour expiry. The token subject identifies the user, while role and permission flags are reloaded from PostgreSQL on each authenticated request so role changes and account removal take effect immediately. Keep the existing `JWT_SECRET` during migration testing so current tokens can still validate.
- Discord webhook environment variable names remain compatible.

- Forced check-out requires current monitoring/admin permission even when a caller forges the request payload. The API also rejects self-demotion from admin using normalized boolean input.
- `Dockerfile.vercel` builds a PHP 8.4 FrankenPHP container for Vercel's Container runtime. `Caddyfile` serves the current static frontend and routes API requests to PHP.

## Environment variables

Set these in Vercel Project Settings, **Preview** environment for this branch:

- `DATABASE_URL` — ideally a Neon branch/test database for preview writes.
- `JWT_SECRET` — use the same value as the current app during compatibility testing; do not paste it into Git or chat.
- `ALLOWED_ORIGINS` — include the exact preview origin only if cross-origin requests are used.
- `DISCORD_WEBHOOK_URL`, `DISCORD_WEBHOOK_FUND_STOCK`, `DISCORD_WEBHOOK_VEHICLE` — copy existing values only if notification tests should be run; otherwise leave them unset in Preview to avoid sending test notifications to live channels.

Do not run write tests against the production database. Do not re-run `schema.sql` against production.

## Local run

Requires Docker and a test Neon database:

```bash
cp php.env.example .env.local
# Fill .env.local with test credentials. Never commit it.
docker build -f Dockerfile.vercel -t medic-shift-log-php .
docker run --rm --env-file .env.local -p 8080:80 medic-shift-log-php
```

Check health:

```bash
curl -i http://localhost:8080/health
curl -i http://localhost:8080/api/health
```

## Vercel Preview

1. Keep the branch `php-migration` separate from `main`.
2. Configure Preview environment variables. Do not change Production variables or the Production branch.
3. Vercel detects `Dockerfile.vercel`, builds the container and routes the deployment to it. Confirm the Container build preset if the dashboard requests it.
4. Check `/health` and `/api/health`, then test login, profile, shifts, role enforcement, funds, stock, vehicles, doctors, security routes, and notification behavior using test data.
5. Only merge or promote after regression tests and explicit approval.

## Operational notes

- Vercel container instances are stateless and can scale to zero; durable data belongs in Neon, not the local filesystem.
- Login throttling in this preview is per container instance. For stronger global rate limiting, use a shared Postgres/Redis limiter or an edge WAF.
- IP geolocation is approximate (usually city/region), not a precise physical address.
- This is a migration preview. It does not alter Production.
