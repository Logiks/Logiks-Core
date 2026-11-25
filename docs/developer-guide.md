# Developer Guide

For people who build apps and services on Logiks. It assumes a working installation ([installation guide](installation.md)) and the `hello` app created there. Everything shown was run against a real installation unless a section says otherwise.

## 1. The big picture

Logiks serves **apps** from one shared **core**. The core handles requests, security, configuration, database access, logging and caching. An app supplies pages, services and settings.

```
index.php            front controller for pages
services/index.php   front controller for the service engine (REST/AJAX)
api/                 the framework: libraries, helpers, security, routers
config/              framework configuration (.cfg) and JSON configuration (jsonConfig/)
apps/<app>/          your app(s)
plugins/vendors/     Composer dependencies
plugins/modules/     shared modules
misc/hooks/          framework hooks
tmp/                 runtime files: logs, caches, compiled configs (never public)
data/                lookups and runtime data (never public)
```

### Request lifecycle: pages

1. The web server sends the request to `index.php`.
2. `api/initialize.php` starts the session, runs the one-time system check, loads configuration, sends the security headers, boots logging, resolves the **app** from the host name (`domainmap.json`) and loads the helpers and libraries.
3. `api/router.php` loads the app (`apps/<app>/apps.cfg`), runs the page security checks (blacklist, bots, publish mode, login requirement), then hands over to the router named by `APPS_ROUTER`.
4. The router finds the page and renders it.

### Request lifecycle: services

1. The web server rewrites `/services/...` to `services/index.php`. An `OPTIONS` request is answered immediately (CORS preflight).
2. `services/initialize.php` starts the session and loads the framework.
3. `LogiksSecurity::checkServiceRequest()` validates the request: command and path characters (HTTP 400 if illegal), IP blacklist, bad bots, **rate limit** (HTTP 429), **CSRF** (per `CSRF_MODE`), site mode.
4. `ServiceController` reads the access rule for the command, checks it, finds the command file and runs it.
5. The command prints its result with `printServiceMsg()` or `printServiceErrorMsg()`.

## 2. Anatomy of an app

```
apps/shop/
  apps.cfg            required: ACCESS, APPS_ROUTER ... (see Configuration)
  config/             *.cfg loaded automatically; services.json, other JSON config
  pages/              pages
  services/           service commands
  plugins/modules/    app-specific modules
  misc/hooks/<state>/ app hooks
  usermedia/  tmp/    writable by the web server
```

