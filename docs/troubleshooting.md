# Troubleshooting

Almost every problem leaves a trace in the log. Look there first:

```bash
ls -t tmp/logs/*/*/*.log | head          # newest log files
tail -n 20 tmp/logs/<app>/error/data-$(date +%F).log
```

Also check the web server error log and the PHP-FPM log. For a service request you can add `?debug=true` in a development environment to see PHP errors in the response (it also turns on `MASTER_DEBUG_MODE`, so never use it in production).

Most entries below were reproduced during testing; the SELinux and distribution-specific entries are standard fixes that were not run here.

## Start-up and installation

| Symptom | Cause | Fix |
| ------- | ----- | --- |
| Page says "Important extension missing in PHP... ZipArchive PHP Library is required" (or cURL / OpenSSL) | A required PHP extension is not installed for the PHP that serves the site | Install `php-zip`, `php-curl` and `php-openssl` for **that** PHP (FPM and CLI can be different installs), restart PHP-FPM. The check runs once per session; open a new session or clear cookies to retest. |
| A service returns a completely empty response, or pages show a "500" error page | A fatal error that is hidden from the browser. The usual cause on a fresh install is the missing `config/jsonConfig/cache.json` ("Cache Driver is not supported" in `tmp/logs/<app>/error/`) | Create `cache.json` from `cache_sample.json`; read the log for the real message |
| `Site Not Found 'home'` | The `Host` header matches no entry in `domainmap.json`, so the framework fell back to `DEFAULT_SITE` (`home`), which does not exist | Add the host to `domainmap.json` **including the port** (`"localhost:8080"`), or set `DEFAULT_SITE=<yourapp>` in `config/basic.cfg`. Clear `tmp/configs/`. |
| `Site '<app>' Has Not Yet Been Activated (missing apps.cfg)` | `apps/<app>/apps.cfg` is missing | Create it |
| `Logiks Site Is Misconfigured` | `apps.cfg` has no `ACCESS` setting | Add `ACCESS=public` (or `private`) under `[DEFINE]` |
| `Site '<app>' Does Not Have ROUTER Defined` | No `APPS_ROUTER` | Add `APPS_ROUTER=simple` (or another router) under `[CONFIG]` |
| Every page is the 404 page although the app loads | The router cannot find `pages/<page>.*`. Also `/` has no page name | Create `pages/home.php`, or request `/home`. The default page name depends on your router and app. |
| SQL import fails: `Invalid default value for 'start_after'` | An old copy of `schema-coredb.sql` with a zero date default | Use the schema shipped with 6.0 |
| `mysqli` errors such as "The server requested authentication method unknown to the client" | PHP is built against an old `libmysqlclient` instead of `mysqlnd` | Use the distribution's `php-mysql` / `mysqlnd` package. MySQL 8/9's default `caching_sha2_password` works with `mysqlnd`. |
| Logins and registrations do nothing, or "Database ERROR... readonly" | `"readonly": true` in `db.json` (the sample's value) | Set `"readonly": false` |
| `composer install` is unavailable on the server | | Build on another machine with `composer install --no-dev --optimize-autoloader` and copy `plugins/vendors/` along |

## Web server

See also the tables in [Apache](installation-apache.md#8-common-apache-problems) and [Nginx](installation-nginx.md#8-common-nginx-problems).

| Symptom | Cause | Fix |
| ------- | ----- | --- |
| Apache + PHP-FPM: HTTP 500 for every request; error log `Invalid command 'php_value'` | An old `.htaccess` that uses a `mod_php` directive | Use the 6.0 `.htaccess` |
| Apache: 500 and `Invalid command 'Order'` or `'Deny'` | Server without `mod_access_compat` and an old `.htaccess` | Use the 6.0 `.htaccess` (it prefers `Require`) |
| Apache: the browser receives a looser CSP than `security.cfg` says | An old `.htaccess` set its own headers and overrode PHP's | Use the 6.0 `.htaccess`; do not set those headers in Apache |
| `/tmp/logs/...` or `composer.json` can be downloaded | Old `.htaccess` / missing Nginx rules | Use the 6.0 `.htaccess` or the Nginx example from this repository |
| Browsers report duplicate `Access-Control-Allow-Origin` | CORS set both in the web server and in PHP | Remove CORS settings from the web server; Logiks sends them for `/services/` |

## Login and sessions

| Symptom | Cause | Fix |
| ------- | ----- | --- |
| Login redirects with "Login ID missing" / "Password missing" | The form posts different field names | Post `userid` and `password` to `/services/auth/` |
| "UserID/Password Wrong/Mismatch" for `root` with the right password | The seeded `root` has an empty password | `php bin/set-password.php root` |
| Login seems to succeed but you are logged out immediately; cookies missing in the browser | `FORCE_HTTPS=true` over plain HTTP: cookies are marked `Secure` and links are `https://` | Serve over HTTPS, or use `FORCE_HTTPS=false` for local development only |
| "Too many login attempts. Please try again in N minute(s)." | The login rate limit (5 attempts per login id, 20 per IP, 5 minutes) | Wait, or `rm -rf tmp/ratelimit/*`. Tune `LOGIN_RATELIMIT_*`. |
| Everyone is rate limited at once | Behind a proxy or load balancer every request arrives from the proxy's IP | Set `RATELIMIT_TRUSTED_PROXIES` to the proxy IPs |

## Services

| Symptom | Cause | Fix |
| ------- | ----- | --- |
| `905 CrossSite Request With Out Key Not Allowed` | The command has no access rule (default `session`) and the request is not AJAX-looking, or it is a remote call without an API key | Add an explicit `access_control` in `services.json` (see the developer guide) |
| `904`/`906` errors, or "service not found" | The command file was not found | Check the file name and location (`apps/<app>/services/<cmd>.php`); clear `tmp/cache/` |
| HTTP 400 `Illegal Service Request` | The command or path contains characters other than letters, digits and `_ - . : @ /`, or `..` | Fix the URL |
| HTTP 403 `CSRF validation failed` | `CSRF_MODE=enforce` and the request had a session cookie but no valid token | Send the `X-CSRF-Token` header (read it from any service response) or a `csrf_token` field |
| HTTP 429 `Too Many Requests` | Service rate limit (1200 per IP per minute by default) | Honour `Retry-After`; tune `RATELIMIT_SERVICE_*` |
| The HTTP status is 905 (or another number above 599) | The framework uses its internal error code as the HTTP status | Handle it in the client; use standard codes in your own services |
| Hook file changes nothing and no error shown | Hooks are included with errors suppressed | Run `php -l` on the hook file |

## Configuration

| Symptom | Cause | Fix |
| ------- | ----- | --- |
| A `.cfg` change has no effect | Configs are compiled and cached in `tmp/configs/` | `rm -rf tmp/configs/*`, reload PHP-FPM if OPcache ignores timestamps |
| A `[DEFINE]` value cannot be changed with `setConfig()` | `[DEFINE]` values are constants | Put the setting under `[CONFIG]`, or edit the file |
| Strange parse problems after editing a `.cfg` | Quotes or special characters in a value | Values are not quoted; avoid `'` and `"` in values |
| `db.json` changes are ignored or the page breaks | Invalid JSON (trailing comma, comments) | Validate it: `php -r 'var_dump(json_decode(file_get_contents("config/jsonConfig/db.json")));'` |

## Appearance and assets

| Symptom | Cause | Fix |
| ------- | ----- | --- |
| Unstyled error/404 page | The built-in error page loads Bootstrap and fonts from CDNs, which the strict default CSP (`default-src 'self'`) blocks | Provide your own error page, or allow those hosts in `SECURITY_CSP_POLICY` |
| Inline `<script>` or `style=` attributes do nothing | The default CSP forbids inline scripts and styles | Move them into files, or adjust `SECURITY_CSP_POLICY` (prefer nonces) |

## Permissions

| Symptom | Cause | Fix |
| ------- | ----- | --- |
| No logs or caches appear; "Permission denied" in the PHP-FPM log | `tmp/` or `data/` not writable by the web server user | `sudo chown -R www-data: tmp data` (use your server's user) |
| SELinux denies writes (RHEL, CentOS, Fedora) | Wrong security context | `sudo chcon -R -t httpd_sys_rw_content_t tmp data apps/*/usermedia`, and `setsebool -P httpd_can_network_connect_db 1` for database access |

If your problem is not listed, search the log for the first error after the failing request and compare it with the code path in the [developer guide](developer-guide.md#1-the-big-picture).
