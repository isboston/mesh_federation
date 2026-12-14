/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

(() => {
    'use strict';

    const STORAGE_KEY = 'mf_lang';

    const DICT = {
        en: {
            // Header & Tabs
            app_title: 'Mesh Federation — Collaborative Documents (N-Node Network)',
            loading_node_status: 'Loading node status...',
            user_mode: 'User mode',
            node_not_initialized: 'Local node is not initialized — open the "Nodes & Links" tab',
            node_summary: 'Node: {name} ({uid}) | DS: {ds} | {jwt} | {tls}',
            topology_load_err: 'Failed to load topology: {err}',
            tab_resources: 'Documents & Sharing',
            tab_resources_tip: 'Publish files to the mesh network, grant access to peers/groups, and open the editor',
            tab_topology: 'Nodes & Links',
            tab_topology_tip: 'Configure the local server, link peer servers, and verify config.php',
            tab_nginx: 'Nginx Proxy',
            tab_nginx_tip: 'Generated Nginx reverse-proxy configuration for peer OnlyOffice DocumentServers',
            tab_docs: 'Documentation',
            tab_docs_tip: 'Built-in guides, infrastructure checklist, and manuals (read online or download)',

            // Publish card
            publish_title: 'Publish Local File to Mesh Federation',
            publish_file_label: 'File from your storage',
            publish_file_filter_ph: 'Filter by folder or filename...',
            publish_failover_label: 'Failover Policy',
            publish_failover_tip: 'Defines behavior when the Active Master server goes down or becomes unreachable',
            failover_opt_quorum: 'priority_quorum (majority quorum, split-brain safe)',
            failover_opt_auto: 'priority_auto (automatic takeover by priority)',
            failover_opt_manual: 'manual_branch (manual autonomous branch only)',
            failover_hint_quorum: 'Recommended for 3+ servers: on Master failure a new leader is elected only with majority quorum of live nodes. Isolated minority falls back to read-only, preventing split-brain.',
            failover_hint_auto: 'Suitable for 2 servers: when Master is unreachable, the highest-priority live node takes over immediately without quorum. Network partitions may create conflict copies.',
            failover_hint_manual: 'Automatic failover disabled: when Master is unreachable, the file stays in read-only mode until a user or admin manually creates an autonomous branch.',
            publish_btn: 'Publish to Mesh',
            publish_btn_tip: 'Registers the selected file in Mesh Federation and makes this server its Active Master for co-editing',
            no_root_files: 'No files found in storage',
            select_file_err: 'Please select a file',
            file_published_ok: 'File published to Mesh Federation',
            local_files_err: 'Failed to load local files: {err}',

            // Resources table
            resources_title: 'Available Federated Documents',
            col_file: 'File',
            col_master: 'Active Master',
            col_epoch_rev: 'Epoch / Rev',
            col_status: 'Status',
            col_shares: 'Access (Shares)',
            col_actions: 'Actions',
            no_shares: 'No shares',
            del_share_title: 'Remove share',
            no_resources: 'No published or shared resources',
            btn_open_oo: 'Open in OnlyOffice',
            btn_open_oo_tip: 'Opens the unified federated OnlyOffice session on the current Active Master server',
            btn_download: 'Download',
            btn_download_tip: 'Download the synced local replica directly (streamed)',
            btn_open_files: 'Open in Files',
            btn_open_files_tip: 'Open this folder in Nextcloud Files (built-in PDF/image/text viewer)',
            mode_onlyoffice: 'OnlyOffice',
            mode_file_sync: 'File Sync',
            btn_share: 'Share',
            btn_share_tip: 'Sends a replica and access permissions to a user or group on the target server (into /Federation)',
            btn_failover: 'Failover',
            btn_failover_tip: 'Checks Active Master availability and promotes a standby node by quorum if needed',
            btn_delete: 'Delete',
            btn_delete_tip: 'Unpublishes the resource from Mesh Federation and revokes all peer shares (source file on Origin is preserved)',
            confirm_delete_resource: 'Remove "{name}" from Mesh Federation and revoke all shares on recipient nodes?',
            resource_deleted: 'Resource "{name}" removed from Mesh Federation',
            share_deleted: 'Share removed',
            resources_load_err: 'Failed to load resources: {err}',

            // Share panel
            share_panel_title: 'Share Resource:',
            share_peer_label: 'Target Node (Peer)',
            share_local_suffix: '(This server — local sharing)',
            share_principal_type: 'Principal Type',
            share_type_user: 'User (user)',
            share_type_group: 'Group (group)',
            share_principal_id: 'Username or Group ID on target node',
            share_principal_ph: 'e.g. admin or editors',
            share_refresh_tip: 'Refresh users and groups list from target server',
            share_principals_loading: 'Loading users and groups...',
            share_manual_option: '— Enter manually —',
            share_principal_required: 'Please select or enter a username or group ID',
            share_hint_local_users: 'Local server users ({count})',
            share_hint_local_groups: 'Local server groups ({count})',
            share_hint_remote_users: 'Remote server users ({count})',
            share_hint_remote_groups: 'Remote server groups ({count})',
            share_hint_remote_scoped: 'Scoped discovery by allowed_groups ({count})',
            share_hint_discovery_disabled: 'Remote discovery is disabled on peer — enter ID manually',
            share_hint_remote_unreachable: 'Could not fetch list from remote server — enter ID manually',
            share_hint_no_users: 'No users found — enter ID manually',
            share_hint_no_groups: 'No groups found — enter ID manually',
            share_priority: 'Node Failover Priority (lower = higher)',
            share_submit: 'Send Invite & Replica',
            share_submit_tip: 'Creates access permissions, sends the file to the target server, and places it in recipients\' /Federation folder',
            share_cancel: 'Cancel',
            share_cancel_tip: 'Close share form without sending',
            share_sent: 'Invite and replica sent to node {uid}',

            // Topology tab
            local_node_title: 'Local Node Initialization & Settings',
            local_node_name: 'Node Name',
            local_node_base_url: 'Base URL of this Nextcloud',
            local_node_ds_public: 'Public URL of local OnlyOffice DS',
            local_node_ds_internal: 'Internal URL of local DS (optional)',
            local_node_ds_jwt: 'JWT Secret of local OnlyOffice DS (leave blank to keep)',
            local_node_jwt_set_ph: 'Secret is set (leave blank to keep current)',
            local_node_jwt_unset_ph: 'Enter JWT secret (if JWT is enabled)',
            local_node_token: 'Bootstrap Token (for peer pairing)',
            local_node_jwt_chk: 'Enable JWT signing for OnlyOffice DocumentServer',
            local_node_tls_chk: 'Allow self-signed HTTPS certificates (S2S / DS)',
            save_local_node: 'Save Local Node',
            save_local_node_tip: 'Saves URLs, keys, and OnlyOffice/TLS settings for this node and enables allow_local_remote_servers in config.php',
            local_node_saved: 'Local node saved',

            add_peer_title: 'Connect Peer (Arbitrary Graph Link)',
            add_peer_url: 'Remote Nextcloud Base URL',
            add_peer_token: 'Remote Node Bootstrap Token',
            add_peer_token_ph: 'peer token',
            add_peer_mode: 'Access Mode to Peer DocumentServer',
            mode_proxy_opt: 'proxy (via local site Nginx)',
            mode_direct_opt: 'direct (browser connects directly to peer DS)',
            add_peer_groups: 'Allowed Groups (comma-separated, empty = all)',
            add_peer_btn: 'Handshake & Link',
            add_peer_btn_tip: 'Exchanges Ed25519 public keys with the remote server and adds it to the peer registry',
            peer_linked_ok: 'Peer connected via Ed25519 handshake',

            syscfg_title: 'Nextcloud config.php Verification',
            syscfg_loading: 'Loading status...',
            syscfg_offline: 'Air-gapped / offline network (has_internet_connection = false)',
            syscfg_btn: 'Check & Fix config.php',
            syscfg_btn_tip: 'Checks allow_local_remote_servers and has_internet_connection in config.php and writes missing settings',
            syscfg_updated: 'config.php updated: {keys}',
            syscfg_already_ok: 'config.php already has all required settings.',
            syscfg_allow_ok: 'OK (true)',
            syscfg_allow_fix: 'NEEDS FIX (not true)',
            syscfg_inet_false: 'false (air-gapped)',
            syscfg_inet_true: 'true (online)',
            syscfg_inet_unset: 'unset (defaults to true)',

            peers_title: 'Connected Nodes',
            col_peer_name: 'Name',
            col_peer_uid: 'Node UID',
            col_peer_url: 'Base URL',
            col_peer_mode: 'DS Mode',
            col_peer_status: 'Status / Ping',
            no_peers: 'No connected peers yet',
            probe_btn_tip: 'Checks remote node availability via signed S2S request and measures latency',
            del_peer_btn_tip: 'Removes this server link from the peer table',
            peer_mode_updated: 'Peer connection mode updated: {mode}',
            peer_online: 'Peer is online ({ms} ms)',
            peer_offline: 'Peer unreachable: {err}',
            peer_deleted: 'Peer removed',

            // Nginx tab
            nginx_title: 'Generated Nginx Reverse-Proxy for Peer DS Routing',
            nginx_desc: 'Include this snippet in your local site Nginx when using proxy mode.',
            nginx_refresh: 'Refresh Snippet',
            nginx_refresh_tip: 'Regenerates map, upstream (keepalive), and location blocks for the current peer list',
            nginx_apply: 'Apply to Nginx',
            nginx_apply_tip: 'Stages the snippet and applies it to this server\'s Nginx via privileged helper (nginx -t + reload, with rollback on failure)',
            nginx_status_applied: 'Nginx: applied at {time}',
            nginx_status_err: 'Nginx: apply error — {err}',
            nginx_status_ready: 'Nginx: helper installed, not applied yet',
            nginx_status_elevate: 'Helper not installed — click "Apply to Nginx" for one-time OS password setup',
            nginx_status_docker: 'Nginx is in a separate container (Docker) — apply via bootstrap_cluster.py',
            nginx_status_manual: 'Helper not installed — apply manually (see Documentation)',
            nginx_auto_ok: 'Nginx applied automatically (nginx -t + reload)',
            nginx_auto_fail: 'Nginx config NOT applied: {err}',
            nginx_apply_ok: 'Nginx config applied and reloaded',
            nginx_elevate_title: 'One-Time Nginx Helper Setup (OS Admin Confirmation Required)',
            nginx_elevate_desc: 'Enter Linux sudo username and password. The app will install mf-nginx-apply once, include mf-locations.inc in the Nginx vhost, and apply the config. Credentials are never stored — future updates will apply automatically.',
            nginx_os_user: 'OS Admin Username (sudo)',
            nginx_os_user_ph: 'e.g. ubuntu, admin or root',
            nginx_os_pass: 'OS Admin Password',
            nginx_os_pass_ph: 'password for su / sudo',
            nginx_elevate_submit: 'Install Helper & Apply to Nginx',
            nginx_elevate_ssh_alt: 'One-command SSH alternative:',
            nginx_elevate_need_creds: 'Please enter OS admin username and password.',
            nginx_elevate_ok: 'Helper installed and Nginx config applied! Future changes will apply automatically.',
            nginx_elevate_err: 'Nginx setup error: {err}',

            // Docs tab
            docs_select_label: 'Select a guide or manual',
            docs_download: 'Download .md',
            docs_download_tip: 'Download the selected guide in Markdown (.md) format',
            docs_loading: 'Loading documentation...',
            docs_doc_loading: 'Loading document...',
            docs_empty: 'No built-in documentation found.',
            docs_load_err: 'Failed to load document: {err}',
            docs_list_err: 'Failed to load document list: {err}',

            // Editor page
            ed_loading: 'Loading document...',
            ed_forcesave: 'ForceSave Now',
            ed_forcesave_tip: 'Forces DocumentServer to flush in-memory edits to disk and replicate to peers immediately',
            ed_failover: 'Check / Take Over Master',
            ed_failover_tip: 'Checks current Master availability and promotes a standby Master by quorum if needed',
            ed_branch: 'Autonomous Branch',
            ed_branch_tip: 'Creates an independent local copy of the document to edit without quorum during network split',
            ed_refresh: 'Refresh',
            ed_refresh_tip: 'Reloads editor session and refreshes document status',
            ed_back_mesh: 'Back to Mesh',
            ed_back_mesh_tip: 'Return to Mesh Federation control panel',
            ed_back_files: 'Back to Files',
            ed_back_files_tip: 'Return to Nextcloud Files',
            ed_admin_only_tip: 'Administrators only',
            ed_master_unreachable_admin: 'Active Master unreachable ({err}). Use "Check / Take Over Master" or "Autonomous Branch".',
            ed_master_unreachable_user: 'Collaborative editor is temporarily unavailable. Try refreshing the page or contact your administrator.',
            ed_readonly_admin: 'Active Master unreachable — document opened in read-only mode (local replica). Use "Check / Take Over Master" or "Autonomous Branch" to edit.',
            ed_readonly_user: 'Active Master is temporarily unavailable — document opened in read-only mode.',
            ed_init_err: 'Editor initialization error: {err}',
            ed_forcesave_sent: 'ForceSave sent to Active Master DS: {res}',
            ed_forcesave_err: 'ForceSave error: {err}',
            ed_failover_res: 'Failover result: {res}',
            ed_failover_err: 'Failover error: {err}',
            ed_branch_err: 'Autonomous branch error: {err}',
            ed_filesync_title: 'File Sync Resource (Non-OnlyOffice Format)',
            ed_filesync_desc: 'This format is replicated across servers without OnlyOffice co-editing. Open it directly in Nextcloud Files (built-in viewer for PDF, images, and text) or download it below.',
            ed_filesync_download: 'Download File',
            ed_filesync_size: 'Size',
            ed_filesync_hash: 'SHA-256',
            ed_filesync_syncing: 'File transfer in progress — please try again in a moment.',
        },
        ru: {
            // Header & Tabs
            app_title: 'Mesh Federation — Совместные документы (N-узловая сеть)',
            loading_node_status: 'Загрузка статуса узла...',
            user_mode: 'Пользовательский режим',
            node_not_initialized: 'Локальный узел не инициализирован — перейдите во вкладку «Узлы и связи»',
            node_summary: 'Узел: {name} ({uid}) | DS: {ds} | {jwt} | {tls}',
            topology_load_err: 'Ошибка загрузки топологии: {err}',
            tab_resources: 'Документы и шаринг',
            tab_resources_tip: 'Публикация файлов в общую сеть, выдача доступа серверам/группам и открытие редактора',
            tab_topology: 'Узлы и связи',
            tab_topology_tip: 'Настройка текущего сервера, подключение других серверов (пиров) и проверка config.php',
            tab_nginx: 'Nginx Proxy',
            tab_nginx_tip: 'Готовый конфиг Nginx для проксирования OnlyOffice других серверов через этот узел',
            tab_docs: 'Документация',
            tab_docs_tip: 'Встроенные инструкции, чеклист проверки инфраструктуры и руководства (чтение в браузере и скачивание)',

            // Publish card
            publish_title: 'Опубликовать локальный файл в Mesh Federation',
            publish_file_label: 'Файл из вашего хранилища',
            publish_file_filter_ph: 'Фильтр по папке или имени файла...',
            publish_failover_label: 'Политика Failover',
            publish_failover_tip: 'Определяет поведение при падении или недоступности Active Master-сервера',
            failover_opt_quorum: 'priority_quorum (кворум большинства без split-brain)',
            failover_opt_auto: 'priority_auto (авто-переключение по приоритету)',
            failover_opt_manual: 'manual_branch (только ручная автономная ветка)',
            failover_hint_quorum: 'Рекомендуется для 3+ серверов: при отказе Master новый лидер выбирается только при голосовании большинства живых узлов. Изолированное меньшинство уходит в readonly, что защищает от split-brain.',
            failover_hint_auto: 'Подходит для 2 серверов: при недоступности Master следующий по приоритету узел сразу перехватывает редактирование без кворума. При обрыве связи между живыми узлами возможны конфликтные копии.',
            failover_hint_manual: 'Автоматическое переключение отключено: при недоступности Master файл остаётся в readonly, пока пользователь или админ вручную не создаст отдельную автономную ветку.',
            publish_btn: 'Опубликовать в Mesh',
            publish_btn_tip: 'Регистрирует выбранный файл в Mesh Federation и делает этот сервер его Active Master для совместного редактирования',
            no_root_files: 'В хранилище не найдено файлов',
            select_file_err: 'Выберите файл',
            file_published_ok: 'Файл опубликован в Mesh Federation',
            local_files_err: 'Не удалось загрузить локальные файлы: {err}',

            // Resources table
            resources_title: 'Доступные федеративные документы',
            col_file: 'Файл',
            col_master: 'Active Master',
            col_epoch_rev: 'Epoch / Rev',
            col_status: 'Статус',
            col_shares: 'Доступ (Шары)',
            col_actions: 'Действия',
            no_shares: 'Нет шар',
            del_share_title: 'Удалить шару',
            no_resources: 'Нет опубликованных или расшаренных ресурсов',
            btn_open_oo: 'Открыть в OnlyOffice',
            btn_open_oo_tip: 'Открывает единую федеративную сессию OnlyOffice на текущем Active Master-сервере',
            btn_download: 'Скачать',
            btn_download_tip: 'Скачать локальную синхронизированную копию файла (потоково)',
            btn_open_files: 'В Файлы',
            btn_open_files_tip: 'Открыть папку в Nextcloud Files (встроенный просмотрщик PDF, изображений и текста)',
            mode_onlyoffice: 'OnlyOffice',
            mode_file_sync: 'File Sync',
            btn_share: 'Поделиться',
            btn_share_tip: 'Отправляет копию документа и права доступа пользователю или группе на выбранном сервере (в папку Federation)',
            btn_failover: 'Failover',
            btn_failover_tip: 'Проверяет доступность Active Master и при сбое переключает роль Master на резервный узел по кворуму',
            btn_delete: 'Удалить',
            btn_delete_tip: 'Удаляет ресурс из Mesh Federation и отзывает все шары (исходный файл на Origin сохраняется)',
            confirm_delete_resource: 'Удалить «{name}» из Mesh Federation и отозвать все шары на узлах-получателях?',
            resource_deleted: 'Ресурс «{name}» удалён из Mesh Federation',
            share_deleted: 'Шара удалена',
            resources_load_err: 'Ошибка загрузки ресурсов: {err}',

            // Share panel
            share_panel_title: 'Поделиться ресурсом:',
            share_peer_label: 'Целевой узел (Peer)',
            share_local_suffix: '(Этот сервер — локальный шаринг)',
            share_principal_type: 'Тип субъекта',
            share_type_user: 'Пользователь (user)',
            share_type_group: 'Группа (group)',
            share_principal_id: 'Логин пользователя или ID группы на целевом узле',
            share_principal_ph: 'например: admin или editors',
            share_refresh_tip: 'Обновить список пользователей и групп с целевого сервера',
            share_principals_loading: 'Загрузка списка пользователей и групп...',
            share_manual_option: '— Ввести вручную —',
            share_principal_required: 'Выберите или введите логин пользователя или ID группы',
            share_hint_local_users: 'Пользователи этого сервера ({count})',
            share_hint_local_groups: 'Группы этого сервера ({count})',
            share_hint_remote_users: 'Пользователи удалённого сервера ({count})',
            share_hint_remote_groups: 'Группы удалённого сервера ({count})',
            share_hint_remote_scoped: 'Список ограничен allowed_groups пира ({count})',
            share_hint_discovery_disabled: 'На удалённом сервере отключён discovery — введите ID вручную',
            share_hint_remote_unreachable: 'Не удалось получить список с удалённого сервера — введите ID вручную',
            share_hint_no_users: 'Пользователи не найдены — введите ID вручную',
            share_hint_no_groups: 'Группы не найдены — введите ID вручную',
            share_priority: 'Приоритет узла для Failover (меньше = выше)',
            share_submit: 'Отправить приглашение и реплику',
            share_submit_tip: 'Создаёт права доступа, отправляет файл на выбранный сервер и помещает его в папку Federation получателей',
            share_cancel: 'Отмена',
            share_cancel_tip: 'Закрыть форму шаринга без отправки',
            share_sent: 'Приглашение и реплика отправлены на узел {uid}',

            // Topology tab
            local_node_title: 'Инициализация / настройки локального узла',
            local_node_name: 'Имя узла',
            local_node_base_url: 'Base URL этого Nextcloud',
            local_node_ds_public: 'Public URL своего OnlyOffice DS',
            local_node_ds_internal: 'Internal URL своего DS (опционально)',
            local_node_ds_jwt: 'JWT Secret своего OnlyOffice DS (оставьте пустым, чтобы не менять)',
            local_node_jwt_set_ph: 'Секрет задан (оставьте пустым, чтобы сохранить текущий)',
            local_node_jwt_unset_ph: 'Введите JWT секрет (если JWT включён)',
            local_node_token: 'Bootstrap-токен этого узла (для подключения пиров)',
            local_node_jwt_chk: 'Включить JWT-подпись для OnlyOffice DocumentServer',
            local_node_tls_chk: 'Разрешить самоподписанные HTTPS-сертификаты (S2S / DS)',
            save_local_node: 'Сохранить локальный узел',
            save_local_node_tip: 'Сохраняет URL, ключи и параметры OnlyOffice/TLS текущего узла и включает allow_local_remote_servers в config.php',
            local_node_saved: 'Локальный узел сохранён',

            add_peer_title: 'Подключить пир (произвольная связь в графе)',
            add_peer_url: 'Base URL удалённого Nextcloud',
            add_peer_token: 'Bootstrap-токен удалённого узла',
            add_peer_token_ph: 'токен пира',
            add_peer_mode: 'Режим доступа к DocumentServer пира',
            mode_proxy_opt: 'proxy (через локальный Nginx площадки)',
            mode_direct_opt: 'direct (напрямую из браузера к DS пира)',
            add_peer_groups: 'Разрешённые группы (через запятую, пусто = все)',
            add_peer_btn: 'Выполнить Handshake и связать',
            add_peer_btn_tip: 'Обменивается Ed25519-ключами с удалённым сервером и добавляет его в список пиров',
            peer_linked_ok: 'Пир успешно подключён по Ed25519 handshake',

            syscfg_title: 'Проверка config.php Nextcloud',
            syscfg_loading: 'Загрузка состояния...',
            syscfg_offline: 'Закрытый контур без интернета (has_internet_connection = false)',
            syscfg_btn: 'Проверить и исправить config.php',
            syscfg_btn_tip: 'Проверяет allow_local_remote_servers и has_internet_connection в config.php и автоматически дописывает недостающие строки',
            syscfg_updated: 'config.php обновлён: {keys}',
            syscfg_already_ok: 'config.php уже содержит все необходимые параметры.',
            syscfg_allow_ok: 'OK (true)',
            syscfg_allow_fix: 'ТРЕБУЕТ ИСПРАВЛЕНИЯ (не true)',
            syscfg_inet_false: 'false (закрытый контур)',
            syscfg_inet_true: 'true (онлайн)',
            syscfg_inet_unset: 'не задано (по умолчанию true)',

            peers_title: 'Подключённые узлы',
            col_peer_name: 'Имя',
            col_peer_uid: 'Node UID',
            col_peer_url: 'Base URL',
            col_peer_mode: 'Режим DS',
            col_peer_status: 'Статус / Ping',
            no_peers: 'Пока нет подключённых пиров',
            probe_btn_tip: 'Проверяет доступность удалённого узла по S2S и измеряет задержку (ping)',
            del_peer_btn_tip: 'Удаляет связь с этим сервером из таблицы пиров',
            peer_mode_updated: 'Режим подключения пира обновлён: {mode}',
            peer_online: 'Пир доступен ({ms} ms)',
            peer_offline: 'Пир недоступен: {err}',
            peer_deleted: 'Пир удалён',

            // Nginx tab
            nginx_title: 'Сгенерированный Nginx Reverse-Proxy для проксирования DS пиров',
            nginx_desc: 'Включите этот конфиг в Nginx локальной площадки при использовании режима proxy.',
            nginx_refresh: 'Обновить сниппет',
            nginx_refresh_tip: 'Перегенерирует блоки map, upstream (keepalive) и location для актуального списка серверов',
            nginx_apply: 'Применить к Nginx',
            nginx_apply_tip: 'Применяет сниппет к Nginx этого сервера (при первом запуске на ВМ предложит ввести пароль администратора ОС для разовой установки помощника)',
            nginx_status_applied: 'Nginx: применён {time}',
            nginx_status_err: 'Nginx: ошибка применения — {err}',
            nginx_status_ready: 'Nginx: помощник установлен, ещё не применялся',
            nginx_status_elevate: 'Помощник не установлен — нажмите «Применить к Nginx» для разовой настройки с паролем ОС',
            nginx_status_docker: 'Nginx в отдельном контейнере (Docker) — применяйте через bootstrap_cluster.py',
            nginx_status_manual: 'Помощник не установлен — применение вручную (см. Документацию)',
            nginx_auto_ok: 'Nginx применён автоматически (nginx -t + reload)',
            nginx_auto_fail: 'Конфиг Nginx НЕ применён: {err}',
            nginx_apply_ok: 'Nginx-конфиг применён и перезагружен',
            nginx_elevate_title: 'Разовая настройка помощника Nginx (требуется подтверждение администратора ОС)',
            nginx_elevate_desc: 'Введите логин и пароль пользователя Linux с правами sudo. Приложение разово установит помощник mf-nginx-apply, подключит mf-locations.inc в vhost Nginx и применит конфиг. Логин и пароль не сохраняются — все последующие изменения будут применяться автоматически.',
            nginx_os_user: 'Логин администратора ОС (sudo)',
            nginx_os_user_ph: 'например: ubuntu, admin или root',
            nginx_os_pass: 'Пароль администратора ОС',
            nginx_os_pass_ph: 'пароль для su / sudo',
            nginx_elevate_submit: 'Установить помощник и применить к Nginx',
            nginx_elevate_ssh_alt: 'Альтернатива через SSH одной командой:',
            nginx_elevate_need_creds: 'Укажите логин и пароль администратора ОС.',
            nginx_elevate_ok: 'Помощник установлен и Nginx-конфиг применён! Дальнейшие изменения будут применяться автоматически.',
            nginx_elevate_err: 'Ошибка настройки Nginx: {err}',

            // Docs tab
            docs_select_label: 'Выберите инструкцию или мануал',
            docs_download: 'Скачать .md',
            docs_download_tip: 'Скачать выбранную инструкцию в формате Markdown (.md)',
            docs_loading: 'Загрузка документации...',
            docs_doc_loading: 'Загрузка документа...',
            docs_empty: 'Встроенные инструкции не найдены.',
            docs_load_err: 'Ошибка загрузки: {err}',
            docs_list_err: 'Ошибка списка документов: {err}',

            // Editor page
            ed_loading: 'Загрузка документа...',
            ed_forcesave: 'ForceSave сейчас',
            ed_forcesave_tip: 'Принудительно сбрасывает текущие правки из памяти DocumentServer на диск и запускает репликацию пирам',
            ed_failover: 'Проверить / Перехватить Master',
            ed_failover_tip: 'Проверяет доступность текущего Master и при необходимости перехватывает роль Master по кворуму',
            ed_branch: 'Автономная ветка',
            ed_branch_tip: 'Создаёт независимую локальную копию документа для работы без кворума при разрыве связи',
            ed_refresh: 'Обновить',
            ed_refresh_tip: 'Перезагружает сессию редактора и обновляет статус документа',
            ed_back_mesh: 'Назад в Mesh',
            ed_back_mesh_tip: 'Возврат в панель управления Mesh Federation',
            ed_back_files: 'Назад в Файлы',
            ed_back_files_tip: 'Возврат в раздел Файлы Nextcloud',
            ed_admin_only_tip: 'Доступно только администраторам',
            ed_master_unreachable_admin: 'Active Master недоступен ({err}). Используйте «Проверить / Перехватить Master» или «Автономная ветка».',
            ed_master_unreachable_user: 'Сервер совместного редактирования временно недоступен. Попробуйте обновить страницу или обратитесь к администратору.',
            ed_readonly_admin: 'Active Master недоступен — документ открыт в режиме только для чтения (локальная реплика). Для редактирования используйте «Проверить / Перехватить Master» или «Автономная ветка».',
            ed_readonly_user: 'Active Master временно недоступен — документ открыт в режиме только для чтения.',
            ed_init_err: 'Ошибка инициализации редактора: {err}',
            ed_forcesave_sent: 'ForceSave отправлен на Active Master DS: {res}',
            ed_forcesave_err: 'Ошибка ForceSave: {err}',
            ed_failover_res: 'Результат Failover: {res}',
            ed_failover_err: 'Ошибка Failover: {err}',
            ed_branch_err: 'Ошибка создания автономной ветки: {err}',
            ed_filesync_title: 'Синхронизируемый файл (без редактора OnlyOffice)',
            ed_filesync_desc: 'Этот формат синхронизируется между серверами без совместного редактирования в OnlyOffice. Откройте его штатно в Nextcloud Files (встроенный просмотр PDF, картинок, текста) или скачайте напрямую.',
            ed_filesync_download: 'Скачать файл',
            ed_filesync_size: 'Размер',
            ed_filesync_hash: 'SHA-256',
            ed_filesync_syncing: 'Идёт потоковая загрузка файла — повторите через несколько секунд.',
        },
    };

    const listeners = [];

    function detectDefaultLang() {
        try {
            const saved = localStorage.getItem(STORAGE_KEY);
            if (saved === 'ru' || saved === 'en') {
                return saved;
            }
        } catch (_) {
            // Ignore storage errors
        }
        const ocLoc = (window.OC && typeof OC.getLocale === 'function' ? OC.getLocale() : '') || navigator.language || 'en';
        return String(ocLoc).toLowerCase().startsWith('ru') ? 'ru' : 'en';
    }

    let currentLang = detectDefaultLang();

    function getLang() {
        return currentLang;
    }

    function t(key, vars = {}) {
        const pack = DICT[currentLang] || DICT.en;
        let text = pack[key] ?? DICT.en[key] ?? key;
        Object.keys(vars).forEach((k) => {
            text = text.replace(new RegExp('\\{' + k + '\\}', 'g'), String(vars[k] ?? ''));
        });
        return text;
    }

    function applyDom(root = document) {
        root.querySelectorAll('[data-i18n]').forEach((el) => {
            el.textContent = t(el.dataset.i18n);
        });
        root.querySelectorAll('[data-i18n-tip]').forEach((el) => {
            el.setAttribute('data-tip', t(el.dataset.i18nTip));
        });
        root.querySelectorAll('[data-i18n-placeholder]').forEach((el) => {
            el.setAttribute('placeholder', t(el.dataset.i18nPlaceholder));
        });
        root.querySelectorAll('[data-i18n-title]').forEach((el) => {
            el.setAttribute('title', t(el.dataset.i18nTitle));
        });
        document.querySelectorAll('.mf-lang-btn').forEach((btn) => {
            btn.classList.toggle('active', btn.dataset.lang === currentLang);
        });
    }

    function setLang(lang) {
        const normalized = lang === 'ru' ? 'ru' : 'en';
        if (normalized === currentLang) {
            return;
        }
        currentLang = normalized;
        try {
            localStorage.setItem(STORAGE_KEY, normalized);
        } catch (_) {
            // Ignore storage errors
        }
        applyDom(document);
        listeners.forEach((fn) => {
            try { fn(normalized); } catch (_) { /* ignore */ }
        });
    }

    function mountLangSwitch(container, onChange) {
        if (typeof onChange === 'function') {
            listeners.push(onChange);
        }
        if (!container) {
            return;
        }
        container.innerHTML =
            '<button type="button" class="mf-lang-btn" data-lang="en">EN</button>' +
            '<button type="button" class="mf-lang-btn" data-lang="ru">RU</button>';
        container.querySelectorAll('.mf-lang-btn').forEach((btn) => {
            btn.classList.toggle('active', btn.dataset.lang === currentLang);
            btn.addEventListener('click', () => setLang(btn.dataset.lang));
        });
    }

    window.MeshI18n = {
        getLang,
        setLang,
        t,
        applyDom,
        mountLangSwitch,
    };
})();
