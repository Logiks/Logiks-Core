# Installing Logiks on Nginx

Complete [the common installation steps](installation.md) (sections 1 to 8) first, then follow this guide for the web server.

Nginx does not read `.htaccess`, so the rules that file contains (URL rewriting, protection of private folders) are written into the Nginx server block below. PHP runs under PHP-FPM.

Tested with Nginx 1.30 and PHP 8.4-FPM, including HTTP to HTTPS redirection and HTTP/2.

## 1. Install

```bash
sudo apt install nginx php8.3-fpm        # adjust the PHP version
sudo systemctl enable --now nginx php8.3-fpm
```

The default FPM socket on Debian/Ubuntu is `/run/php/php8.3-fpm.sock`. On RHEL-family systems it is usually `/run/php-fpm/www.sock` (check `listen =` in the pool file), or use `127.0.0.1:9000`.

## 2. Server block

A complete, tested configuration is in [`docs/examples/nginx-logiks.conf`](examples/nginx-logiks.conf). Copy it, then change the host name, certificate paths and PHP-FPM socket:

```bash
sudo cp docs/examples/nginx-logiks.conf /etc/nginx/sites-available/logiks
sudo ln -s /etc/nginx/sites-available/logiks /etc/nginx/sites-enabled/logiks
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
```

(On systems without `sites-available`, put it in `/etc/nginx/conf.d/logiks.conf`.)

For a TLS certificate: `sudo apt install certbot python3-certbot-nginx && sudo certbot --nginx -d example.com`. Certbot edits the certificate lines for you. For local testing over plain HTTP, remove the redirect server block, change the second block to `listen 80;`, delete the `ssl_*` lines, and set `FORCE_HTTPS=false` in `config/security.cfg`.

## 3. How it maps to `.htaccess`

| Apache (`.htaccess`) | Nginx |
| -------------------- | ----- |
| `RewriteRule config/ - [F,L]` and `data/` | `location ~ /(config\|data)/ { return 404; }` |
| `FilesMatch` of `.cfg`, `.inc`, `.dat`, `.sql`, `.tpl` ... | `location ~* \.(yaml\|...\|sql\|...)$ { return 404; }` |
| Hidden files (`.htaccess`, `.git`) | `location ~ /\.(?!well-known/) { return 404; }` |
| `RewriteRule services/.* services/index.php` | `location ^~ /services/` with `SCRIPT_FILENAME` set to `services/index.php` |
| Not a real file or directory, send to `index.php` | `try_files $uri $uri/ /index.php?$query_string;` |
| `ExpiresDefault`, `mod_deflate` | `expires 30d` for static assets, `gzip on` |
| Runtime and developer folders (`tmp/`, `bin/`, `tests/`, `.install/`) | `location ~ ^/tmp/(?!published/)` and `location ~ ^/(bin\|tests\|\.install)/` |
| `.htaccess` is not read | The server block is the only protection: keep every `location ... { return 404; }` line |

Two behaviours differ from Apache on purpose:

- **Only `index.php` runs as PHP.** Apache would execute any `.php` file in the tree. The Nginx block executes only `/index.php` and `/services/index.php`, and returns 404 for every other `.php` URL. If one of your apps ships a public PHP endpoint of its own, add a specific `location = /path/to/file.php` block for it.
- **Blocked paths answer 404**, not 403, so the folder layout is not revealed.

## 4. Do not set security headers in Nginx

The Content-Security-Policy, `X-Frame-Options`, HSTS, `Referrer-Policy` and `Server` headers are sent by the framework (`api/security-headers.php`, configured in `config/security.cfg`). If you also `add_header` them in Nginx the browser receives duplicates. CORS headers for `/services/` are also sent by PHP, so they behave the same on Apache and Nginx.

## 5. Environment variables for secrets

Add the secrets to the FPM pool (for example `/etc/php/8.3/fpm/pool.d/www.conf`), keep that file readable only by root, and restart FPM:

```ini
env[LOGIKS_HASH_SALT]  = your-64-hex-chars
env[LOGIKS_JWT_SECRET] = your-64-hex-chars
```

(`fastcgi_param` also works but the values then appear in the Nginx configuration.) See [installation, section 5.2](installation.md#52-secrets).

## 6. PHP settings

In `/etc/php/8.3/fpm/php.ini`:

```ini
display_errors = Off
log_errors = On
expose_php = Off
upload_max_filesize = 16M
post_max_size = 20M
memory_limit = 128M
opcache.enable = 1
```

`client_max_body_size` in the server block must be at least as large as `post_max_size`. Reload with `sudo systemctl reload php8.3-fpm`.

## 7. Verify

Run the checks in [installation, section 10](installation.md#10-verify-the-installation). On Nginx the private-file check returns `404`. Additionally:

```bash
curl -sI http://example.com/home | head -3          # 301 to https://
curl -sI https://example.com/home | grep -i strict  # Strict-Transport-Security present
curl -s -o /dev/null -w '%{http_code}\n' https://example.com/tmp/logs/x.log      # 404
curl -s -o /dev/null -w '%{http_code}\n' https://example.com/composer.json       # 404
```

## 8. Common Nginx problems

| Symptom | Cause and fix |
| ------- | ------------- |
| 502 Bad Gateway | Nginx cannot reach PHP-FPM. Check the service is running and `fastcgi_pass` matches the socket or port. Check socket permissions (`listen.owner`/`listen.group` must let the `nginx` user connect). |
| 404 for every page except `/` | `try_files ... /index.php?$query_string` is missing or `index.php` has no `location` that passes it to FPM. |
| A page downloads as a file instead of running | The `location = /index.php` block is missing, or its `fastcgi_pass` is wrong. |
| 413 Request Entity Too Large on upload | Raise `client_max_body_size` and PHP's `upload_max_filesize`/`post_max_size`. |
| Blank page, or "Important extension missing in PHP" | Install `curl`, `openssl`, `zip` for the PHP version FPM uses. |
| `nginx: [emerg] "http2" directive is not allowed here` or unknown | Older Nginx: use `listen 443 ssl http2;` instead of the `http2 on;` line. |

More in [Troubleshooting](troubleshooting.md).
