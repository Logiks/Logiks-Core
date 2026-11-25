# Configuration Reference

Logiks is configured with two kinds of files:

- **`.cfg` files** in `config/` (framework) and `apps/<app>/` (apps): simple `KEY=value` settings.
- **JSON files** in `config/jsonConfig/` (framework, git-ignored) and `apps/<app>/config/` (app): structured settings such as database connections and service access rules.

## How `.cfg` files work

```ini
[DEFINE]
FORCE_HTTPS=true       ; becomes a PHP constant, set once, cannot be changed at run time

[CONFIG]
PWD_MIN_LENGTH=12      ; read with getConfig('PWD_MIN_LENGTH'), can be changed with setConfig()
```

| Section | Becomes | Read with |
| ------- | ------- | --------- |
| `[DEFINE]` | a PHP constant | `FORCE_HTTPS` / `defined('FORCE_HTTPS')` |
| `[CONFIG]` | a framework setting | `getConfig('NAME')`, `getConfig('NAME', $default)` |
| `[PHPINI]` | `ini_set()` call | (applied at start-up) |
| `[SESSION]`, `[COOKIE]` | session value / cookie | `$_SESSION`, `$_COOKIE` |

Lines starting with `#` are comments. Values are not quoted.

### Edits do not take effect immediately

`.cfg` files are compiled to PHP and cached in `tmp/configs/`. After editing a `.cfg` file:

```bash
rm -rf tmp/configs/*
```

and, if PHP's OPcache is configured not to check file timestamps (a common production setting), reload PHP-FPM or Apache. During development set `MASTER_DEBUG_MODE=true` in `config/debug.cfg` to recompile on every request. JSON files in `config/jsonConfig/` are read per request, but the service-file lookup is cached in `tmp/cache/`; clear that folder after moving or renaming service files.

Environment variables `LOGIKS_HASH_SALT` and `LOGIKS_JWT_SECRET`, when set, override `HASH_SALT` and `JWT_SECRET`.

## Framework `.cfg` files (`config/`)

| File | Purpose |
| ---- | ------- |
| `basic.cfg` | `SiteID`, `DEFAULT_SITE` (the app served when no domain mapping matches), default theme, timezone, locale |
| `security.cfg` | HTTPS, passwords, hashing, JWT, rate limiting, CSRF, access filtering. Detailed below. |
| `services.cfg` | Service engine defaults and API key settings. |
| `auth.cfg` | Login behaviour (loaded by the auth service). |
| `system.cfg` | Upload limits, formats, template and cache defaults. |
| `folders.cfg` | Names of the framework folders (`tmp/`, `data/`, `apps/` ...). |
| `errorlog.cfg` | Error reporting, logging format and levels. |
| `debug.cfg` | Debug switches. |
| `developer.cfg` | Developer conveniences (see production notes). |
| `xtras.cfg` | Hooks, scheduled tasks (pcron) and webhooks. |
| `php.cfg` | `[PHPINI]` values applied at start-up (`memory_limit`, upload counts). |
| `others.cfg`, `framework.cfg`, `classpath.php`, `masters/` | Misc. settings, framework identity, class and plugin search paths, defaults inherited by every app. |

### `security.cfg`

