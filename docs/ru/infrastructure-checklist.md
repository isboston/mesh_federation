---
created: 2026-12-02
status: done
tags: [federation, infrastructure, checklist, pfsense, nginx, onlyoffice, nextcloud]
---

# Чеклист проверки инфраструктуры для стабильной работы `Mesh Federation`

> [!NOTE] Назначение документа
> Пошаговая проверка сети, шлюзов **pfSense**, **DNS**, **Nginx**, **PHP-FPM**, **PostgreSQL**, **OnlyOffice DocumentServer** и самого приложения `mesh_federation` перед запуском в опытно-промышленную эксплуатацию (включая закрытый контур без интернета).

---

## 1. Время, DNS и системные ресурсы (на каждом сервере)

### 1.1. Синхронизация времени (NTP)
Подписи S2S (`Ed25519` + timestamp/nonce) и JWT-токены OnlyOffice требуют единого времени на всех узлах.
```bash
timedatectl status
chronyc tracking   # или ntpq -p
```
- **Критерий:** расхождение часов между серверами — не более нескольких секунд; `System clock synchronized: yes`.

### 1.2. Разрешение доменных имён (Split-DNS / `/etc/hosts`)
Каждый сервер должен разрешать доменные имена **всех** остальных Nextcloud и DocumentServer (как со стороны браузеров клиентов, так и с самих серверов).
```bash
getent hosts nc1.corp.local ds1.corp.local nc2.corp.local ds2.corp.local
```
- **Критерий:** все домены разрешаются без таймаутов и указывают на корректные внутренние/шлюзовые IP.

### 1.3. Лимиты ОС и ресурсы под нагрузку
- На серверах с ожиданием 50–100+ одновременных редакторов на один файл:
  ```bash
  ulimit -n   # желательно 65536 в юните/контейнере Nginx и DocumentServer
  free -h
  nproc
  ```
- **Критерий:** для Master DocumentServer под ~300 одновременных пользователей в одной таблице выделено **8–16+ ГБ RAM** и **4–8+ vCPU**, увеличен `NODE_OPTIONS="--max-old-space-size=8192"`.

---

## 2. Сеть и шлюзы pfSense (между площадками)

### 2.1. Доступность S2S-маршрутов между серверами
С каждого сервера проверьте доступность остальных Nextcloud по домену:
```bash
curl -ik https://nc2.corp.local/index.php/apps/mesh_federation/s2s/v1/health
```
*(Если на pfSense/серверах самоподписанный TLS — убедитесь, что в `mesh_federation` включён `--allow-insecure-tls=1`.)*
- **Критерий:** HTTP-ответ от Nextcloud доходит (нет `Connection refused`, `Timeout` или блокировки pfSense), а `curl` без `-k` (или с включённым `allow_insecure_tls`) не упирается в фильтр.

### 2.2. Доступность DocumentServer через pfSense
С другого сервера проверьте healthcheck целевого DS:
```bash
curl -k https://ds1.corp.local/healthcheck
```
- **Критерий:** ответ `true` и код `200`.

### 2.3. WebSocket и таймауты на pfSense (HAProxy / Reverse Proxy)
Если перед серверами на pfSense работает обратный прокси:
- Разрешён проброс заголовков `Upgrade: websocket` и `Connection: Upgrade`.
- Таймауты туннеля/бэкенда (`timeout tunnel`, `server timeout`) выставлены не ниже **`3600s`** (иначе сессия OnlyOffice будет регулярно переподключаться).
- При TLS-терминации на pfSense передаются `X-Forwarded-Proto: https` и `X-Forwarded-Host`.

---

## 3. Nextcloud, `config.php`, PHP-FPM и PostgreSQL

### 3.1. Проверка `config.php`
Запустите встроенную проверку на каждом узле:
```bash
sudo -u www-data php /var/www/nextcloud/occ mesh:config:check --offline
```
Дополнительно проверьте в `/var/www/nextcloud/config/config.php`:
- `trusted_domains` содержит доменное имя этого узла (например, `nc1.corp.local`);
- при TLS-терминации на pfSense задано `'overwriteprotocol' => 'https'`;
- `'allow_local_remote_servers' => true`;
- `'has_internet_connection' => false` (для закрытого контура).
- При самоподписанных/корпоративных сертификатах от собственного `ca.crt`:
  - `ca.crt` добавлен в ОС (`update-ca-certificates`) **и** импортирован в Nextcloud (`sudo -u www-data php /var/www/nextcloud/occ security:certificates:import ...`), либо включена галочка `--allow-insecure-tls=1`;
  - в контейнер OnlyOffice DS на ВМ DS проброшены сгенерированный сертификат и корневой `ca.crt`;
  - на ПК и в браузерах пользователей установлен `ca.crt` (обязательно для работы режима `direct` по `https://`).

### 3.2. PHP-FPM и OPcache
```bash
php -i | grep -E "opcache.enable|memory_limit"
grep -E "pm\.max_children|pm =" /etc/php/*/fpm/pool.d/www.conf
```
- **Критерий:** `opcache.enable => On`, `pm.max_children` увеличен со стандартных `5` до **`40–80+`** (под нагрузку площадки), `memory_limit >= 512M`.

### 3.3. PostgreSQL
```bash
sudo -u postgres psql -c "SHOW max_connections;"
```
- **Критерий:** `max_connections >= 150..200` (с запасом под пул PHP-FPM и cron).

