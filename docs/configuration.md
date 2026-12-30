# Environment Configuration

Full reference for all environment variables. Configure these in your `.env` file.

**Priority indicators:**

- 🔴 **Required** — Must be set for the application to function
- 🟡 **Important** — Should be configured for full functionality
- ⚪ **Optional** — Has sensible defaults, configure as needed

## Application Core

| Variable     | Priority | Default            | Description                                               |
|--------------|----------|--------------------|-----------------------------------------------------------|
| `APP_NAME`   | 🔴       | `Laravel`          | Application name                                          |
| `APP_KEY`    | 🔴       | *(generate)*       | Encryption key — generate with `php artisan key:generate` |
| `APP_ENV`    | 🔴       | `local`            | Environment: `local`, `production`                        |
| `APP_URL`    | 🔴       | `http://localhost` | Base URL for the application                              |
| `APP_DEBUG`  | 🔴       | `true`             | Enable debug mode (set `false` in production)             |
| `APP_LOCALE` | ⚪        | `en`               | Default language                                          |

## Database — PostgreSQL

| Variable            | Priority | Default                 | Description                        |
|---------------------|----------|-------------------------|------------------------------------|
| `DB_CONNECTION`     | 🔴       | `pgsql`                 | Database driver (must be `pgsql`)  |
| `DB_HOST`           | 🔴       | `127.0.0.1`             | Database host (`db` for Docker)    |
| `DB_PORT`           | 🔴       | `5432`                  | PostgreSQL port                    |
| `DB_DATABASE`       | 🔴       | `api`                   | Database name                      |
| `DB_USERNAME`       | 🔴       | `root`                  | Database username                  |
| `DB_PASSWORD`       | 🔴       | *(empty)*               | Database password                  |
| `POSTGRES_DB`       | 🔴       | *(match `DB_DATABASE`)* | PostgreSQL container database name |
| `POSTGRES_USER`     | 🔴       | *(match `DB_USERNAME`)* | PostgreSQL container username      |
| `POSTGRES_PASSWORD` | 🔴       | *(match `DB_PASSWORD`)* | PostgreSQL container password      |

## External Services

| Variable                                 | Priority | Default                                | Description                                                                                                                                   |
|------------------------------------------|----------|----------------------------------------|-----------------------------------------------------------------------------------------------------------------------------------------------|
| `DEEPL_AUTH_KEY`                         | 🟡       | *(empty)*                              | DeepL API key for automated translations                                                                                                      |
| `DEEPL_TARGET_LOCALE`                    | ⚪        | `de`                                   | Locale sent to DeepL for automated translations                                                                                               |
| `DEEPL_TRANSLATION_LOCALE`               | ⚪        | *(derived from `DEEPL_TARGET_LOCALE`)* | Translation key used when saving automated translations. Override when the DeepL locale differs from the app locale key (e.g. `de_DE` → `de`) |
| `COMM_LINKS_AUTO_TRANSLATE_AFTER_IMPORT` | ⚪        | `false`                                | Automatically translate Comm-Links after import                                                                                               |
| `RSI_URL`                                | ⚪        | `https://robertsspaceindustries.com`   | Base URL for Roberts Space Industries website                                                                                                 |
| `UEXCORP_API_URL`                        | ⚪        | `https://api.uexcorp.uk/2.0`           | UEX Corp API endpoint for item & vehicle prices                                                                                               |
| `IMAGES_TOOLS_API_URL`                   | ⚪        | `https://starcitizen.tools/api.php`    | MediaWiki API for starcitizen.tools image sources                                                                                             |
| `IMAGES_SCW_API_URL`                     | ⚪        | `https://star-citizen.wiki/api.php`    | MediaWiki API for star-citizen.wiki image sources                                                                                             |
| `IMAGES_CSTONE_BASE_URL`                 | ⚪        | `https://cstone.space/uifimages/`      | Base URL for cstone.space direct image sources                                                                                                |

## Authentication

| Variable                     | Priority | Default  | Description              |
|------------------------------|----------|----------|--------------------------|
| `FORTIFY_ALLOW_REGISTRATION` | ⚪        | `false`  | Enable the Fortify `/register` route. When disabled, the route returns 404. |

## Reverse proxy

`TRUSTED_PROXIES` can override the bundled list with comma-separated peers. Use `*` only for local development. An empty value selects the bundled Cloudflare and Traefik ranges.