| Key | Default | Meaning |
| --- | ------- | ------- |
| `FORCE_HTTPS` | `true` | Make the framework assume HTTPS: `https://` links, `Secure` cookies, HSTS. **Does not redirect**, do that in the web server. Set `false` only for plain-HTTP development. |
| `SECURE_IPLOCK` | `false` | Intended to bind the session hash to the client IP. **Currently has no effect**: the code compares the setting to boolean `true` but settings are strings. See [Known issues](known-issues.md). |
| `ALLOW_APPS_ROOTDB_ACCESS` | `false` | Intended to stop apps from using the `core` database connection. **Currently has no effect**: the code checks a constant with a different name (`ALLOW_ROOTDB_ACCESS`). See [Known issues](known-issues.md). |
| `DOMAIN_CONTROLS_STRICT` | `false` | Restrict `?site=` switching to the apps listed in `DOMAIN_CONTROLS_ADMINAPP`. |
| `DOMAIN_CONTROLS_ADMINAPP` | `admincp,cms,studio` | Apps treated as admin apps. |
| `REQUEST_CHECK_BLACKLIST` | `false` | Check each page and service request against the IP blacklist (`lgks_security_iplist` table, rows with `allow_type=blacklist`). |
| `STOP_BAD_BOTS`, `REQUEST_CHECK_BADBOT` | `true`, `true` | Block user agents listed in `data/lookups/badbots.dat`. |
| `ROLE_PRIME`, `ROLEMODEL_DEFAULT_DENY` | `1`, `true` | Role model settings: the primary role id, and deny anything the role model does not explicitly allow. |
| `BLOCK_BLACKLIST`, `ADMIN_USERIDS`, `PERMISSION_CACHE_PERIOD` | `true`, `root,`, `43200` | Shipped but not read by the core code; they may be used by apps and plugins. |
| `PWD_HASH_TYPE` | `logiks` | Password scheme (`logiks`, `md5`, `sha1`). Use `logiks`. |
| `HASH_SALT`, `HASH_COST` | generated, `10` | Salt for `getHash()`, bcrypt cost for passwords. |
| `JWT_SECRET` | generated | Key used to sign and encrypt JWT tokens. `random` makes one per session (tokens do not survive a session). |
| `PWD_MIN_LENGTH` | `12` | Minimum password length (checked by `bin/set-password.php` and the password generator). |
| `USER_CREATE_REQUIRED_FIELDS` | `name,email` | Required when creating users. |
| `RATELIMIT_ENABLED` | `true` | Master switch for the limits below. |
| `RATELIMIT_SERVICE_MAX` / `_WINDOW` | `1200` / `60` | Service and API requests per client IP per window (seconds). Exceeding returns HTTP 429. |
| `LOGIN_RATELIMIT_MAX` | `5` | Login attempts per login id per window. |
| `LOGIN_RATELIMIT_IP_MAX` | `20` | Login attempts per client IP per window. |
| `LOGIN_RATELIMIT_WINDOW` | `300` | Login window in seconds. |
| `RATELIMIT_TRUSTED_PROXIES` | empty | Comma-separated IPs of reverse proxies/load balancers whose `X-Forwarded-For` is trusted. **Set it when behind a proxy**, otherwise every client looks like the proxy. |
| `CSRF_MODE` | `log` | CSRF checks on state-changing service calls: `off`, `log` (record, allow) or `enforce` (reject with 403). |
| `SECURITY_HEADER_CSP`, `SECURITY_HEADER_HSTS` | on | Set to `false` to disable the header. |
| `SECURITY_CSP_POLICY` | built-in strict policy | Override the Content-Security-Policy. |
| `SECURITY_HSTS_MAX_AGE` | `31536000` | HSTS lifetime. |
| `SECURITY_MASK_SERVER` | on | Replace the `Server` header value. |

A trade-off of the login throttle: an attacker can lock a known account out for the window by submitting wrong passwords for it. Keep `LOGIN_RATELIMIT_MAX` low enough to stop guessing but be aware of this when supporting users.

### `services.cfg`

