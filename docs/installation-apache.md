# Installing Logiks on Apache 2.4

Complete [the common installation steps](installation.md) (sections 1 to 8) first, then follow this guide for the web server.

Logiks ships a `.htaccess` file that does the URL rewriting, blocks private files and sets a few headers, so on Apache the main job is to allow it to work (`AllowOverride All`) and to connect PHP.

Tested with Apache 2.4.69 using both PHP as an Apache module (`mod_php`) and PHP-FPM through `mod_proxy_fcgi`, with PHP 8.4.

## 1. Choose how PHP runs

| Option | When to use it |
| ------ | -------------- |
| **PHP-FPM** (recommended) | Modern default on Debian, Ubuntu, RHEL. Works with the event MPM, isolates PHP, easier to tune and restart. |
| `mod_php` | Simple single-site servers. Requires the prefork MPM. |

> The repository's `.htaccess` was written for `mod_php` and used to return **HTTP 500 for every request under PHP-FPM** (it contained the `php_value` directive, which only exists in `mod_php`). This is fixed in 6.0. If you run an older copy of `.htaccess` with FPM and see 500 errors, look for `Invalid command 'php_value'` in the Apache error log. See [Troubleshooting](troubleshooting.md).

## 2. Install and enable modules

### PHP-FPM (Debian/Ubuntu)

```bash
sudo apt install apache2
sudo a2enmod rewrite headers expires deflate proxy_fcgi setenvif
sudo a2enconf php8.3-fpm        # adjust to your PHP version
sudo systemctl enable --now php8.3-fpm
```

### mod_php (Debian/Ubuntu)

```bash
sudo apt install apache2 libapache2-mod-php8.3
sudo a2dismod mpm_event && sudo a2enmod mpm_prefork php8.3
sudo a2enmod rewrite headers expires deflate
```

Modules Logiks uses: `rewrite` (required), `headers` (required), `expires` and `deflate` (optional, caching and compression).

## 3. Virtual host

Create `/etc/apache2/sites-available/logiks.conf`:

```apache
<VirtualHost *:80>
    ServerName example.com
    ServerAlias www.example.com

    # Logiks does not redirect to HTTPS by itself: do it here
    RewriteEngine On
    RewriteRule ^ https://example.com%{REQUEST_URI} [R=301,L]
</VirtualHost>

<VirtualHost *:443>
    ServerName example.com
    DocumentRoot /var/www/logiks

    SSLEngine on
    SSLCertificateFile    /etc/letsencrypt/live/example.com/fullchain.pem
    SSLCertificateKeyFile /etc/letsencrypt/live/example.com/privkey.pem

    <Directory /var/www/logiks>
        # .htaccess holds the rewrite rules and the protection of private folders
        AllowOverride All
        Require all granted
    </Directory>

    # Optional: keep secrets out of the project folder (see "Environment variables" below)
    # SetEnv LOGIKS_JWT_SECRET "..."      # mod_php only

    ErrorLog  ${APACHE_LOG_DIR}/logiks-error.log
    CustomLog ${APACHE_LOG_DIR}/logiks-access.log combined
</VirtualHost>
```

Enable it:

```bash
sudo a2enmod ssl
sudo a2ensite logiks
sudo a2dissite 000-default
sudo apache2ctl configtest && sudo systemctl reload apache2
```

For a TLS certificate, `sudo apt install certbot python3-certbot-apache && sudo certbot --apache -d example.com` obtains and installs one. For local testing over plain HTTP use a single `<VirtualHost *:80>` containing the `DocumentRoot` and `<Directory>` blocks, and set `FORCE_HTTPS=false` in `config/security.cfg`.

A dedicated virtual host (or at least its own document root) is the tested layout. Installing into a sub-folder of another site was not tested.

## 4. What the shipped `.htaccess` does

You do not need to edit it, but it is useful to know:

| Rule | Effect |
| ---- | ------ |
| `RewriteRule config/ - [F,L]` and `data/` | Any URL containing `config/` or `data/` returns **403**. Keeps configuration and data out of reach. |
| `RewriteRule services/.* services/index.php` | Every `/services/...` URL is handled by the service engine. |
| `RewriteCond ... !-f !-d !-l` then `RewriteRule .* index.php` | Anything that is not a real file goes to the front controller. |
| `FilesMatch` on `.cfg`, `.inc`, `.dat`, `.db`, `.sql`, `.tpl` ... | Source and data files are not downloadable. |
| `Options -Indexes` | No directory listings. |
| `mod_expires` / `mod_deflate` | Long cache lifetime for static assets and gzip for text. |
| `mod_php` only: `php_value output_handler ob_gzhandler` | Guarded so it is skipped under PHP-FPM. |

**Security headers.** The Content-Security-Policy, `X-Frame-Options`, `Referrer-Policy`, HSTS and `Server` headers are sent by the framework (`api/security-headers.php`, configured in `config/security.cfg`). Earlier copies of `.htaccess` also set a weaker CSP (`unsafe-inline`, `unsafe-eval`) and Apache replaced the framework's stricter one. Do not set these headers in Apache for a Logiks site. CORS headers for the service endpoints are likewise sent by PHP, not by Apache, so that they are identical on every web server and not duplicated.

## 5. Environment variables for secrets

Rather than writing `HASH_SALT` and `JWT_SECRET` into `config/security.cfg`, pass them in the environment (see [installation, section 5.2](installation.md#52-secrets)).

**PHP-FPM**: add to the pool file (for example `/etc/php/8.3/fpm/pool.d/www.conf`) and restart FPM:

```ini
env[LOGIKS_HASH_SALT]  = your-64-hex-chars
env[LOGIKS_JWT_SECRET] = your-64-hex-chars
```

Make sure the file is readable only by root. **mod_php**: `SetEnv LOGIKS_JWT_SECRET "..."` in the virtual host (PHP reads it with `getenv()`). `SetEnv` has no effect with PHP-FPM, use the pool file instead.

## 6. PHP settings

Set these in `php.ini` for FPM (`/etc/php/8.3/fpm/php.ini`) or Apache (`/etc/php/8.3/apache2/php.ini`):

```ini
display_errors = Off
log_errors = On
expose_php = Off
upload_max_filesize = 16M      ; Logiks default MAX_UPLOAD_FILE_SIZE is 16000000 bytes
post_max_size = 20M
memory_limit = 128M
opcache.enable = 1
```

Reload PHP-FPM (`sudo systemctl reload php8.3-fpm`) or Apache after changing them.

## 7. Verify

Run the checks in [installation, section 10](installation.md#10-verify-the-installation). On Apache the private-file check returns `403`.

Also confirm the strict CSP is the one the browser receives (this was wrong in older `.htaccess` copies):

```bash
curl -sI https://example.com/home | grep -i content-security-policy
# default-src 'self'; script-src 'self'; style-src 'self'; ...    <- good
# default-src 'self' 'unsafe-inline'; ... script-src * ...         <- old .htaccess is overriding PHP
```

## 8. Common Apache problems

| Symptom | Cause and fix |
| ------- | ------------- |
| Every URL returns 500 under PHP-FPM; error log says `Invalid command 'php_value'` | Old `.htaccess`. Update to the 6.0 file, or wrap the `php_value` block in `<IfModule mod_php.c>`. |
| Every URL except `/` returns 404 | `AllowOverride None`, or `mod_rewrite` not enabled. Set `AllowOverride All` and `a2enmod rewrite`. |
| `/config/...` is downloadable | `.htaccess` is not being read. Same cause as above. |
| Blank page or "Important extension missing in PHP" | Install `curl`, `openssl`, `zip` for the PHP version Apache uses (CLI and FPM can differ). |
| PHP source is downloaded or shown as text; or 503 / 'proxy: error' | PHP is not connected. For FPM check `a2enconf php8.3-fpm` is enabled, `proxy_fcgi` is loaded and the FPM service is running (`/run/php/php8.3-fpm.sock` exists). For `mod_php` check the module is enabled. |

More in [Troubleshooting](troubleshooting.md).
