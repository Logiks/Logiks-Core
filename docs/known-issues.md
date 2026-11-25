# Known Issues and Limitations

Things you should know before relying on Logiks 6.0 in production. They were found while installing and testing the framework for these guides. Where a workaround exists it is given. Items marked **Fixed** are already corrected in this release and are listed so you can recognise old copies.

## Security: open

### 1. The default service access mode is not authentication

A service with no `access_control` rule uses `session`, which only checks for an `X-Requested-With: XMLHttpRequest` header. Anyone can send it. This was verified: an unauthenticated request with that header and a same-host `Referer` read the output of a rule-less service.

**Workaround:** give every service an explicit rule (`private` for anything sensitive) and set `DEFAULT_CTRL_ACCESS=private`. See the [developer guide](developer-guide.md#access-control).

### 2. The session id is exposed to scripts

After login the server sets cookies `TOKEN` (equal to the session id), `LOGIN`, `USER` and `SITE` **without** `HttpOnly`, and every service response carries a `SESSION-KEY` header containing the session id. A cross-site scripting bug would therefore let an attacker steal the session even though `PHPSESSID` itself is `HttpOnly`. Some Logiks clients may depend on these values.

**Workaround:** keep the strict Content-Security-Policy, escape all output, and if your clients do not use them, remove the `SESSION-KEY` header and the `TOKEN` cookie in your own hooks.

### 3. Placeholder credentials in the shipped configuration

| Setting | Shipped value | Used by |
| ------- | ------------- | ------- |
| `APIKEY_STATIC` (`services.cfg`) | `qwerty` | the `apikey` access mode |
| `PCRON_KEY`, `WEBHOOKS_KEY` (`xtras.cfg`) | `qwe` | scheduled-task and webhook features |
| `SERVICE_SALT` (`services.cfg`) | fixed value | not read by the core |

Replace them with random values. Also, `APIKEY_ENGINE=none` accepts **any** key, and the API key check is skipped when the request carries a `Referer` with the server's own host name (which a client can forge).

The `pcron` service is public in the shipped `services.json`, and no code that validates `PCRON_KEY` was found, so anyone can trigger the scheduled task runner. Restrict it in your web server or set its `access_control` to something stricter if you do not need remote triggering.

### 4. Two protections do not work

- `SECURE_IPLOCK=true` is meant to bind a session to the client IP, but the code compares the setting to boolean `true` while settings are strings, so it never activates.
- `ALLOW_APPS_ROOTDB_ACCESS=false` is meant to stop apps from using the `core` database connection, but the code checks a constant named `ALLOW_ROOTDB_ACCESS`, which no configuration defines.

Do not rely on either. Give apps their own database users and keep `core` credentials out of app code.

### 5. Password storage

`PWD_HASH_TYPE=logiks` hashes `crypt(md5(password), '$2a$10$' . salt)`: bcrypt, but over an MD5 of the password, with a salt generated from `mt_rand()` (not a cryptographically secure source). It is acceptable only with strong, long passwords; the planned improvement is `password_hash()` (bcrypt or Argon2) with rehash on login. There is no multi-factor authentication and no account lockout beyond the rate limit.

### 6. The login throttle can lock out real users

Five wrong passwords for a login id block that id for five minutes, including the correct password. An attacker who knows a user id can keep it locked. Tune `LOGIN_RATELIMIT_MAX` and `LOGIN_RATELIMIT_WINDOW` for your risk, and watch the log.

### 7. Hooks fail silently

Hook files are included with errors suppressed. A syntax error in a hook disables it without any message. Run `php -l` on hook files.

### 8. Version and framework details are advertised

`PRINT_PHP_HEADERS=true` sends `X-Powered-By: Logiks [http://openlogiks.org]`, and `config/framework.cfg` still says `Framework_Version=4.0.0`, `Framework_Status=Beta`. Set `PRINT_PHP_HEADERS=false` in production.

## Functional gaps

| Item | Status |
| ---- | ------ |
| Amazon S3 file storage (`api/libs/logiksFS/drivers/s3FSDriver.inc`) | Unfinished. It needs an AWS library that is not shipped (`api/vendors/aws/` is empty). Use local storage. |
| `apidb` database driver | A stub with no query implementation. |
| `mysql` database driver | Obsolete; the PHP `mysql` extension was removed in PHP 7. Use `mysqli`. |
| Core tables use MyISAM and `utf8mb3` | Works, but MyISAM has no transactions or crash recovery, and `utf8mb3` is deprecated in MySQL 8. Moving the core tables to InnoDB and `utf8mb4` should be tested with your apps first. |
| "Page not found" status | The framework returns HTTP **200** for "page not found", which hides errors from monitoring. |
| Error status codes | Framework error codes such as 905 are sent as the HTTP status although they are not valid HTTP codes. |
| Built-in error pages | They load Bootstrap and Google Fonts from CDNs, which the strict default CSP blocks, so they render unstyled. |
| Configuration compiled without escaping | Values containing quotes can break the compiled file. Only administrators edit these files; keep quotes out of values. |

## Fixed in this release

Found and corrected while verifying these guides. If you run an older copy of any file, expect the matching problem.

| Problem | Where fixed |
| ------- | ----------- |
| Apache + PHP-FPM returned HTTP 500 for every request (`php_value` outside `mod_php`) | `.htaccess` |
| `.htaccess` replaced the framework's strict Content-Security-Policy and `X-Frame-Options` with permissive ones on Apache | `.htaccess` |
| CORS headers sent by both Apache and PHP (duplicates, rejected by browsers); preflight allowed only `*` headers, so `Authorization` failed | `.htaccess`, `services/index.php` |
| `tmp/logs/*`, `composer.json`, `package.json`, `bin/`, `tests/` and `.install/` were downloadable | `.htaccess`, Nginx example |
| `schema-coredb.sql` failed on current MySQL/MariaDB (`'0000-00-00'` default) and left the database without the users table | `.install/sql/MySQL/schema-coredb.sql` |
| `simple` and `legacy` routers had PHP syntax errors and could not be used; three other files had syntax errors or PHP 8.2+ deprecations | `api/libs/routers/`, `api/libs/logiksFS/drivers/s3FSDriver.inc`, `api/libs/logiksDB/database.php`, `api/libs/errorLogs/logiksexception.inc` |
| The PHP 8 compatibility layer was never loaded (`api/compat` vs `api/compact` typo) | `api/initialize.php`, `tests/bootstrap.php` |
| Service responses set `PHPSESSID` without `HttpOnly`/`SameSite`; `index.php` set an insecure cookie first | `services/initialize.php`, `index.php` |
| Failed login honoured `?onerror=` URLs on other sites (open redirect) and echoed other values unescaped (reflected XSS) | `services/cmds/auth.php` |
| Service error responses disclosed server file paths and line numbers | `api/libs/errorLogs/logikserror.inc` (still shown with `?debug=true`) |
| `get_client_ip()` trusted a client-supplied `X-Forwarded-For` | `api/security.php` |
| `InputValidator`, `PreparedStatementBuilder` and the other security classes were not loadable from app code; `PreparedStatementBuilder` rejected the object `_db()` returns | `api/commons.php`, `PreparedStatementBuilder.php` |
| `getHash()` used an undefined variable; encrypted-login path used the removed `mcrypt` extension | `api/commons.php`, `services/cmds/auth.php` |
| `api/helpers/attachments.php` had a PHP syntax error and could not be loaded; it also built SQL from request values, deleted files from a client-supplied path, accepted any file type and size, and used removed functions (`mysql_real_escape_string`). Rewritten with the same function names; now needs login and an allow-list in `attachments.json` | `api/helpers/attachments.php` |
| README and `SECURITY.md` described `FORCE_HTTPS` as a redirect (it only makes the framework assume HTTPS) and omitted the `zip` PHP extension requirement | docs |
