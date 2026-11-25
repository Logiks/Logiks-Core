# Logiks Documentation

Documentation for Logiks Core 6.0.

| Guide | Read it to |
| ----- | ---------- |
| [Installation](installation.md) | Install Logiks end to end: requirements, Composer, database, configuration, first app, verification |
| [Apache 2.4](installation-apache.md) | Set up Apache with `mod_php` or PHP-FPM, HTTPS, secrets |
| [Nginx](installation-nginx.md) | Set up Nginx with PHP-FPM, HTTPS, and the equivalent of `.htaccess` |
| [Configuration reference](configuration.md) | Every config file and setting, JSON configuration, apps |
| [Developer guide](developer-guide.md) | Build apps, pages and services; database, validation, CSRF, hooks, logging, testing |
| [Production deployment](production.md) | Go-live checklist, PHP-FPM tuning, scaling, backups, updates, upgrading |
| [Troubleshooting](troubleshooting.md) | Symptom, cause and fix tables |
| [Known issues](known-issues.md) | Security and functional limitations you should know about, and what has been fixed |

Ready-to-use configuration files: [`examples/nginx-logiks.conf`](examples/nginx-logiks.conf), [`examples/apache-logiks.conf`](examples/apache-logiks.conf).

The security policy (supported versions, how to report a vulnerability, the production checklist) is in `SECURITY.md`.

## How these guides were checked

The commands and configurations were run, not just written: Nginx 1.30 and Apache 2.4 (both `mod_php` and PHP-FPM) with PHP 8.4, MySQL 8.4 as the application database, the schema imported into MySQL 9.7 and MariaDB 11.8, and the security test suite on PHP 8.5. Package names for Debian/Ubuntu and the SELinux commands are the usual ones for those systems but were not run on them.

## Architecture in one minute

```
 browser/API client
        |
   Apache or Nginx --- blocks config/, data/, tmp/ ... ; rewrites /services/* ; everything else -> index.php
        |
     PHP (FPM or mod_php)
        |-- index.php          pages:    domain -> app -> router -> page
        '-- services/index.php services: security checks -> access rule -> service command -> JSON/XML
        |
   Logiks core (api/)   config, security headers, rate limit, CSRF, validation, logging, cache
        |
   MySQL / MariaDB (mysqli)   (SQLite also available)       apps/<app>/   your pages, services, settings
```
