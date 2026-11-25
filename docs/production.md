# Production Deployment

A checklist and operating notes for running Logiks in production. It builds on the [installation guide](installation.md) and the web server guides ([Apache](installation-apache.md), [Nginx](installation-nginx.md)). The full security checklist is in `SECURITY.md`.

## 1. Before go-live

### Secrets and accounts

- [ ] `HASH_SALT` and `JWT_SECRET` are unique to this installation and supplied through the environment (`LOGIKS_HASH_SALT`, `LOGIKS_JWT_SECRET`) or a file that is not in version control.
- [ ] The `root` password is set with `php bin/set-password.php root`, is long and unique, and `root` is only used for administration.
- [ ] `APIKEY_STATIC`, `SERVICE_SALT`, `PCRON_KEY` and `WEBHOOKS_KEY` are random values (or the features are not used). See [Known issues](known-issues.md).
- [ ] The database user has privileges on the Logiks database only, and the database is not reachable from the internet.

### Transport

- [ ] HTTPS with a valid certificate; HTTP redirects to HTTPS **in the web server** (Logiks does not do it).
- [ ] `FORCE_HTTPS=true` so that cookies are `Secure` and links use `https://`.
- [ ] Behind a load balancer or proxy that terminates TLS: the proxy passes `X-Forwarded-Proto`, PHP sees HTTPS (`fastcgi_param HTTPS on;` in Nginx, or `FORCE_HTTPS=true`), and `RATELIMIT_TRUSTED_PROXIES` lists the proxy IPs.

### Framework settings

| File | Setting | Production value |
| ---- | ------- | ---------------- |
| `apps/<app>/apps.cfg` | `APPS_STATUS` | `production` |
| `config/debug.cfg` | `MASTER_DEBUG_MODE`, `SERVICE_DEBUG_MODE`, `TEMPLATE_DEBUG`, `APP_DEBUG_MODE` | all `false` |
| `config/developer.cfg` | `PRINT_PHP_HEADERS`, `SHOW_DEVELOPER_META` | `false` |
| `config/security.cfg` | `CSRF_MODE` | `enforce` (after your clients send the token) |
| `config/services.cfg` | `DEFAULT_CTRL_ACCESS` | `private`, with every public service listed as `public` |
| `config/services.cfg` | `APIKEY_ENGINE` | never `none` |
| `config/errorlog.cfg` | `EXCEPTION_TO_ERROR` | leave `false`; **do not** set `EXCEPTION_TO_SCREEN=false` (with `EXCEPTION_TO_ERROR=false` the page handler then dumps the whole exception object) |

Remove or reduce `ADMIN` apps (`admincp`, `cms`, `studio`) from public host names; map them only to an internal host name.

### Services

