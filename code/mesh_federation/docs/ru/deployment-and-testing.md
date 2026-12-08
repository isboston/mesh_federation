---
created: 2026-11-28
status: done
tags: [federation, nextcloud_app, deployment, testing, docker, ubuntu]
---

# Развёртывание и тестирование `mesh_federation`

## 1. Установка на боевые серверы (Ubuntu 22.04.5 + PHP-FPM 8.2/8.3 + Nginx + PostgreSQL 14+)

1. Подготовьте базовый стек по инструкции [[nextcloud-ubuntu-22.04-setup]] на каждом из $N$ серверов (с установленным OnlyOffice DocumentServer с включённым JWT и `autoAssembly`).
2. Скопируйте (или смонтируйте) каталог `code/mesh_federation` в `/var/www/nextcloud/custom_apps/mesh_federation` с владельцем `www-data:www-data`.
3. Включите приложение и инициализируйте узел на каждом сервере:
   ```bash
   sudo -u www-data php /var/www/nextcloud/occ app:enable mesh_federation
   sudo -u www-data php /var/www/nextcloud/occ mesh:node:init \
     --name="Office-1" \
     --base-url="https://nc1.example.com" \
     --ds-public-url="https://ds1.example.com" \
     --ds-internal-url="http://ds1-vm.corp.local:8080" \
     --ds-jwt-secret="YOUR_DS_JWT_SECRET"
   ```
   Команда выведет `node_uid`, `public_key` и `bootstrap_token`.

> [!IMPORTANT] Если OnlyOffice DS на отдельной ВМ с Docker
> В боевой инсталляции Nextcloud стоит нативно на своей ВМ, а **DocumentServer — в Docker-контейнере на отдельной ВМ Ubuntu 22.04, своей для каждого узла** (связка «ВМ Nextcloud + ВМ DS»). Тогда:
> - `--ds-internal-url` — адрес **ВМ с DS** и опубликованный порт контейнера, например `http://ds1-vm.corp.local:8080` (или `http://192.168.10.21:8080`). **Нельзя** указывать `http://127.0.0.1:8080` — это адрес самой ВМ Nextcloud, где DS нет.
> - `--ds-public-url` — браузерный адрес DS (например, `https://ds1.example.com`), используется в режиме `direct` и как fallback.
> - Nginx-upstream в режиме `proxy` на узлах Nextcloud будет указывать на `ds_internal_url`, т.е. на ВМ с DS — убедитесь, что фаервол разрешает Nextcloud-ВМ → DS-ВМ по этому порту (HTTP + WebSocket). Проверка с ВМ Nextcloud: `curl -s http://ds1-vm.corp.local:8080/healthcheck` → должно вернуть `true`.
> - Контейнер DS должен иметь сетевой доступ к `base_url` своего Nextcloud (скачивание файла и callback) — проверьте с DS-ВМ: `curl -k https://nc1.example.com/index.php/apps/mesh_federation/s2s/v1/health`.
> - JWT-секрет и `autoAssembly` настраиваются в `local-production-linux.json`, смонтированном в контейнер на DS-ВМ (см. раздел 2).
4. Свяжите любые нужные узлы между собой (граф связей произвольный):
   ```bash
   sudo -u www-data php /var/www/nextcloud/occ mesh:peer:add \
     --url="https://nc2.example.com" \
     --token="<BOOTSTRAP_TOKEN_OF_NC2>" \
     --mode="proxy"
   ```
5. Для приватных/VPN-сетей разрешите исходящие S2S-запросы в Nextcloud:
   ```bash
   sudo -u www-data php /var/www/nextcloud/occ config:system:set allow_local_remote_servers --value=true --type=boolean
   ```
