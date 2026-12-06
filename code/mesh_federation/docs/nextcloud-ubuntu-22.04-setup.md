---
created: 2026-11-28
status: done
tags: [federation, nextcloud_app, ubuntu, nginx, php-fpm, postgresql]
---

# Installing Nextcloud on Ubuntu 22.04.5 (PHP-FPM + Nginx + PostgreSQL)

## 1. System Requirements & Package Versions
- **OS:** Ubuntu 22.04.5 LTS (Jammy Jellyfish).
- **PHP:**
  - Default Ubuntu 22.04 repos ship **PHP 8.1** (only suitable for older Nextcloud 28–30 branches).
  - Modern Nextcloud releases (such as **Nextcloud 31**) require **PHP 8.2 or 8.3+**. Use PPA `ondrej/php` on Ubuntu 22.04.
- **PostgreSQL:**
  - Ubuntu 22.04 includes **PostgreSQL 14**, officially supported by Nextcloud.
- **Web Server:** Nginx + PHP-FPM (communicating over Unix socket `/run/php/php8.x-fpm.sock`).

---

## 2. Environment Setup & Package Installation

### Add PPA for PHP (for PHP 8.2 / 8.3+)
```bash
sudo apt update
sudo apt install -y software-properties-common ca-certificates lsb-release apt-transport-https
sudo add-apt-repository -y ppa:ondrej/php
sudo apt update
```

### Install Nginx, PostgreSQL, PHP-FPM & Extensions
Example for PHP 8.3 (adjust `8.3` to `8.2` if preferred):
```bash
sudo apt install -y \
  nginx postgresql postgresql-contrib redis-server \
  php8.3-fpm php8.3-cli php8.3-common \
  php8.3-pgsql php8.3-gd php8.3-curl php8.3-xml \
  php8.3-zip php8.3-mbstring php8.3-intl php8.3-imagick \
  php8.3-bcmath php8.3-gmp php8.3-apcu php8.3-redis
```

> [!NOTE] Required Modules
> `php8.3-pgsql` (`pdo_pgsql`) is mandatory for PostgreSQL. `opcache`, `apcu`, `redis`, `intl`, `bcmath`, `gmp`, and `imagick` are required for performance, background jobs, and previews.

---

## 3. PostgreSQL Setup
Create a UTF-8 role and database:
```bash
sudo -u postgres psql
```
```sql
CREATE USER nextcloud WITH ENCRYPTED PASSWORD 'strong_password_here';
CREATE DATABASE nextcloud TEMPLATE template0 ENCODING 'UTF8';
ALTER DATABASE nextcloud OWNER TO nextcloud;
GRANT ALL PRIVILEGES ON DATABASE nextcloud TO nextcloud;
\q
```

---

## 4. PHP-FPM & OPcache Configuration
In `/etc/php/8.3/fpm/php.ini` (and `/etc/php/8.3/cli/php.ini` where appropriate):
- `memory_limit = 512M` (minimum 512M for stability and upgrades).
- `upload_max_filesize = 512M` and `post_max_size = 512M`.
- Under `[opcache]`:
  ```ini
  opcache.enable=1
  opcache.interned_strings_buffer=16
  opcache.max_accelerated_files=10000
  opcache.memory_consumption=128
  opcache.save_comments=1
  opcache.revalidate_freq=1
  ```

In `/etc/php/8.3/fpm/pool.d/www.conf`, keep environment variables intact:
```ini
clear_env = no
env[PATH] = /usr/local/bin:/usr/bin:/bin
```
Enable APCu in CLI for `occ` and `cron.php` in `/etc/php/8.3/mods-available/apcu.ini`:
```ini
apc.enable_cli=1
```

Restart PHP-FPM:
```bash
sudo systemctl restart php8.3-fpm
```

---

## 5. Nginx Configuration
Create `/etc/nginx/sites-available/nextcloud`:

```nginx
upstream php-handler {
    server unix:/run/php/php8.3-fpm.sock;
}

server {
    listen 80;
    listen [::]:80;
    server_name cloud.example.com;

    location ^~ /.well-known/acme-challenge {
        default_type text/plain;
        root /var/www/nextcloud;
    }

    location / {
        return 301 https://$host$request_uri;
    }
}

server {
    listen 443 ssl;
    listen [::]:443 ssl;
    http2 on;
    server_name cloud.example.com;

    root /var/www/nextcloud;

    ssl_certificate /etc/letsencrypt/live/cloud.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/cloud.example.com/privkey.pem;

    client_max_body_size 512M;
    fastcgi_buffers 64 4K;

    add_header Strict-Transport-Security "max-age=15552000; includeSubDomains" always;

    index index.php index.html /index.php$request_uri;

    # Block internal directories and sensitive files
    location ~ ^/(?:build|tests|config|lib|3rdparty|templates|data)(?:$|/) {
        return 404;
    }
    location ~ ^/(?:\.|autotest|occ|issue|indie|db_|console) {
        return 404;
    }
    location ~ ^/(?:composer\.(?:json|lock)|package(?:-lock)?\.json|core/shipped\.json)$ {
        return 404;
    }

    # .well-known handling (CalDAV, CardDAV, WebFinger / OCM)
    location ^~ /.well-known {
        location = /.well-known/carddav { return 301 /remote.php/dav/; }
        location = /.well-known/caldav  { return 301 /remote.php/dav/; }
        location /.well-known/acme-challenge { try_files $uri $uri/ =404; }
        location /.well-known/pki-validation { try_files $uri $uri/ =404; }
        return 301 /index.php$request_uri;
    }

    location / {
        try_files $uri $uri/ /index.php$request_uri;
    }

    location ~ \.(?:css|js|svg|gif|png|jpg|ico|wasm|tflite|map)$ {
        try_files $uri /index.php$request_uri;
        add_header Cache-Control "public, max-age=15778460";
        access_log off;
    }

    location ~ \.woff2?$ {
        try_files $uri /index.php$request_uri;
        expires 7d;
        access_log off;
    }

    # Route PHP requests cleanly through index.php
    location ~ \.php(?:$|/) {
        rewrite ^/(?!index|remote|public|cron|core\/ajax\/update|status|ocs\/v[12]|updater\/.+|oc[ms]-provider\/.+|.+\/richdocumentscode\/) /index.php$request_uri;

        fastcgi_split_path_info ^(.+?\.php)(/.*)$;
        set $path_info $fastcgi_path_info;

        try_files $fastcgi_script_name =404;

        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param PATH_INFO $path_info;
        fastcgi_param HTTPS on;
        fastcgi_param HTTP_PROXY "";

        fastcgi_pass php-handler;
        fastcgi_intercept_errors on;
        fastcgi_request_buffering off;
        fastcgi_max_temp_file_size 0;
    }
}
```

Enable and verify:
```bash
sudo ln -s /etc/nginx/sites-available/nextcloud /etc/nginx/sites-enabled/
sudo nginx -t
sudo systemctl reload nginx
```

> [!NOTE] For `mesh_federation` (`proxy` mode & Internal CA)
> - When setting up DocumentServer proxying (`occ mesh:nginx:apply`, UI **Apply to Nginx**, or `bin/install-nginx-helper.sh`), `include /etc/nginx/conf.d/mf-locations.inc;` is added automatically inside this `server{}` block.
> - When using a private/corporate root `ca.crt`, also import it into Nextcloud: `sudo -u www-data php /var/www/nextcloud/occ security:certificates:import /usr/local/share/ca-certificates/corp-root-ca.crt`.

---

## 6. Deploying Nextcloud & Initial Setup

1. Download and extract Nextcloud into `/var/www/nextcloud`, then set ownership:
   ```bash
   sudo chown -R www-data:www-data /var/www/nextcloud
   ```
2. Install via `occ` against PostgreSQL:
   ```bash
   cd /var/www/nextcloud
   sudo -u www-data php occ maintenance:install \
     --database="pgsql" \
     --database-name="nextcloud" \
     --database-host="localhost" \
     --database-user="nextcloud" \
     --database-pass="strong_password_here" \
     --admin-user="admin" \
     --admin-pass="admin_password_here"
   ```
3. Set `trusted_domains` in `/var/www/nextcloud/config/config.php`:
   ```bash
   sudo -u www-data php occ config:system:set trusted_domains 0 --value="cloud.example.com"
   ```
4. Configure system `cron` (critical for background jobs and federation):
   ```bash
   sudo crontab -u www-data -e
   ```
   Add:
   ```cron
   */5 * * * * php -f /var/www/nextcloud/cron.php
   ```
   And switch Nextcloud to Cron mode:
   ```bash
   sudo -u www-data php occ background:cron
   ```

---

## 7. App Development Notes
- For local development, keep source code in `/code` and mount/copy into `/var/www/nextcloud/custom_apps/<app_id>`.
- In `config/config.php` for debugging:
  - `'debug' => true,`
  - `'loglevel' => 0,`
- Related note: [nextcloud-federation-analysis.md](nextcloud-federation-analysis.md)
