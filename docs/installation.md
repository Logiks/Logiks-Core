# Installation Guide

This guide takes a fresh server to a running Logiks 6.0 installation with one working app. It covers the steps common to every web server; the final web server step has its own guide:

- [Apache 2.4](installation-apache.md)
- [Nginx](installation-nginx.md)

Every command and configuration file in these guides was run against a real stack: PHP 8.4 (FPM and Apache module), Apache 2.4, Nginx 1.30 and MySQL 8.4. The schema was also imported into MySQL 9.7 and MariaDB 11.8. Package names below are for Debian/Ubuntu and were not run on those distributions; adjust them for your OS and PHP version.

## 1. Requirements

| Component | Requirement |
| --------- | ----------- |
| PHP | 7.4 minimum (end-of-life, avoid), **8.1 to 8.4 recommended**. |
| Required PHP extensions | `curl`, `openssl`, `zip` (the system check refuses to start without these three), plus `mbstring`, `json`, `fileinfo` |
| Database | MySQL 8.4 LTS or 9.x, or MariaDB 11.x, through the `mysqli` extension. SQLite 3 is also available through `sqlite3`. |
| Web server | Apache 2.4 with `mod_rewrite`, or Nginx with PHP-FPM |
| Composer | 2.x, to install the PHP dependencies |
| Optional PHP extensions | `gd`, `memcached`, `redis` |

Debian/Ubuntu example (PHP 8.3 from the distribution; use your own version number):

```bash
sudo apt install php8.3-fpm php8.3-cli php8.3-mysql php8.3-curl php8.3-zip \
                 php8.3-mbstring php8.3-xml php8.3-sqlite3 php8.3-gd unzip git composer
```

Check the result: `php -m | grep -Ei 'curl|openssl|zip|mbstring|json|fileinfo|mysqli'`.

## 2. Get the code

Put the project outside any directory the web server can serve directly, then point the web server at it later:

```bash
sudo mkdir -p /var/www/logiks
sudo chown "$USER": /var/www/logiks
git clone https://github.com/Logiks/Logiks-Core.git /var/www/logiks
cd /var/www/logiks
```

## 3. Install PHP dependencies

```bash
composer install --no-dev --optimize-autoloader
```

This installs Smarty 4, Monolog 2 and PHPMailer 6 into `plugins/vendors/`, which the framework loads automatically. Run `composer audit` to check them for known vulnerabilities.

> If `plugins/vendors/` is missing, Logiks falls back to the old libraries bundled in `api/vendors/` (Smarty 3.1.27, PHPMailer 5.2.10). They contain known vulnerabilities. Do not run production on the fallback.

## 4. Create the database

Create a database and a dedicated user. Use a strong generated password.

```sql
CREATE DATABASE coredb CHARACTER SET utf8mb4;
CREATE USER 'logiks'@'localhost' IDENTIFIED BY 'a-long-random-password';
GRANT ALL PRIVILEGES ON coredb.* TO 'logiks'@'localhost';
```

Import the schema and the seed data:

```bash
mysql -u logiks -p coredb < .install/sql/MySQL/schema-coredb.sql
mysql -u logiks -p coredb < .install/sql/MySQL/data-coredb.sql
```

(Use `mariadb` instead of `mysql` on MariaDB.) Expect 14 tables, one `root` user and six privilege levels. The tables use the `lgks_` prefix, MyISAM and `utf8mb3`.

## 5. Configure the framework

### 5.1 JSON connection files

Connection settings live in `config/jsonConfig/`. These files are git-ignored so credentials never get committed. Create them from the samples:

```bash
cd config/jsonConfig
cp db_sample.json       db.json         # required
cp cache_sample.json    cache.json      # required
cp domainmap_sample.json domainmap.json # maps hostnames to apps
cp message_sample.json  message.json    # only if the app sends email
cd ../..
```

`db.json`: edit the `core` connection (host, port, database, user, pwd). Set `"readonly": false`; the sample ships `true`, which makes the framework refuse every write (logins, sessions).

```json
{
    "GLOBALS": {
        "core": {
            "driver": "mysqli",
            "host": "localhost",
            "port": "3306",
            "database": "coredb",
            "user": "logiks",
            "pwd": "a-long-random-password",
            "prefix": "lgks",
            "suffix": "",
            "readonly": false,
            "block": [],
            "allowSQL": true
        }
    }
}
```