6. Для режима `proxy` (проксирование чужого DS через локальный Nginx площадки) проще всего выполнить разовую установку помощника:
   - **Через веб-интерфейс:** вкладка **«Nginx Proxy» → «Применить к Nginx»** (при первом запуске запросит логин/пароль sudo-пользователя ОС, настроит `mf-nginx-apply`, `sudoers` и `include mf-locations.inc` в vhost; дальше всё применяется автоматически без пароля).
   - **Либо одной командой по SSH:**
     ```bash
     sudo bash /var/www/nextcloud/custom_apps/mesh_federation/bin/install-nginx-helper.sh
     ```
   - *(Альтернатива — ручная раскладка без помощника:)*
     ```bash
     sudo -u www-data php /var/www/nextcloud/occ mesh:nginx:config --maps | sudo tee /etc/nginx/conf.d/mf-maps.conf > /dev/null
     sudo -u www-data php /var/www/nextcloud/occ mesh:nginx:config --locations | sudo tee /etc/nginx/conf.d/mf-locations.inc > /dev/null

     # РАЗОВО: найти файл vhost Nextcloud и подключить .inc внутри server{}
     sudo grep -rl 'nc1.example.com' /etc/nginx/sites-enabled/ /etc/nginx/conf.d/
     sudo grep -q 'mf-locations.inc' /etc/nginx/sites-enabled/nextcloud || \
       sudo sed -i '/server_name .*nc1\.example\.com/a\    include /etc/nginx/conf.d/mf-locations.inc;' /etc/nginx/sites-enabled/nextcloud
     sudo nginx -t && sudo systemctl reload nginx
     ```
   Расширение `.inc` обязательно, чтобы `include /etc/nginx/conf.d/*.conf;` на уровне `http{}` не подхватывал `location`-блоки.

### Обновление приложения на живых серверах (ВМ, без Docker)

> [!IMPORTANT] Область применения
> Боевая инсталляция — это **отдельные ВМ с нативным стеком Nextcloud** (Ubuntu 22.04 + Nextcloud 31 + PHP-FPM 8.2/8.3 + PostgreSQL 14+ + Nginx, без контейнеров); **на каждый узел Nextcloud приходится своя отдельная ВМ Ubuntu 22.04 с Docker для OnlyOffice DocumentServer** (связка «ВМ Nextcloud + ВМ DS»). Скрипты `generate_cluster.py` / `bootstrap_cluster.py` и инструкция про повторный bootstrap ниже относятся **только к Docker-стенду** и на боевых ВМ не используются.

Порядок обновления `mesh_federation` на каждом боевом сервере:

```bash
# 1. На машине разработки собрать свежий архив (синхронизирует и документацию)
python code/build_package.py        # → code/dist/mesh_federation-<version>.tar.gz

# 2. Перенести архив на сервер
scp code/dist/mesh_federation-<version>.tar.gz user@nc1:/tmp/

# 3. На сервере: заменить каталог приложения (в нём только код и docs, данные федерации — в PostgreSQL)
sudo rm -rf /var/www/nextcloud/custom_apps/mesh_federation
sudo tar -xzf /tmp/mesh_federation-<version>.tar.gz -C /var/www/nextcloud/custom_apps/
sudo chown -R www-data:www-data /var/www/nextcloud/custom_apps/mesh_federation

# 4. Включить/обновить приложение и применить новые миграции БД (если есть)
sudo -u www-data php /var/www/nextcloud/occ app:enable mesh_federation
sudo -u www-data php /var/www/nextcloud/occ upgrade

# 5. Сбросить OPcache, чтобы PHP-FPM подхватил новый код
sudo systemctl reload php8.2-fpm    # или php8.3-fpm — по версии на сервере
```

Данные федерации (`mf_nodes`, `mf_resources`, `mf_shares`, ключи Ed25519, `node_uid`) хранятся в PostgreSQL и при замене каталога приложения **не затрагиваются** — повторная инициализация узла не нужна.

**Обновление самого DocumentServer (отдельная ВМ с Docker):**
```bash
# на ВМ с DS
docker pull onlyoffice/documentserver:<tag>     # или onlyoffice/documentserver-unlimited
docker compose up -d                            # пересоздать контейнер с новым образом
```
Смонтированный `local-production-linux.json` (JWT, `autoAssembly`) сохраняется между обновлениями. После обновления DS проверьте `curl -k https://ds1.../healthcheck` → `true` и доступность DS с ВМ Nextcloud по `ds_internal_url`.