Create an app by making the folder and `apps.cfg` (see [installation, section 8](installation.md#8-create-your-first-app)), then map a host name to it in `config/jsonConfig/domainmap.json` or set `DEFAULT_SITE`. Several apps can run on one installation, each on its own host name.

## 3. Pages and routers

The router named by `APPS_ROUTER` in `apps.cfg` maps the URL to a page. The page name is the first path segment (`/orders/12` is the page `orders`).

| Router | Behaviour |
| ------ | --------- |
| `simple` | Looks for `pages/<page>.tpl` (rendered through the template engine), `pages/<page>.php` (included) or `pages/<page>.htm` (sent as is), in that order. Good for small sites. |
| `legacy` | Includes `pages/<page>.php` only. |
| `logiks` | The default. Pages, themes and layouts managed through LogiksPages (used by the Logiks CMS apps). |
| `modular` | Routes to modules using a route map in `config/route.json`. |
| `proxydir` | Directory-based variant of the simple router. |

An app can ship its own router: if `apps/<app>/<name>.php` exists it is used before `api/libs/routers/<name>.php`.

Example page `apps/hello/pages/about.php`, reachable at `/about`:

```php
<?php if(!defined('ROOT')) exit('No direct script access allowed'); ?>
<h1><?= htmlspecialchars(getConfig('APPS_NAME'), ENT_QUOTES, 'UTF-8') ?></h1>
```

Pages are served with a strict Content-Security-Policy by default (`script-src 'self'`, no inline scripts or styles). Put JavaScript and CSS in files served from your own host. If you must relax the policy, set `SECURITY_CSP_POLICY` in `config/security.cfg` and prefer nonces or hashes over `'unsafe-inline'`.

Templates use **Smarty 4**. Smarty 4 does not run PHP inside templates, so there are no `{php}` tags.

## 4. Services

A service is a PHP file that returns data. This is the main way to build APIs and AJAX endpoints.

### URL structure

```
/services/<command>[/<action>[/<more>...]][.<format>][?query]
```

Verified examples against `apps/hello/services/echo.php`:

| URL | Result |
| --- | ------ |
| `/services/echo` | `scmd=echo`, `action=""`, `slug=[]` |
| `/services/echo/list` | `action="list"` |
| `/services/echo/list/12/edit?q=1` | `action="list"`, `slug=["list","12","edit"]` (the action comes first), `actionslug="list-12-edit"`, `q=1` |
| `/services/echo.json` | `format=json` |
| `/services/echo/list?format=xml` | the same data as XML |

Allowed formats: `json` (default), `xml`, `html`, `table`, `select`, `list`, `raw`, `txt`, `text`, `css`, `js` (see `SUPPORTED_OUTPUT_FORMATS`). A JSON request body (`Content-Type: application/json`) is merged into `$_POST` and `$_REQUEST`.

The command name may contain only letters, digits and `_ - . : @ /`, and neither it nor the path may contain `..`. Anything else is rejected with HTTP 400 before any code runs.

### Writing a service

`apps/hello/services/orders.php`:

```php
<?php
if(!defined('ROOT')) exit('No direct script access allowed');   // always the first line

$id = isset($_REQUEST['id']) ? $_REQUEST['id'] : '';

$v = new InputValidator($_REQUEST);
if(!$v->validate(['id' => 'required|integer|min:1'])) {
    printServiceErrorMsg(400, implode(', ', array_merge(...array_values($v->errors()))));
    exit();
}

printServiceMsg(['order' => $id, 'status' => 'shipped']);
```

Output and errors:

```json
{"MessageCode":200,"Data":{"order":"12","status":"shipped"}}
{"ErrorCode":400,"Data":"Id must be at least 1","ErrorDescs":"...","ErrorIcon":"..."}
```

`printServiceErrorMsg($code, $message)` uses the error code as the **HTTP status**. Codes outside the real HTTP range (such as 905 for "key required") produce an invalid status line that some proxies and clients reject; prefer standard codes (400, 401, 403, 404, 500) in your own services.

### Where service files are found

For command `orders`, the first existing file wins:

1. `apps/<app>/services/orders.php`
2. `apps/<app>/plugins/modules/orders/service.php`
3. `services/cmds/orders.php` (framework commands: `ping`, `auth`, `logout`, `mail`, `lookups`, `resources` ...)
4. `service.php` in any module folder named `orders`

The result of the lookup is cached in `tmp/cache/`; clear that folder if you move a file. Besides `php`, the engine supports `py`, `rb`, `perl` and `js` commands through `services/engines/` (listed in `SUPPORTED_COMMAND_ENGINES`); only the PHP engine was exercised for this guide.

### Access control

Every service has an access rule. Set it per command in `apps/<app>/config/services.json` (or `config/jsonConfig/services.json` for all apps):

```json
{
    "GLOBALS": {
        "orders":  { "access_control": "private" },
        "catalog": { "access_control": "public" },
        "report":  { "access_control": "private", "privilege_model": ["<privilege hash>"] }
    }
}
```

Logiks first classifies the caller. A request is **same-site** if it comes from the server itself, carries an `X-Requested-With: XMLHttpRequest` header, or has a `Referer` whose host equals the `Host` header. Anything else is **remote** (for example a mobile app or another website calling the API with no such headers).

| Rule | Same-site request | Remote request |
| ---- | ----------------- | -------------- |
| `public` | allowed | allowed |
| `private` | logged-in user whose privilege or scope allows the command | denied |
| `development` | logged-in developer (privilege 3 or lower) listed in `privilege_model` | denied |
| `postlogin` | AJAX request from a logged-in user | denied |
| `session` | any request carrying the AJAX header | denied |
| `apikey` | denied | allowed with a valid API key |
| `apikey,private` | logged-in user with the right privilege | valid API key **and** logged-in user with the right privilege |
| `apikey,protected` | denied | valid API key and any logged-in user |

The API key is sent in an `apikey` header (or an `APIKEY` parameter). `APIKEY_ENGINE` in `config/services.cfg` selects how it is checked: `static` (compare with `APIKEY_STATIC`), `none` (**accepts any value**, never use in production) or the name of your own class extending `ServiceAuthEngine`.

Practical consequences:

- A browser app calling its own services needs `private` (or `public`).
- A mobile or third-party client needs `apikey,private` for protected data (and a Bearer JWT or session to be logged in), or `public` for open data.
- `private` alone does **not** work for remote callers; they are denied even when logged in.

> **Warning: `session` is not authentication.**
> The default mode only checks that the request *looks like* an AJAX call from the same site, that is, it carries an `X-Requested-With: XMLHttpRequest` header (and a same-host `Referer`). Anyone can add those headers with `curl`. A service that has no `access_control` entry can therefore be called **without logging in**. This was verified: an unauthenticated request with those two headers read the output of a rule-less service.
> Give **every** service an explicit rule, and use `private` for anything sensitive. The same header trick also makes a caller look "same-site" to every other rule above, so only rules that require a login (`private`, `postlogin`, `development`, `apikey,private`) are real protection. Also note the default API key is a placeholder (see [Known issues](known-issues.md)).

To make unlisted services safe by default, set `DEFAULT_CTRL_ACCESS=private` in `config/services.cfg` once every public service is listed explicitly as `public`.

## 5. Authentication and sessions

Log in by POSTing to the auth service:

```bash
curl -si -d 'userid=jane&password=...' https://example.com/services/auth/
```

| Parameter | Meaning |
| --------- | ------- |
| `userid`, `password` | Credentials. `userid` may be matched against the columns in `USERID_FIELDS` (`userid`, `email`, `mobile`). |
| `site` | App to log in to (default: the current app). |
| `mauth` | Response style: `session` (default, redirect), `jwt` or `json` (JSON result), `authkey` (plain text). |
| `onerror` | Where to send the user after a failed login. Only paths on the same site are honoured; anything else falls back to the login page. |

Success sets the session and redirects; failure is logged to `tmp/logs/<app>/login/` and redirects to the login page. Attempts are rate limited (see [Configuration](configuration.md#securitycfg)).

Other clients can send a **Bearer JWT** in the `Authorization` header; the `serviceInit` hook (`misc/hooks/serviceInit/mauth.php`) validates it and restores the session.

In your code:

```php
if(!session_check()) { printServiceErrorMsg(401, 'Please log in'); exit(); }   // true when logged in
$user = $_SESSION['SESS_USER_ID'];     // login id, "guest" when anonymous
$name = $_SESSION['SESS_USER_NAME'];
```

Set a user's password with `php bin/set-password.php <userid>` (it applies the framework's hashing).

## 6. Database access

Connections come from `config/jsonConfig/db.json`. The `core` connection holds users, roles and settings; apps normally add their own connection.

```php
$db   = _db();                       // the "app" connection
$core = _db(true);                   // the "core" connection
$tbl  = _dbTable('users', true);     // table name with prefix: lgks_users
```

### Parameterized queries (recommended)

`PreparedStatementBuilder` binds every value and validates table and column names. It works with the `mysqli` and `sqlite3` drivers.

```php
$stmt = new PreparedStatementBuilder(_db());

$rows = $stmt->select('orders', ['id', 'status'])
             ->where('customer_id = ? AND status IN (?, ?)', [$cid, 'new', 'paid'])
             ->orderBy('id', 'DESC')
             ->limit(20)
             ->execute();                                   // array of rows

$stmt->insert('orders', ['customer_id' => $cid, 'status' => 'new'])->execute();   // affected rows
$id = $stmt->lastInsertId();

$stmt->update('orders', ['status' => 'paid'])->where('id = ?', [$id])->execute();
$stmt->delete('orders')->where('id = ?', [$id])->execute();
```

Rules enforced for you: values are always bound, so `"x' OR '1'='1"` is just a string; identifiers must match `[A-Za-z_][A-Za-z0-9_]*`; `update` and `delete` without a `where()` throw; read-only connections refuse writes. The text of a `where()` clause is SQL and must be written by you, never assembled from user input; only the `?` values are bound.

This was exercised against MySQL 8.4, MySQL 9.7 and MariaDB 11.8 with `utf8mb4` text, NULLs and injection payloads.

### The framework query builder

Older framework code uses a fluent builder (`_db(true)->_selectQ($table, $cols)->_where([...])->_get()`). It escapes values with manual escaping, which is not a safe substitute for parameter binding. `cleanForDB()` is deprecated and logs a notice on direct use. Use `PreparedStatementBuilder` for new code, particularly for anything involving user input.

## 7. Validation, CSRF and rate limiting

### Input validation

```php
$v = new InputValidator($_POST);
$ok = $v->validate([
    'email'    => 'required|email',
    'username' => 'required|alphanumeric|min:3|max:20',
    'age'      => 'integer|min:18',
], ['email.required' => 'We need your email']);   // optional custom messages: "field.rule" or just "rule"
if(!$ok) { $errors = $v->errors(); }
```

Rules: `required`, `email`, `integer`, `numeric`, `min`, `max`, `alphanumeric`, `alpha`, `url`, `regex`, `in`, `boolean`, `file`, `mimes`. A field that is not `required` is skipped when empty.

### File uploads

```php
$v = new InputValidator($_FILES);
if(!$v->validate(['avatar' => 'required|file|mimes:jpg,png|max:2048'])) { /* reject */ }
```

`file` checks that the upload succeeded and really came from the HTTP upload. `mimes` requires the extension to be in your list **and** the real content type, read from the file itself, to match it, so a PHP file renamed `.png` is rejected. Supported types: jpg, jpeg, png, gif, webp, pdf, txt, csv, json, zip, docx, xlsx. `max`/`min` are in KB for files. After validation: store the file outside the web root, under a random name you generate (never the client's file name), and never serve uploads from a place where scripts execute.

### Attachments

`api/helpers/attachments.php` stores uploaded files and links them to a record. Nothing is writable until you declare it in `apps/<app>/config/attachments.json` (or `config/jsonConfig/attachments.json`):

```json
{
    "GLOBALS": {
        "db": "app",
        "targets":   { "orders": ["documents", "photos"] },
        "db_stores": ["files"],
        "folders":   ["attachments"],
        "extensions": ["jpg", "png", "pdf"]
    }
}
```

`targets` maps a table to the columns that may receive links; `folders` lists sub-folders of the app's `usermedia/` that may hold files (`fs#attachments/`); `db_stores` lists tables that may store file contents (`db#files`); `extensions` defaults to jpg, jpeg, png, gif, webp, pdf, txt, csv, json, zip, docx, xlsx.

```php
loadHelpers("attachments");
// POST: forTable=orders, forIDVal=12, and a file field named "documents" (the column to fill)
processAttachments();        // saves $_FILES, links them, prints parent.uploadComplete(message)
// POST: path=attachments/<name>, forTable=orders, forIDVal=12, name=documents
$errors = deleteAttachments();
```

The user must be logged in. Files are saved under generated names after the extension **and** the real content type are checked, with a size limit of `MAX_UPLOAD_FILE_SIZE`; every query uses bound parameters, and the delete path may only point at a file inside an allowed folder. The upload callback is an inline `<script>`, which the default Content-Security-Policy blocks: read the response yourself instead, or relax the policy for that page.

### CSRF

Service calls that change state (`POST`, `PUT`, `PATCH`, `DELETE`) with a session cookie are checked automatically according to `CSRF_MODE` (`off`, `log`, `enforce`). Every service response carries the current token in the `X-CSRF-Token` header. Send it back as the `X-CSRF-Token` header or a `csrf_token` field:

```js
// read the token from any earlier service response, then:
fetch('/services/orders/create', {
  method: 'POST',
  credentials: 'same-origin',
  headers: {'X-CSRF-Token': token, 'Content-Type': 'application/json'},
  body: JSON.stringify({item: 3})
});
```

Start with `log` while clients are updated, then switch to `enforce`. In your own pages and handlers:

```php
echo CSRFProtection::generateTokenField();            // inside a <form>
if(!CSRFProtection::validateRequest()) { http_response_code(403); exit('CSRF validation failed'); }
```

### Rate limiting

Login, services and APIs are limited automatically. Use `RateLimit` for your own endpoints:

```php
$limit = new RateLimit();
if(!$limit->check('export:' . RateLimit::clientIp(), 5, 60)) {   // 5 per minute
    http_response_code(429);
    header('Retry-After: ' . $limit->retryAfter());
    exit('Too many requests');
}
```

`RateLimit::clientIp()` ignores `X-Forwarded-For` unless the direct peer is listed in `RATELIMIT_TRUSTED_PROXIES`.

## 8. Hooks

Hooks run your code at fixed points without changing the framework. A hook is a PHP file in `misc/hooks/<state>/` (framework-wide) or `apps/<app>/misc/hooks/<state>/` (one app). All files for a state run, framework hooks first. A file whose name starts with `~` is disabled.

| State | Runs |
| ----- | ---- |
| `postinit` | Framework initialised |
| `startup` | Just before the page router runs |
| `prePage`, `postPage` | Around page rendering (simple and legacy routers) |
| `preAuth`, `postAuth` | Around login |
| `serviceInit` | After the service engine starts (JWT restore) |
| `serviceStart`, `serviceStop` | Around service execution |
| `requestSecurityChecks`, `serviceSecurityChecks` | After the built-in request checks |
| `shutdown` | End of the request |

Hooks are included with errors suppressed (`@include`), so a syntax error in a hook fails silently. Test hook files with `php -l`. Hooks can be disabled with `ENABLE_HOOKS=false`.

## 9. Logging

```php
_log('Order shipped', 'orders', LogiksLogger::LOG_INFO, ['order' => $id]);
```

Arguments: message, channel, level (`LOG_DEBUG` 100, `LOG_INFO` 200, `LOG_NOTICE` 250, `LOG_WARNING` 300, `LOG_ERROR` 400, `LOG_CRITICAL` 500, `LOG_ALERT` 550, `LOG_EMERGENCY` 600), context array. Only messages at or above `LOG_DEFAULT_LEVEL` (300) are written. Files go to `tmp/logs/<app>/<channel>/`. Channels are defined in `config/jsonConfig/errorlogs.json`; messages for an undefined channel end up in the `error` channel. Security events (rate limit hits, rejected requests, CSRF failures) appear there.

Never log passwords, tokens or full request bodies, and strip line breaks from user-supplied text before logging it.

## 10. Configuration from code

```php
$min  = getConfig('PWD_MIN_LENGTH');             // a [CONFIG] value, false when not set
$mode = getConfig('CSRF_MODE', 'log');           // with a default
if(defined('FORCE_HTTPS')) { ... }              // a [DEFINE] constant
```

Remember that `.cfg` changes need `rm -rf tmp/configs/*` (see [Configuration](configuration.md#edits-do-not-take-effect-immediately)).

## 11. Testing

Tests use PHPUnit 9 and live in `tests/`.

```bash
composer install            # includes dev dependencies
composer test               # all suites in .phpunit.xml
composer test -- --testsuite Security
```

`tests/bootstrap.php` loads `api/commons.php`; the full framework is not booted, so tests of code that needs a request, session or database either build their own fixtures (see `tests/security/ControlsTest.php`, which uses an in-memory SQLite database and temporary files) or skip themselves with a message.

Minimal test:

```php
<?php
use PHPUnit\Framework\TestCase;

class MyValidationTest extends TestCase {
    public function testRejectsBadEmail() {
        require_once ROOT . 'api/libs/logiksValidation/InputValidator.php';
        $v = new InputValidator(['email' => 'nope']);
        $this->assertFalse($v->validate(['email' => 'required|email']));
    }
}
```

To run the tests without installing PHP locally:

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 sh -c 'composer install && composer test -- --testsuite Security'
```

GitHub Actions (`.github/workflows/tests.yml`) runs the Security suite on PHP 8.1 to 8.4 plus `composer audit`; CodeQL scans every push.

## 12. Debugging

| Need | Do |
| ---- | -- |
| See PHP errors in a service | Add `?debug=true` to the request. This also switches on `MASTER_DEBUG_MODE`, so use it only in development |
| See what happened | Read `tmp/logs/<app>/error/data-<date>.log` |
| A config change has no effect | `rm -rf tmp/configs/*`, and reload PHP-FPM if OPcache ignores timestamps |
| Page renders as the 404 page | Check the router can find `pages/<page>.*`, and that the host maps to the right app |
| Service says "CrossSite Request With Out Key Not Allowed" | The command has no `access_control` rule and the request does not look like AJAX. Add a rule. |
| Everything fails after editing `db.json` | Validate the JSON (`php -r 'var_dump(json_decode(file_get_contents("db.json")));'`) |

## 13. Coding conventions

- Indent with **tabs**, UTF-8, LF line endings (see `.editorconfig`).
- Start every PHP file with `if(!defined('ROOT')) exit('No direct script access allowed');`.
- Escape all output with `htmlspecialchars($value, ENT_QUOTES, 'UTF-8')`.
- Use `PreparedStatementBuilder` for queries involving user input.
- Give every service an explicit `access_control` rule.
- Validate input with `InputValidator`; do not rely on `clean()`.
- Lint before committing: `php -l file.php`.

## 14. Security checklist for app developers

- [ ] Every service has an explicit access rule; sensitive ones are `private`.
- [ ] All user input is validated; all output is escaped.
- [ ] All SQL with user input uses bound parameters.
- [ ] File uploads use `file|mimes|max` and are stored outside the web root.
- [ ] State-changing calls send the CSRF token (and `CSRF_MODE=enforce` is on).
- [ ] No secrets, passwords or tokens in code, logs or `config/*.cfg` committed to git.
- [ ] Error output is off in production (`display_errors`, `EXCEPTION_TO_SCREEN=false`).
- [ ] You have read [Known issues](known-issues.md).
