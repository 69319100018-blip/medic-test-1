# Medic Shift Log — Neon PostgreSQL (PHP)

The `php-migration` branch uses PHP 8.4 + FrankenPHP and PDO PostgreSQL. The existing Neon schema is reused without migration.

See [README-PHP.md](README-PHP.md) for Vercel Container preview setup, environment variables, local Docker instructions, and the regression checklist.

Configure secrets in Vercel Environment Variables only:

- `DATABASE_URL`
- `JWT_SECRET`
- `ALLOWED_ORIGINS`
- `DISCORD_WEBHOOK_URL`
- `DISCORD_WEBHOOK_FUND_STOCK`
- `DISCORD_WEBHOOK_VEHICLE`

Never commit real environment files or run seed SQL against an existing production database.