## Cloudflare cache

The app sends a `Cache-Control` header on every response, and Cloudflare is expected to respect it.

| Response | Browser | Cloudflare |
|----------|---------|------------|
| Successful API response from a controller with `#[CacheTag]` | 1 hour | 1 day, or 30 days with purging |
| Successful web page from a controller with `#[CacheTag]`, for a visitor without a session or selected version | Revalidates | 1 day, or 30 days with purging |
| Redirect from a controller with `#[CacheRedirects]`, such as `/search/{query}` | As above | As above |
| Successful `POST` response, such as image search results | `no-cache` | Not cached |
| Everything else, including errors, other redirects and pages whose data failed to load | `no-store` | `no-store` |

A controller can set its own `public` policy. Public responses never set cookies.

### Purging

| Variable               | Priority | Default   | Description                                        |
|------------------------|----------|-----------|----------------------------------------------------|
| `CLOUDFLARE_ZONE_ID`   | ⚪        | *(empty)* | Zone of the API domain                             |
| `CLOUDFLARE_API_TOKEN` | ⚪        | *(empty)* | API token with the Cache Purge permission for the zone |

With both set, a write to a table queues a purge of the tags that show its data, five minutes later. The tables and tags are listed in `CloudflareCache`. A new table or `#[CacheTag]` needs an entry there. The app container also purges everything the first time it starts a new image build, and queues a retry if that fails.

Run `php artisan cloudflare:purge` to purge everything, or `php artisan cloudflare:purge vehicles` for one tag.

### Cache rules

1. All requests to the API domain:
    - Cache eligibility: Eligible for cache
    - Edge TTL: Use cache-control header if present, use default Cloudflare caching behavior if not
    - Status code TTL: 400 and above, no-store. This covers errors from the proxy, which have no `Cache-Control`.
    - Browser TTL: Respect origin
2. After it, a rule that bypasses the cache for visitors with a session. Without it they get the shared guest page.
    - Expression: `not starts_with(http.request.uri.path, "/api/") and (http.cookie contains "star-citizen-wiki-api-session=" or http.cookie contains "remember_web_")`. The cookie name follows `SESSION_COOKIE` or `APP_NAME`.
    - Cache eligibility: Bypass cache

After adding the rules, purge everything in the Cloudflare dashboard once. Copies stored before have no cache tag, so the app cannot purge them.

## Analytics

| Variable                    | Priority | Default   | Description                                    |
|-----------------------------|----------|-----------|------------------------------------------------|
| `PLAUSIBLE_ENABLED`         | ⚪        | `false`   | Enable Plausible analytics tracking            |
| `PLAUSIBLE_DOMAIN`          | ⚪        | *(empty)* | Domain to track (e.g. `api.star-citizen.wiki`) |
| `PLAUSIBLE_TRACKING_SCRIPT` | ⚪        | *(empty)* | Full URL to the Plausible tracking script      |

## Logging

| Variable                   | Priority | Default  | Description                                            |
|----------------------------|----------|----------|--------------------------------------------------------|
| `LOG_CHANNEL`              | ⚪        | `stack`  | Logging channel: `stack`, `single`, `daily`            |
| `LOG_STACK`                | ⚪        | `single` | Channels included in the stack logger                  |
| `LOG_DEPRECATIONS_CHANNEL` | ⚪        | `null`   | Channel for deprecation warnings                       |
| `LOG_LEVEL`                | ⚪        | `debug`  | Minimum log level: `debug`, `info`, `warning`, `error` |

## Data Migration — v2 to v3

⚪ Only required when migrating from v2 to v3. See the [v2 migration guide](migration-v2.md).

| Variable                  | Priority | Default   | Description                              |
|---------------------------|----------|-----------|------------------------------------------|
| `MIGRATE_FROM_CONNECTION` | ⚪        | `mariadb` | Source database connection for migration |
| `MIGRATE_TO_CONNECTION`   | ⚪        | `pgsql`   | Target database connection for migration |
| `MARIADB_HOST`            | ⚪        | *(empty)* | MariaDB host for v2 migration            |
| `MARIADB_DATABASE`        | ⚪        | *(empty)* | MariaDB database name                    |
| `MARIADB_USERNAME`        | ⚪        | *(empty)* | MariaDB username                         |
| `MARIADB_PASSWORD`        | ⚪        | *(empty)* | MariaDB password                         |