**После обновления кода или изменения топологии на каждом узле с proxy-связями (включая мастер) обновите Nginx-сниппет:**
```bash
# Перегенерировать сниппет и разложить по файлам (include в server{} уже настроен
# при установке — см. раздел 1, шаг 6; если нет — выполните его разовые команды)
sudo -u www-data php /var/www/nextcloud/occ mesh:nginx:config > /tmp/mf-snippet.txt
sed -n '1,/^# 2)/p' /tmp/mf-snippet.txt | sed '$d' | sudo tee /etc/nginx/conf.d/mf-maps.conf > /dev/null
sed -n '/^# 2)/,$p' /tmp/mf-snippet.txt | sudo tee /etc/nginx/conf.d/mf-locations.inc > /dev/null
sudo nginx -t && sudo systemctl reload nginx
```

> [!TIP] Автоматическое применение из UI
> После разовой установки помощника (`bin/mf-nginx-apply` + sudoers, см. [[user-guide#Автоматическое применение Nginx-конфига (кнопка и автоприменение)]]) этот шаг выполняется кнопкой **«Применить к Nginx»** или автоматически при смене режимов связей — лазить на ВМ и править файлы вручную больше не нужно.

**Проверка после обновления на каждом узле:**
```bash
sudo -u www-data php /var/www/nextcloud/occ mesh:status          # пиры online, версии/связи актуальны
curl -k https://nc2.corp.local/mf-ds-proxy/<UID1>/healthcheck    # ожидается: true (прокси до DS мастера)
```

> [!TIP] Порядок обновления нескольких серверов
> Обновляйте узлы по очереди (сначала ведомые, затем мастер, либо наоборот — протокол S2S совместим в пределах одной MINOR-версии). Пока узел обновляется, его пользователи временно видят `readonly_fallback` для федеративных документов с мастером на другом сервере — это штатное поведение, данные не теряются.

---

## 2. Настройка `autoAssembly` в OnlyOffice DocumentServer
На каждом узле в `/etc/onlyoffice/documentserver/local.json` (или в Docker `local-production-linux.json`) должен быть включён фоновый `autoAssembly`:
```json
{
  "services": {
    "CoAuthoring": {
      "autoAssembly": {
        "enable": true,
        "interval": "2m",
        "step": "1m"
      }
    }
  }
}
```
Это гарантирует сброс промежуточных правок (`status = 6`) на диск Master-узла каждые ~2 минуты и немедленную репликацию на резервные серверы, даже если документ открыт в браузере целый день.

> [!NOTE] DS в Docker на отдельной ВМ
> Если DocumentServer развёрнут контейнером на отдельной ВМ, правьте **смонтированный** `local-production-linux.json` на этой ВМ (том, проброшенный в `/etc/onlyoffice/documentserver/local-production-linux.json`), затем пересоздайте/перезапустите контейнер: `docker restart <ds_container>` (или `docker compose up -d` в каталоге с compose-файлом DS). JWT-секрет в этом же файле (`services.CoAuthoring.secret`) должен совпадать с `--ds-jwt-secret` узла Nextcloud.

---

## 3. Запуск многоузлового тестового стенда (Docker)
В `code/dev-cluster` находится генератор стенда для любого числа $N$ серверов:

```bash
cd code/dev-cluster

# 1. Сгенерировать docker-compose для 5 независимых узлов (можно --nodes 3, 7 и т.д.)
python3 generate_cluster.py --nodes 5

# 2. Поднять контейнеры (PostgreSQL 14 + Redis + Nextcloud 31 FPM + Nginx + Cron + OnlyOffice DS)
docker compose up -d

# 3. Инициализировать все узлы, связать граф в режиме proxy и перезагрузить Nginx
python3 bootstrap_cluster.py --nodes 5 --topology partial --mode proxy

# 4. Запустить интеграционные тесты (проверка единого document.key, шаринга и failover при падении Node-1)
python3 tests/test_mesh_federation.py --nodes 5

# 5. Запустить расширенные сценарные тесты (manual_branch readonly fallback, локальный ре-шаринг, удаление шар, OCS-синхронизация)
python3 tests/test_scenarios.py
```

### Развёртывание стенда в VirtualBox (Windows)
Для запуска кластера в изолированной Ubuntu-ВМ используйте `code/dev-cluster/vm/provision_vm.py`:
```powershell
python code/dev-cluster/vm/provision_vm.py --base-dir "D:\VirtualBox_Vms" --base-port 9080
```
- Опция `--base-port` (по умолчанию `8080`) сдвигает проброс портов на хост (`base+1..5` для Nextcloud и `base+101..105` для OnlyOffice DS), если порт `8081` занят.
- На ВМ с 8 ГБ RAM рекомендуется поднимать узлы последовательно (`docker compose up -d nc1-db nc1-redis nc1-app nc1-web nc1-cron ds1`, затем `nc2` и `nc3`), чтобы избежать пиковой нагрузки при одновременной инициализации нескольких OnlyOffice DocumentServer.
- При инициализации кластера передавайте тот же базовый порт в `bootstrap_cluster.py --base-port 9080` и тесты `--base-port 9080`.

### Повторный запуск bootstrap на живом Docker-стенде (обновление кода / топологии)

> [!NOTE] Где что лежит
> Внутри ВМ `mesh-docker` код стенда находится в `/opt/mesh-federation/` (`mesh_federation/` + `dev-cluster/` с `docker-compose.yml` и `generated/`), владелец — `ubuntu`, доступ по SSH: `ubuntu@127.0.0.1`, порт `2222`, ключ `~/.ssh/mesh_docker_ed25519`. Bootstrap и тесты используют `docker compose exec`, поэтому запускаются **внутри ВМ**, а не на Windows-хосте.

Полный цикл обновления живого стенда с Windows-хоста (Git Bash):

```bash
cd /d/projects/federation

# 1. Синхронизировать свежий код приложения и скрипты в ВМ
#    (scp -r сливает каталоги поверх существующих; docker-compose.yml и generated/ в ВМ не затрагиваются)
scp -i ~/.ssh/mesh_docker_ed25519 -P 2222 -r \
  code/mesh_federation code/dev-cluster \
  ubuntu@127.0.0.1:/opt/mesh-federation/

# 2. Зайти в ВМ
ssh -i ~/.ssh/mesh_docker_ed25519 -p 2222 ubuntu@127.0.0.1

# 3. Внутри ВМ: повторить bootstrap с параметрами ВАШЕГО стенда
cd /opt/mesh-federation/dev-cluster
python3 bootstrap_cluster.py --nodes 3 --topology partial --mode proxy --base-port 9080

# 4. Прогнать тесты (тоже внутри ВМ — они останавливают/поднимают контейнеры через docker compose)
python3 tests/test_mesh_federation.py --nodes 3 --base-port 9080
python3 tests/test_scenarios.py --base-port 9080
```

**Что делает повторный bootstrap на уже работающем стенде:**
1. Копирует свежее приложение из смонтированного `/opt/mesh_federation` в `custom_apps/mesh_federation` каждого контейнера, включает его и выполняет `occ upgrade` (обязательно при смене версии приложения — иначе команды `mesh:*` недоступны до апгрейда).
2. Повторно выполняет `mesh:node:init` — команда **идемпотентна**: существующий узел обновляется, `node_uid` и ключи Ed25519 сохраняются, ресурсы и шары не трогаются.
3. Повторно выполняет `mesh:peer:add` для всех рёбер топологии — существующие связи обновляются (в т.ч. режим `proxy`/`direct`), новые добавляются.
4. Перегенерирует Nginx-сниппеты (`mesh:nginx:config`), раскладывает их в `generated/node{i}/nginx/` и делает `nginx -s reload` в каждом `nc{i}-web`.

> [!IMPORTANT] Когда нужен не только bootstrap
> - **Изменился код приложения или режимы/рёбра связей** → достаточно шагов 1–3 выше.
> - **Меняется число узлов (`--nodes`) или порты** → сначала перегенерировать compose: `python3 generate_cluster.py --nodes N`, затем `docker compose up -d` (новые контейнеры), и только потом bootstrap. На ВМ с 8 ГБ RAM поднимайте узлы последовательно (см. выше).
> - **Связь переключена `direct` ↔ `proxy` только через UI** → полный bootstrap не обязателен: на затронутых узлах достаточно перегенерировать сниппет и обновить `mf-maps.conf` / `mf-locations.inc` (готовые команды — в разделе «Обновление приложения на живых серверах», блок обновления Nginx-сниппета), либо нажать «Применить к Nginx» при установленном помощнике. Bootstrap автоматизирует именно этот шаг для всех узлов сразу.

> [!WARNING] Оговорки
> - `scp -r` не удаляет в ВМ файлы, которых больше нет на хосте, — при удалении файлов из приложения убирайте их в ВМ вручную.
> - Параметры `--nodes`, `--topology`, `--mode`, `--base-port` должны соответствовать реально поднятому стенду (текущий стенд в ВМ: 3 узла, `partial`, `proxy`, base-port `9080`, порты Nextcloud `9081–9083`, DS `9181–9183`).
> - Тест `test_mesh_federation.py` намеренно останавливает `nc1-web` для проверки failover — не запускайте его во время ручной работы пользователей в стенде.

**Проверка после обновления (с Windows-хоста):**
```bash
# версия приложения в контейнере должна совпасть с info.xml на хосте
ssh -i ~/.ssh/mesh_docker_ed25519 -p 2222 ubuntu@127.0.0.1 \
  "docker exec dev-cluster-nc2-app-1 grep -o '<version>[^<]*' /var/www/html/custom_apps/mesh_federation/appinfo/info.xml"

# прокси-маршрут до DS мастера работает (UID1 берётся из occ mesh:status или UI «Узлы и связи»)
curl -s http://localhost:9082/mf-ds-proxy/<UID1>/healthcheck   # ожидается: true
```

---

## 4. Тюнинг под высокую нагрузку (100+ одновременных пользователей на узел)

Когда одну таблицу редактируют по ~100 пользователей с каждого из нескольких серверов (например, 300–500 человек одновременно), все браузеры подключаются к **одному Active Master DocumentServer** (в режиме `proxy` — через локальные Nginx своих площадок с `upstream keepalive 64`).

### Что уже оптимизировано в `mesh_federation`
- **Nginx Upstream Keepalive (`NginxConfigService`):** для каждого DS создаётся `upstream mf_ds_<slug>` с `keepalive 64` и `proxy_set_header Connection $mf_proxy_connection` (пустой строкой для HTTP и `upgrade` для WebSocket), что убирает лишние TCP/TLS handshake при массовом открытии редактора.
- **Неблокирующий callback (`OnlyofficeService::handleCallback`):** при наличии `fastcgi_finish_request()` ответ `{"error":0}` отдаётся DocumentServer сразу после постановки задач в `mf_sync_queue`, а рассылка файла пирам выполняется уже после закрытия HTTP-соединения.
- **Потоковая передача крупных файлов (до 5 ГБ+ без загрузки в RAM):** файлы размером более 4 МБ автоматически передаются по протоколу `transfer_mode: "pull"` (`S2sClient::downloadToTempFile` через `'sink'` на диск + `StorageService::buildDownloadResponse` через `StreamResponse` с заголовком `X-Accel-Buffering: no`), с проверкой `hash_file('sha256')`. Для работы с архивами до 5 ГБ в продакшене задайте в Nginx `client_max_body_size 10G;` (для WebDAV PUT), в PHP-FPM — `request_terminate_timeout = 3600s`, и убедитесь, что в `/tmp` (`sys_temp_dir`) на узлах-получателях достаточно свободного места под временный файл реплики.
- **Снижение нагрузки на БД (`CryptoService::consumeNonce`):** очистка устаревших одноразовых nonce выполняется вероятностно (`1/50` запросов), а не на каждый S2S-вызов.

### Обязательный тюнинг серверов
1. **Master OnlyOffice DocumentServer** (главное узкое место — один процесс Node.js `docservice` на одну открытую таблицу):
   - Выделите **8–16+ ГБ RAM** и **4–8+ vCPU** на узел, который может выступать Master для массовых таблиц.
   - Увеличьте лимит памяти Node.js (`NODE_OPTIONS="--max-old-space-size=8192"`) и файловых дескрипторов (`ulimit -n 65536`).
   - Если в одной таблице работают **более ~300–500 человек одновременно**, рекомендуется либо распределять разные таблицы между разными Master-узлами, либо использовать **OnlyOffice Enterprise Cluster** (Redis + RabbitMQ + общее хранилище).
2. **Nginx (все узлы в режиме `proxy`):**
   - `worker_processes auto;` и `worker_connections 4096;` (или выше):
     ```bash
     grep -n 'worker_processes\|worker_connections' /etc/nginx/nginx.conf
     sudo sed -i 's/worker_connections .*/worker_connections 4096;/' /etc/nginx/nginx.conf
     sudo nginx -t && sudo systemctl reload nginx
     ```
   - Оба сгенерированных файла (`mf-maps.conf` в `http{}`, `mf-locations.inc` в `server{}`) уже подключены, если выполнен шаг 6 раздела 1; команды для подключения — там же.
3. **PHP-FPM (все узлы Nextcloud):**
   - Увеличьте `pm.max_children` со стандартных `5` до `50–80+` (с учётом доступной RAM; путь зависит от версии PHP — 8.2 или 8.3):
     ```bash
     sudo sed -i 's/^pm.max_children = .*/pm.max_children = 60/' /etc/php/8.2/fpm/pool.d/www.conf
     sudo systemctl reload php8.2-fpm    # или php8.3-fpm
     ```
   - OPcache должен быть включён (`opcache.enable=1` в `/etc/php/8.2/fpm/php.ini`); проверка: `grep -n '^opcache.enable' /etc/php/8.2/fpm/php.ini`.
4. **PostgreSQL:**
   - Проверьте `max_connections` (не ниже `150–200`, чтобы выдерживать пул PHP-FPM + фоновые cron-задачи):
     ```bash
     sudo -u postgres psql -c 'SHOW max_connections;'
     # если меньше 150 — поднять (нужен перезапуск PostgreSQL):
     sudo -u postgres psql -c 'ALTER SYSTEM SET max_connections = 200;'
     sudo systemctl restart postgresql
     ```
5. **Планирование для 7–8 серверов и до ~300 пользователей:**
   - **Кворум (`priority_quorum`):** для $K$ участников ресурса кворум равен $\lfloor K/2 \rfloor + 1$ (4 из 7, или 5 из 8). При чётном числе серверов (8) разделение сети ровно 4 на 4 переведёт обе половины в `readonly` (защита от split-brain), поэтому для критичных к отказу канала ресурсов предпочтительнее нечётное число участников (например, 7).
   - **Распределение Master:** публикуйте разные массовые таблицы на разных серверах, чтобы нагрузка на `docservice` распределялась равномерно между всеми узлами.
   - **Интервал `autoAssembly`:** при 6–7 получателях репликации для крупных `.xlsx` оптимален интервал `2m–5m`, чтобы не перегружать межсерверный канал.

---

## 5. Развёртывание в закрытой сети без выхода в интернет (Air-Gapped)

Приложение `mesh_federation` **не содержит внешних интернет-зависимостей** (нет CDN-скриптов/шрифтов, не требует `composer` или `npm` на целевых серверах).

### Что нужно скачать заранее и перенести в закрытый контур
1. **Код приложения:** скопируйте каталог `code/mesh_federation` в `/var/www/nextcloud/custom_apps/mesh_federation` (`chown -R www-data:www-data`) и включите командой `occ app:enable mesh_federation`.
2. **Коннектор `onlyoffice` (если используется для личных файлов):** скачайте релизный архив `.tar.gz` заранее, перенесите и распакуйте в `custom_apps/onlyoffice`, затем выполните `occ app:enable onlyoffice`.
3. **Стек / контейнеры:** при использовании Docker заранее выгрузите образы через `docker save` и загрузите в закрытом контуре через `docker load` (при пакетной установке на Ubuntu подготовьте локальный `apt`-репозиторий или `.deb`-пакеты).

### Обязательные настройки Nextcloud и инфраструктуры без интернета
1. **Отключите внешние запросы Nextcloud и разрешите внутреннюю сеть:**
   ```bash
   sudo -u www-data php /var/www/nextcloud/occ config:system:set has_internet_connection --value=false --type=boolean
   sudo -u www-data php /var/www/nextcloud/occ config:system:set allow_local_remote_servers --value=true --type=boolean
   ```
   `has_internet_connection => false` предотвращает зависания админки и фоновых задач при попытках обратиться к App Store и проверке обновлений.
2. **Внутренний DNS / `/etc/hosts`:** все серверы должны разрешать `base_url` и `ds_internal_url` (или `ds_public_url`) друг друга по внутреннему DNS или `/etc/hosts`. Если DNS нет — добавьте записи на каждом сервере (замените IP/имена на свои):
   ```bash
   echo '192.168.10.11 nc1.example.com' | sudo tee -a /etc/hosts
   echo '192.168.10.21 ds1-vm.corp.local' | sudo tee -a /etc/hosts
   getent hosts nc1.example.com    # проверка: должен вернуть IP
   ```
3. **Корпоративный УЦ (`ca.crt`) и самоподписанный TLS:**
   Если инфраструктура использует собственный корневой сертификат (`ca.crt`) для выпуска сертификатов ВМ Nextcloud и DS, для корректной работы **обоих режимов (`proxy` и `direct`)** настройте доверие в трёх точках:
   - **Рабочие станции / браузеры пользователей:** установите `ca.crt` в хранилище доверенных корневых сертификатов ОС и браузеров (обязательно для `direct`, иначе браузер заблокирует обращение к `ds_public_url` с ошибкой сертификата; при `proxy` браузер общается только со своим Nextcloud).
   - **ВМ Nextcloud (ОС + CA-бандл Nextcloud):** помимо системного хранилища, Nextcloud использует собственный `ca-bundle.crt`, поэтому выполните **обе** команды:
     ```bash
     sudo cp ca.crt /usr/local/share/ca-certificates/corp-root-ca.crt
     sudo update-ca-certificates
     sudo -u www-data php /var/www/nextcloud/occ security:certificates:import /usr/local/share/ca-certificates/corp-root-ca.crt
     ```
     *(Либо как временный/запасной вариант для S2S и DS включите `--allow-insecure-tls=1` / галочку **«Разрешить самоподписанные HTTPS-сертификаты (S2S / DS)»** в UI узла — обратите внимание, что эта галочка действует только на серверные запросы PHP, но не на браузеры.)*
   - **Контейнер OnlyOffice DS (отдельная ВМ с Docker):** пробросьте в контейнер DS сгенерированные сертификаты сервера и корневой `ca.crt` (чтобы DS доверял `https://` адресу Nextcloud при скачивании документа и отправке callback).
4. **Синхронизация времени (внутренний NTP):** подписи S2S-запросов (`Ed25519` + timestamp/nonce) и JWT-токены OnlyOffice требуют единого времени на всех узлах. Настройте синхронизацию с внутренним NTP-сервером на каждом сервере (замените `ntp.corp.local` на свой):
   ```bash
   printf '[Time]\nNTP=ntp.corp.local\n' | sudo tee /etc/systemd/timesyncd.conf
   sudo systemctl restart systemd-timesyncd
   timedatectl status    # проверка: System clock synchronized: yes, NTP service: active
   ```

---

## Связанные заметки
- [[infrastructure-checklist]]
- [[user-guide]]
- [[architecture-spec]]
- [[onlyoffice-federation-problem-analysis]]
- [[nextcloud-ubuntu-22.04-setup]]