### 3.4. Фоновый Cron Nextcloud
Фоновые задачи `HealthCheckJob`, `SyncQueueJob` и `AutoForceSaveJob` работают через системный cron Nextcloud:
```bash
sudo crontab -u www-data -l
```
Если записи с `cron.php` нет — добавьте её и переключите Nextcloud на режим Cron:
```bash
(sudo crontab -u www-data -l 2>/dev/null; echo '*/5 * * * * php -f /var/www/nextcloud/cron.php') | sudo crontab -u www-data -
sudo -u www-data php /var/www/nextcloud/occ background:cron
```
- **Критерий:** `cron.php` запускается каждые 1–5 минут (`*/5 * * * * php -f /var/www/nextcloud/cron.php`), в админке Nextcloud выбран режим **Cron**.

---

## 4. Nginx (режим `proxy` и `upstream keepalive`)

На каждом узле после подключения пиров:
1. Сгенерируйте актуальный конфиг:
   ```bash
   sudo -u www-data php /var/www/nextcloud/occ mesh:nginx:config
   ```
2. Убедитесь, что блоки `map` и `upstream` (`keepalive 64`) лежат в `http{}` (`/etc/nginx/conf.d/mf-maps.conf`), а `location ^~ /mf-ds-proxy/...` — в `server{}` (`/etc/nginx/conf.d/mf-locations.inc`):
   ```bash
   ls -l /etc/nginx/conf.d/mf-maps.conf /etc/nginx/conf.d/mf-locations.inc
   sudo grep -Rn 'mf-locations.inc' /etc/nginx/sites-enabled/ /etc/nginx/conf.d/   # должен быть include внутри server{}
   grep -n 'worker_connections' /etc/nginx/nginx.conf
   ```
   Если файлов или include нет — выполните команды подключения из [[deployment-and-testing#1. Установка на боевые серверы (Ubuntu 22.04.5 + PHP-FPM 8.2/8.3 + Nginx + PostgreSQL 14+)]] (шаг 6) или настройте автоприменение по [[user-guide#Автоматическое применение Nginx-конфига (кнопка и автоприменение)]].
3. Проверьте синтаксис и работу прокси до каждого пира:
   ```bash
   sudo nginx -t
   curl -k https://nc1.corp.local/mf-ds-proxy/<NODE2_UID>/healthcheck
   ```
- **Критерий:** `nginx -t` без ошибок, проксированный `healthcheck` возвращает `true` (`HTTP 200`), в `nginx.conf` выставлено `worker_connections 4096;` (или выше).

---

## 5. OnlyOffice DocumentServer (отдельная ВМ Ubuntu 22.04 + Docker)

1. **Разделение ВМ Nextcloud и DS:**
   - Nextcloud (Ubuntu + Nextcloud 31 + PHP 8.2/8.3 + PostgreSQL 14+ + Nginx) и OnlyOffice DocumentServer (Ubuntu 22.04 + Docker-контейнер DS) работают на **разных ВМ**.
   - В `mesh_federation` поле `--ds-internal-url` указывает на адрес/порт ВМ DS (например, `http://ds1-vm.corp.local:8080`), **не** `127.0.0.1`.
   - С ВМ Nextcloud проверяется доступность своей (и при `proxy` — удалённых) ВМ DS: `curl -s http://ds1-vm.corp.local:8080/healthcheck` → `true`.
2. **Режим JWT совпадает с `mesh_federation`:**
   - Либо JWT включён и в DS (`local-production-linux.json` в контейнере), и в `mesh_federation` (`--ds-jwt-enabled=1` с тем же секретом);
   - Либо отключён на обеих сторонах (`--ds-jwt-enabled=0`).
3. **`autoAssembly` включён** в смонтированном `local-production-linux.json`:
   ```json
   "autoAssembly": { "enable": true, "interval": "2m", "step": "1m" }
   ```
4. **Обратная связь DS-ВМ -> Nextcloud-ВМ:** контейнер DocumentServer на своей ВМ должен иметь сетевой доступ к `base_url` своего Nextcloud (для скачивания файла по `onlyoffice/download/...` и отправки callback `onlyoffice/callback/...`).

---

## 6. Финальная проверка самого модуля `mesh_federation`

1. **Статус топологии на каждом узле:**
   ```bash
   sudo -u www-data php /var/www/nextcloud/occ mesh:status
   ```
   - Все пиры имеют статус `online`, задержка `latency_ms` адекватная, `links` настроены в `proxy`.
2. **Сквозной тест с реальным пользователем:**
   - Обычный пользователь на ведомом сервере **не видит** иконку `Mesh Federation` в верхнем меню и получает `403` при переходе на `/apps/mesh_federation/`.
   - Админ публикует тестовую таблицу `.xlsx` на Server-1 (с политикой `manual_branch` или `priority_quorum`) и шарит её группе пользователей на Server-2..N.
   - У пользователей на всех серверах появляется папка **`Federation`** в Файлах.
   - При клике по файлу в `Federation` открывается редактор OnlyOffice, курсоры пользователей с разных серверов видны в реальном времени, а после закрытия/ForceSave счётчик `Rev` увеличивается и реплицируется на остальные серверы.
3. **Тест обрыва сети (для выбранной политики):**
   - При `manual_branch`: временно отключите связь до Master -> остальные серверы не перехватывают Master -> восстановите связь -> работа в общей сессии возобновляется.

---

## Связанные заметки
- [[deployment-and-testing]]
- [[user-guide]]
- [[architecture-spec]]