| Key | Default | Meaning |
| --- | ------- | ------- |
| `SUPPORTED_COMMAND_ENGINES` | `php,py,rb,perl,js` | Languages a service command may be written in. |
| `SUPPORTED_OUTPUT_FORMATS` | `json,xml,html,table,select,list,raw,txt,text,css,js` | Allowed `format` values. |
| `DEFAULT_OUTPUT_FORMAT` | `json` | |
| `DEFAULT_CTRL_ACCESS` | `session` | Access control for services without their own rule. **Read the warning in the [developer guide](developer-guide.md#access-control).** |
| `DEFAULT_CTRL_CACHE`, `SERVICE_CACHE_ENABLED` | `true`, `false` | Service result caching. |
| `SERVICE_SHOW_REQUEST` | `false` | Include request details in service output (debugging). |
| `APIKEY_ENGINE`, `APIKEY_STATIC` | `static`, `qwerty` | API key check for the `apikey` access mode. **Change `APIKEY_STATIC`** or switch the engine, see [Known issues](known-issues.md). |
| `SERVICE_SALT` | fixed value | Shipped but not read by the core code. Replace with a random value anyway in case a plugin uses it. |

### `auth.cfg`

| Key | Default | Meaning |
| --- | ------- | ------- |
| `USERID_FIELDS` | `userid,email,mobile` | User table columns a login id may match. |
| `CASE_SENSITIVE_AUTH` | `true` | Match the login id case-sensitively. |
| `AUTH_SESSION_EXPIRATION` | `86400` | Lifetime in seconds of issued JWT tokens. |
| `ALLOW_LOGIN_RELINKING`, `ALLOW_MULTI_LOGIN`, `ALLOW_MAUTH`, `PERSISTANT_LOGIN`, `RESET_PASSWORD_PERIOD` | | Shipped but not read by the core code; apps may use them. |

### Logging and debugging (`errorlog.cfg`, `debug.cfg`, `developer.cfg`)

| Key | Default | Meaning |
| --- | ------- | ------- |
| `EXCEPTION_TO_SCREEN` | `true` | Show exceptions in the page. **Set `false` in production.** |
| `ERROR_REPORTING`, `SERVICE_ERROR_REPORTING` | `-1` | PHP error reporting levels. |
| `LOG_DEFAULT_LEVEL` | `300` | Minimum Monolog level written to files (300 = WARNING). |
| `LOG_ROLL_PERIOD` | `30` | Days of log files kept. |
| `MASTER_DEBUG_MODE` | `false` | Recompile configs each request and show debug output. Never in production. |
| `PRINT_PHP_HEADERS`, `SHOW_DEVELOPER_META` | `true` | Send an `X-Powered-By` header and developer meta tags. **Set `false` in production.** |

Logs are written under `tmp/logs/<app>/<channel>/`. Make sure that folder is not downloadable (the shipped `.htaccess` and the Nginx example block `tmp/`).

### `xtras.cfg`

| Key | Default | Meaning |
| --- | ------- | ------- |
| `ENABLE_HOOKS` | `true` | Run hook files (see [developer guide](developer-guide.md#hooks)). |
| `ENABLE_PCRON`, `ENABLE_AUTO_PCRON`, `AUTO_PCRON_PERIOD` | `true`, `false`, `60` | Scheduled task runner ("pcron"). |
| `PCRON_KEY`, `WEBHOOKS_KEY` | `qwe` | Keys for the pcron and webhook endpoints. **Replace with random values** if you use them. |

## JSON files (`config/jsonConfig/`)

Each file has a `GLOBALS` section applying to every app, and optionally a section named after an app that overrides it for that app. A file with the same name in `apps/<app>/config/` is read as well.

| File | Required | Purpose |
| ---- | -------- | ------- |
| `db.json` | yes | Database connections (`core`, and any others your apps use). |
| `cache.json` | yes | Cache drivers per cache tag. |
| `domainmap.json` | yes, unless `DEFAULT_SITE` is set | Host name to app mapping. |
| `services.json` | shipped | Access rules for service commands. |
| `fs.json` | shipped | File storage areas (local disk). |
| `errorlogs.json` | shipped | Logging channels and handlers (Monolog). |
| `message.json` | for email | Outgoing email (SMTP) settings. |
| `attachments.json` | for uploads | What the attachments helper may write: tables and columns, storage tables, folders, allowed extensions. See the [developer guide](developer-guide.md#attachments). |

Only the `*_sample.json` versions of `db`, `cache`, `domainmap` and `message` are shipped; copy them (see [installation](installation.md#51-json-connection-files)).

### `db.json`

```json
{
    "GLOBALS": {
        "core": {
            "driver": "mysqli",
            "host": "localhost",
            "port": "3306",
            "database": "coredb",
            "user": "logiks",
            "pwd": "...",
            "prefix": "lgks",
            "suffix": "",
            "readonly": false,
            "block": [],
            "allowSQL": true
        }
    }
}
```

| Field | Meaning |
| ----- | ------- |
| `driver` | `mysqli` (MySQL, MariaDB) or `sqlite3`. The `mysql` driver folder is obsolete (the PHP extension no longer exists). `apidb` is an unfinished stub. |
| `prefix`, `suffix` | Added to table names: `lgks_users`. Must match the imported schema. |
| `readonly` | `true` makes the framework refuse every write. |
| `block` | Statement types to refuse. |
| `allowSQL` | Allow raw SQL strings (as opposed to builder calls only). |

Use a dedicated database user with privileges on that database only.

### Caching

`cache.json` assigns a driver to each cache tag (`default`, `metaCache`, `dataCache`):

```json
{
    "GLOBALS": {
        "default":   { "driver": "FilesCacheDriver" },
        "metaCache": { "driver": "FilesCacheDriver" },
        "dataCache": { "driver": "FilesCacheDriver" }
    }
}
```

| Driver | Needs | Parameters |
| ------ | ----- | ---------- |
| `FilesCacheDriver` | nothing | none |
| `MemcachedDriver` | `memcached` extension | `host`, `port`, `weight` |
| `RediscacheDriver` | `redis` extension | `host`, `port`, `weight` |

Redis example for the data cache:

```json
"dataCache": { "driver": "RediscacheDriver", "params": { "host": "127.0.0.1", "port": 6379, "weight": 100 } }
```

A missing or misspelt driver name stops every request with "Cache Driver is not supported".

### `domainmap.json`

```json
{
    "GLOBALS": {
        "example.com":      { "appsite": "shop",  "node": "", "active": true, "doc": "2026-01-01", "doe": "2099-12-31" },
        "admin.example.com": { "appsite": "admin", "node": "", "active": true, "doc": "2026-01-01", "doe": "2099-12-31" },
        "localhost:8080":   { "appsite": "hello", "node": "", "active": true, "doc": "2026-01-01", "doe": "2099-12-31" }
    }
}
```

The key is the `Host` header exactly as the browser sends it (include a non-standard port). `appsite` is the folder name under `apps/`. Hosts that match nothing fall back to `DEFAULT_SITE` in `config/basic.cfg`; if that app does not exist, requests fail with "Site Not Found".

### `message.json` (email)

Copy `message_sample.json` and set the SMTP host, port, `smtp_secure` (`tls`), credentials and `default_from`. Mail is sent with PHPMailer 6.

## Apps (`apps/<app>/`)

An app is activated by an `apps.cfg` file (no `apps.cfg`, no app). Everything else is optional.

| Path | Purpose |
| ---- | ------- |
| `apps.cfg` | App identity and behaviour. Required keys: `ACCESS` (`public` or `private`) and `APPS_ROUTER`. Others inherit defaults from `config/masters/appPage.cfg`. |
| `config/*.cfg`, `config/*.json` | App-level configuration; every `.cfg` here is loaded automatically. |
| `pages/` | Pages served by the router. |
| `services/` | Service commands (`services/<name>.php`). |
| `plugins/modules/` | App-specific modules (can provide `service.php`). |
| `misc/hooks/<state>/` | App hooks. |
| `usermedia/`, `tmp/` | User uploads and app runtime files (must be writable). |

Key `apps.cfg` settings:

| Key | Section | Meaning |
| --- | ------- | ------- |
| `APPS_STATUS` | DEFINE | `development` or `production`. In non-production some SQL hook queries are logged. |
| `ACCESS` | DEFINE | `public`: anyone may load pages. `private`: visitors must log in (except `LOGIN_EXEMPT` pages and the `PAGE_LOGIN` page). **An app without `ACCESS` fails with "Logiks Site Is Misconfigured".** |
| `APPS_ROUTER` | CONFIG | Router that maps URLs to pages: `simple`, `legacy`, `logiks` (default, for LogiksPages/CMS apps), `modular`, `proxydir`. |
| `APPS_TEMPLATEENGINE`, `APPS_THEME` | CONFIG | Template engine (`smarty`) and theme. |
| `PAGE_LOGIN` | CONFIG | Page visitors are sent to when login is required. |
| `PUBLISH_MODE` | DEFINE | `blocked`, `restricted`, `maintainance`, `underconstruction` show the matching status page. |
| `RELINK` | DEFINE | Redirect this app to another app or URL. |
| `APPS_NAME`, `APPS_VERS`, `TITLE_FORMAT`, `APPS_DESCRIPTION`... | CONFIG | Page metadata. |
