# Catch

Catch is a personal capture inbox built with PHP 8.2+, Fat-Free Framework, server-rendered HTML, and a progressively enhanced PWA. PHP's GD extension with WebP support is required for locally stored link previews.

## Local setup

1. Point the web server document root at `public/`.
2. Copy `config/config.example.ini` to `config/config.ini`.
3. Add the remote MariaDB/MySQL credentials.
4. Register a confidential client in Sorkos Login with these exact redirect URIs:
   - `https://catch.test/auth/callback`
   - `https://catch.test/login` (post-logout return)
5. Add the Sorkos client ID and secret to `config/config.ini`. For the local self-signed certificate only, set `tls_verify = false`.
6. Run `php bin/migrate.php`.

Production should keep `tls_verify = true`, use HTTPS, set a strong `app.key`, and expose only `public/`.
The web-server user must have write access to `storage/cache`, `storage/logs`, `storage/tmp`, and `storage/uploads`. PHP sessions are stored in the database.

## Prerelease access

Set `access.prerelease = true` and put the one permitted stable Sorkos user ID in `access.allowed_sorkos_user_id`. While enabled, unauthenticated and non-allowlisted browser sessions can only reach `/coming-soon`, login, logout, and the Sorkos callback. API endpoints remain available so paired devices can keep sending captures. Both settings can alternatively be supplied through `PRERELEASE` and `PRERELEASE_ALLOWED_SORKOS_USER_ID`.

## Authentication

Catch redirects the browser to Sorkos `/authorize`, validates the returned state, exchanges the authorization code server-side at `/token`, upserts the local user by the stable public Sorkos user ID, and creates its own session. Local passwords are not stored.

## Useful commands

```text
php bin/migrate.php
composer test
composer cs:check
composer cs:fix
npm run lint:views
npm run format:views
```

`lint:views` fails when a Fat-Free HTML template is not consistently formatted. Use `format:views` to format every template under `app/Views`.

## Email-to-Catch importer

Configure the `[mail]` values in `config/config.ini` (or the corresponding `MAIL_*` environment variables), then run the migration. Catch only opens `mail.imap_folder`; the normal inbox is never scanned. Processed messages move to `mail.imap_processed_folder`, valid-address failures move to `mail.imap_failed_folder`, and unknown or revoked addresses are silently deleted.

Run the importer directly from the project root when CLI cron commands are available:

```text
php cli/import-mail.php
```

For ALL-INKL's URL-based cron service, set a long random `mail.cron_secret` and request the technical endpoint every five minutes:

```text
https://catch.example.com/cron/import-mail?secret=replace-with-a-long-random-secret
```

The endpoint is disabled with HTTP 404 while `cron_secret` is empty, returns HTTP 401 for a missing or incorrect secret, and uses a constant-time comparison. Both the URL endpoint and CLI command share one non-blocking lock, so overlapping invocations cannot process the mailbox concurrently. Because URL query parameters may appear in hosting access logs, use HTTPS and reserve this high-entropy secret for Catch cron endpoints.

PHP's IMAP and DOM extensions are required. Keep the IMAP password and cron secret in `config/config.ini` or the host's environment.

## Capture processing

Apply the database migrations, then schedule a separate HTTPS cron request every five minutes with the same `mail.cron_secret` as the mail importer.

```text
https://catch.example.com/cron/process-captures?secret=replace-with-your-cron-secret
```

Saving a link queues its preview metadata and thumbnail. Supported TikTok video links also attempt to fetch existing captions. Opening Catch can process a visible capture before cron reaches it. Both paths claim the same job. Temporary fetch failures are retried.

The same cron processes **Filters** for new captures. Link captures are evaluated after their preview and caption processing completes. Filters can add tags and optionally run a Custom Action. Matches apply in descending score order, with older filters first on ties. A matching filter with **Stop** enabled applies its own effects and prevents subsequent filters from applying to the capture. Webhook variables used by the action must resolve for that capture. Each action can be attempted automatically at most once per capture, including when several filters select it.

Users create, copy, and revoke private inbound addresses under **Settings → Email**. Catch stores the generated address directly. Its 16-character lowercase Base32 token contains 80 random bits, which keeps addresses compact while remaining impractical to guess through email delivery. Unknown addresses receive no response.

## Command-line client

The read-only Go client lives in [`cli/`](cli/README.md). It supports browser-based device authorization, native OS credential storage, catch-number lookup, search, list, and machine-readable JSON output.

`GET /health` reports application and database availability without exposing credentials.

## Public API reference

The interactive Swagger reference is served at `/docs/api/`; its raw OpenAPI document is available at `/docs/api/openapi.json`. The reference inventories every implemented public machine endpoint, including reserved routes that cannot currently be used with pairing-issued tokens.

Swagger UI 5.32.11 is committed under `public/vendor/swagger-ui/` with its Apache 2.0 license. The page does not load scripts, styles, or validators from a CDN, and Swagger introduces no Composer or production runtime dependency.

Composer is an optional local-development convenience for running tests. Production does not use Composer for application autoloading, migrations, or runtime dependencies.

The global footer embeds Pulse feedback using `[pulse] base_url` in `config/config.ini` or `PULSE_BASE_URL`. Use `https://pulse.test` locally and `https://pulse.sorkos.net` in production. Configure the shared widget token with `[pulse] widget_token` or `PULSE_WIDGET_TOKEN`; the Coming Soon footer does not load the widget.