`cache.json`: the sample uses the file cache and works as is. Without this file every request fails with "Cache Driver is not supported". To use Redis or Memcached see [Configuration](configuration.md#caching).

`domainmap.json`: tells Logiks which app serves which host name (see section 7). The key must match the `Host` header exactly, including the port when it is not 80 or 443 (for example `"localhost:8080"`). Matching is case-insensitive.

### 5.2 Secrets

`config/security.cfg` contains `HASH_SALT` and `JWT_SECRET`. Earlier releases shipped public example values. **Generate your own** for every installation:

```bash
openssl rand -hex 32    # run once for each secret
```

Either edit them in `config/security.cfg` and keep that file out of version control, or, better, supply them through the environment so they are never written to disk in the project:

| Environment variable | Overrides |
| -------------------- | --------- |
| `LOGIKS_HASH_SALT` | `HASH_SALT` |
| `LOGIKS_JWT_SECRET` | `JWT_SECRET` |

How to set them for PHP-FPM and Apache is shown in the web server guides. Rotating `JWT_SECRET` signs every user out.

### 5.3 HTTPS setting

`FORCE_HTTPS=true` (the default in `config/security.cfg`) makes Logiks **assume** HTTPS: generated links use `https://`, cookies are marked `Secure`, and the HSTS header is sent. It does **not** redirect HTTP to HTTPS. Do the redirect in the web server (both guides show how) and serve the site over TLS. For plain-HTTP local development set `FORCE_HTTPS=false`, otherwise browsers drop the `Secure` cookies and logins cannot work.

### 5.4 Other files worth reviewing

`config/services.cfg` ships a placeholder API key (`APIKEY_STATIC=qwerty`) and a fixed `SERVICE_SALT`. Replace both before exposing any service that uses the `apikey` access mode. See [Known issues](known-issues.md).

## 6. Set the root password

The seeded `root` user has an empty password and cannot log in until you set one. Use the helper script, which applies the framework's own password hashing:

```bash
php bin/set-password.php root
```

It prompts twice without echoing. For automation, pass the password in the environment instead (`LOGIKS_NEW_PASSWORD='...' php bin/set-password.php root`). The password must satisfy `PWD_MIN_LENGTH` (12 by default).

## 7. File permissions

The web server user (`www-data` on Debian/Ubuntu, `apache` on RHEL/Fedora) must write to the runtime folders and nothing else:

```bash
sudo chown -R www-data: tmp data
sudo chown -R www-data: apps/*/tmp apps/*/usermedia 2>/dev/null || true
sudo find . -type d -exec chmod 755 {} \;
sudo find . -type f -exec chmod 644 {} \;
sudo chmod 640 config/security.cfg config/jsonConfig/*.json
sudo chgrp www-data config/security.cfg config/jsonConfig/*.json
```

The configuration files must be readable by PHP but never served to browsers; the web server configurations in the next guides block `config/` and `data/`.

## 8. Create your first app

Logiks serves *apps* from `apps/<name>/`. An app needs, at minimum, an `apps.cfg` file:

```bash
mkdir -p apps/hello/pages apps/hello/services
```

`apps/hello/apps.cfg`:

```ini
[DEFINE]
APPS_STATUS=development
ACCESS=public

[CONFIG]
APPS_NAME=Hello Logiks
APPS_VERS=1.0
APPS_ROUTER=simple
APPS_TEMPLATEENGINE=smarty
APPS_THEME=default
PAGE_LOGIN=login
```

`apps/hello/pages/home.php`:

```php
<h1>Hello from Logiks</h1>
```

`apps/hello/services/hello.php`:

```php
<?php
if(!defined('ROOT')) exit('No direct script access allowed');

$name = isset($_REQUEST['name']) ? $_REQUEST['name'] : 'world';
printServiceMsg(["greeting" => "Hello, " . htmlspecialchars($name, ENT_QUOTES, 'UTF-8')]);
```

Allow the service to be called without a login (only for this demo, see the warning in the [developer guide](developer-guide.md#access-control)). Create `apps/hello/config/services.json`:

```json
{
    "GLOBALS": {
        "hello": { "access_control": "public" }
    }
}
```

Map your host name to the app in `config/jsonConfig/domainmap.json`:

```json
{
    "GLOBALS": {
        "localhost": {
            "appsite": "hello",
            "node": "",
            "active": true,
            "doc": "2026-01-01",
            "doe": "2099-12-31"
        }
    }
}
```

For a server that hosts a single app you can instead set `DEFAULT_SITE=hello` in `config/basic.cfg`.

## 9. Configure the web server

Continue with [Apache](installation-apache.md) or [Nginx](installation-nginx.md), then return here to verify.

## 10. Verify the installation

Replace `example.com` with your host:

| Check | Command | Expected |
| ----- | ------- | -------- |
| Service engine | `curl -s https://example.com/services/ping/` | JSON with `"MessageCode":200` and your site name |
| Your service | `curl -s 'https://example.com/services/hello/?name=Logiks'` | `{"MessageCode":200,"Data":{"greeting":"Hello, Logiks"}}` |
| Page routing | `curl -s https://example.com/home` | `Hello from Logiks` |
| Private files hidden | `curl -s -o /dev/null -w '%{http_code}' https://example.com/config/security.cfg` | `403` (Apache) or `404` (Nginx) |
| Login | `curl -si -d 'userid=root&password=YOUR_PASSWORD' https://example.com/services/auth/` | `302` redirect to the site root (a wrong password redirects to the login page) |
| Security headers | `curl -sI https://example.com/home` | `Content-Security-Policy`, `X-Frame-Options: DENY`, `Strict-Transport-Security` |

If something fails, see [Troubleshooting](troubleshooting.md).

## 11. Before going live

Work through [Production deployment](production.md) and the production checklist in `SECURITY.md`. At the very least: HTTPS with a valid certificate, unique secrets, a strong root password, `display_errors` off, and the access-control warning in the [developer guide](developer-guide.md#access-control).
