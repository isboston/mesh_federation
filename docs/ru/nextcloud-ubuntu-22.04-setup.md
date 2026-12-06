---
created: 2026-11-28
status: done
tags: [federation, nextcloud_app, ubuntu, nginx, php-fpm, postgresql]
---

# Установка Nextcloud на Ubuntu 22.04.5 (PHP-FPM + Nginx + PostgreSQL)

## 1. Системные требования и версии пакетов
- **ОС:** Ubuntu 22.04.5 LTS (Jammy Jellyfish).
- **PHP:**
  - В стандартных репозиториях Ubuntu 22.04 поставляется **PHP 8.1** (подходит только для устаревших веток Nextcloud вроде NC 28–30).
  - Современные версии Nextcloud требуют **PHP 8.2, 8.3, 8.4 или 8.5**. Для установки актуального PHP на Ubuntu 22.04 рекомендуется использовать PPA `ondrej/php`.
- **PostgreSQL:**
  - В Ubuntu 22.04 по умолчанию доступен **PostgreSQL 14**, который официально поддерживается Nextcloud (поддерживаются версии 12–18 в зависимости от релиза NC).
- **Веб-сервер:** Nginx + PHP-FPM (взаимодействие через Unix-сокет `/run/php/php8.x-fpm.sock`).

---

## 2. Подготовка окружения и установка пакетов

### Добавление PPA для PHP (если требуется PHP 8.2 / 8.3+)
```bash
sudo apt update
sudo apt install -y software-properties-common ca-certificates lsb-release apt-transport-https
sudo add-apt-repository -y ppa:ondrej/php
sudo apt update
```

### Установка Nginx, PostgreSQL, PHP-FPM и расширений
Пример для PHP 8.3 (замените `8.3` на нужную поддерживаемую версию):
```bash
sudo apt install -y \
  nginx postgresql postgresql-contrib redis-server \
  php8.3-fpm php8.3-cli php8.3-common \
  php8.3-pgsql php8.3-gd php8.3-curl php8.3-xml \
  php8.3-zip php8.3-mbstring php8.3-intl php8.3-imagick \
  php8.3-bcmath php8.3-gmp php8.3-apcu php8.3-redis
```

> [!NOTE] Обязательные модули
> Для работы с PostgreSQL критически важен `php8.3-pgsql` (`pdo_pgsql`). Для производительности и корректной работы фоновых задач и превью необходимы `opcache`, `apcu`, `redis`, `intl`, `bcmath`, `gmp`, `imagick`.

---

## 3. Настройка PostgreSQL
Создаём пользователя и базу данных с кодировкой UTF-8:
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

## 4. Настройка PHP-FPM и OPcache
В файле `/etc/php/8.3/fpm/php.ini` (и при необходимости в `/etc/php/8.3/cli/php.ini`):
- `memory_limit = 512M` (минимум 512M для стабильной работы и обновлений).
- `upload_max_filesize = 512M` и `post_max_size = 512M`.
- В блоке `[opcache]`:
  ```ini
  opcache.enable=1
  opcache.interned_strings_buffer=16
  opcache.max_accelerated_files=10000
  opcache.memory_consumption=128
  opcache.save_comments=1
  opcache.revalidate_freq=1
  ```

В пуле `/etc/php/8.3/fpm/pool.d/www.conf` раскомментировать передачу переменных окружения (важно для `occ` и внешних утилит):
```ini
clear_env = no
env[PATH] = /usr/local/bin:/usr/bin:/bin
```
Для APCu в CLI (чтобы работал `occ` и `cron.php` без ошибок кэширования) добавить в `/etc/php/8.3/mods-available/apcu.ini`:
```ini
apc.enable_cli=1
```

Перезапуск PHP-FPM:
```bash
sudo systemctl restart php8.3-fpm
```

---

## 5. Конфигурация Nginx
Создать конфиг `/etc/nginx/sites-available/nextcloud`:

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

    # Блокировка доступа к служебным директориям и файлам
    location ~ ^/(?:build|tests|config|lib|3rdparty|templates|data)(?:$|/) {
        return 404;
    }
    location ~ ^/(?:\.|autotest|occ|issue|indie|db_|console) {
        return 404;
    }
    location ~ ^/(?:composer\.(?:json|lock)|package(?:-lock)?\.json|core/shipped\.json)$ {
        return 404;
    }

    # Обработка .well-known (CalDAV, CardDAV, WebFinger / OCM)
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

    # Важно для федерации: маршруты ocs/v[12] и oc[ms]-provider должны корректно доходить до PHP-FPM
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

Активация и проверка:
```bash
sudo ln -s /etc/nginx/sites-available/nextcloud /etc/nginx/sites-enabled/
sudo nginx -t
sudo systemctl reload nginx
```

> [!NOTE] Для `mesh_federation` (режим `proxy` и внутренний УЦ)
> - При настройке проксирования DocumentServer (`occ mesh:nginx:apply` или `bin/install-nginx-helper.sh`) в блок `server{}` этого vhost автоматически добавляется строка `include /etc/nginx/conf.d/mf-locations.inc;`.
> - При использовании корпоративного корневого `ca.crt` дополнительно импортируйте его в Nextcloud: `sudo -u www-data php /var/www/nextcloud/occ security:certificates:import /usr/local/share/ca-certificates/corp-root-ca.crt`.

---

## 6. Развёртывание Nextcloud и первичная инициализация

1. Скачать архив Nextcloud (или клонировать репозиторий для разработки), распаковать в `/var/www/nextcloud`, выставить права:
   ```bash
   sudo chown -R www-data:www-data /var/www/nextcloud
   ```
2. Установить через `occ` с подключением к PostgreSQL:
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
3. Настроить `trusted_domains` в `/var/www/nextcloud/config/config.php`:
   ```bash
   sudo -u www-data php occ config:system:set trusted_domains 0 --value="cloud.example.com"
   ```
4. Настроить системный `cron` (критически важно для корректной работы фоновых задач и федерации):
   ```bash
   sudo crontab -u www-data -e
   ```
   Добавить строку:
   ```cron
   */5 * * * * php -f /var/www/nextcloud/cron.php
   ```
   И переключить режим в Nextcloud:
   ```bash
   sudo -u www-data php occ background:cron
   ```

---

## 7. Примечания для разработки своего приложения (Dev-окружение)
- Для локальной разработки удобно держать исходный код приложения в отдельной директории (в нашем случае `/code`) и монтировать/симлинковать его в `/var/www/nextcloud/apps/<app_id>` (или `custom_apps/<app_id>`).
- В `config/config.php` для отладки рекомендуется включить:
  - `'debug' => true,`
  - `'loglevel' => 0,`
- Связанная заметка: [[nextcloud-federation-analysis]]