- [ ] Every service has an explicit `access_control` rule in `services.json`, and nothing sensitive relies on `session` or `apikey` alone (see the [developer guide](developer-guide.md#access-control)).
- [ ] Remove demo services (`hello`, `echo`) and sample apps.

### Files

- [ ] Only `tmp/`, `data/`, `apps/*/tmp` and `apps/*/usermedia` are writable by the web server.
- [ ] `config/`, `data/`, `tmp/`, `bin/`, `tests/` and `.install/` return 403/404 from the web (verify with `curl`, see the web server guides).
- [ ] Development files are not deployed: `docs/`, `tests/`, `.git/`, `z/`. Build releases with `composer install --no-dev --optimize-autoloader`.
- [ ] `composer audit` is clean.

## 2. PHP-FPM and OPcache

Production settings (`php.ini` and the FPM pool):

```ini
display_errors = Off
log_errors = On
expose_php = Off
opcache.enable = 1
opcache.memory_consumption = 128
opcache.max_accelerated_files = 20000
opcache.validate_timestamps = 1      ; set 0 for maximum speed, then reload FPM on every deploy
opcache.revalidate_freq = 2
```

If you set `opcache.validate_timestamps = 0`, reload PHP-FPM after every deployment **and** after clearing `tmp/configs/` following a configuration change, otherwise the old compiled config keeps being used.

Size the pool (`pm.max_children`) from memory: divide the RAM you can give PHP by the average worker size (check with `ps`). A typical Logiks request uses several MB.

## 3. Sessions and scaling out

- Sessions use PHP's native session handler. On one server, files are fine. On several servers either keep each user on one server (sticky sessions) or store sessions centrally (for example Redis through `session.save_handler = redis`).
- Rate-limit counters (`tmp/ratelimit/`) are **per server**. Behind several web servers an attacker gets the limit once per server; add rate limiting at the load balancer too.
- `tmp/` holds caches and logs that are per server. Use the Redis or Memcached cache drivers for a shared cache (see [Configuration](configuration.md#caching)).

## 4. Logging and monitoring

- Application logs: `tmp/logs/<app>/<channel>/`, rotated daily and kept `LOG_ROLL_PERIOD` days (30). Ship them to your log system; they contain client IP addresses, so apply your retention policy.
- Security events (rate limit hits, rejected requests, CSRF failures) are in the `error` channel, level ALERT or WARNING. Alert on bursts.
- Web server and PHP-FPM logs are separate (`/var/log/nginx`, `/var/log/apache2`, `/var/log/php8.3-fpm.log`). Enable the PHP-FPM slow log for diagnosing latency.
- Health check: `GET /services/ping/` returns HTTP 200 and JSON when the web server, PHP, the framework and the database layer are working.

Make sure `tmp/` can never be downloaded; the shipped `.htaccess` and the Nginx example block it.

## 5. Backups

- **Database**: nightly `mysqldump --single-transaction coredb` (and each app database) to storage outside the server, plus periodic restore tests. The core tables are MyISAM, which `--single-transaction` cannot snapshot consistently; use `--lock-tables` or convert the tables to InnoDB after testing your apps.
- **Files**: `apps/*/usermedia/`, `apps/*/` (the apps themselves), `config/` (including the git-ignored `config/jsonConfig/*.json`) and the secrets you keep outside the project. `tmp/` can be rebuilt.

## 6. Deploying updates

1. Put the new code in a fresh directory (or `git pull` on a staging copy) and run `composer install --no-dev --optimize-autoloader`.
2. Keep your local configuration (`config/jsonConfig/*.json`, `apps/`, any edited `.cfg`) in place or in version control of your own.
3. Compare `config/*.cfg` with the new release for added keys (for example `RATELIMIT_*`, `CSRF_MODE`).
4. Clear compiled config and caches: `rm -rf tmp/configs/* tmp/cache/*`.
5. Reload PHP-FPM, run the checks in [installation, section 10](installation.md#10-verify-the-installation).
6. Keep the previous release directory so you can switch back quickly.

Run `composer audit` on a schedule, and update PHP, the web server and the database to supported releases. PHP versions that are end-of-life upstream receive no security fixes.

## 7. Upgrading from earlier Logiks versions

- Run `composer install`; Smarty, Monolog and PHPMailer now come from `plugins/vendors/`.
- **Smarty 4 does not execute PHP in templates.** Templates that use `{php}` blocks must be rewritten.
- PHPMailer 6 is namespaced; the old global `PHPMailer` name still works through a compatibility alias.
- The removed `mcrypt` extension is no longer needed (the encrypted-login path uses OpenSSL).
- Replace the example `HASH_SALT` and `JWT_SECRET` that earlier versions shipped (they are public). Rotating `JWT_SECRET` signs everyone out.
- `FORCE_HTTPS=true` and a 12-character minimum password length are the new defaults.
- `X-Forwarded-For` is only trusted from `RATELIMIT_TRUSTED_PROXIES`.
- Services without an access rule: review them now (see the developer guide).
- Re-import is not needed for existing databases, but if you ever rebuild the schema use the updated `.install/sql/MySQL/schema-coredb.sql` (the old file failed on current MySQL and MariaDB).
