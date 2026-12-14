/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

(() => {
    'use strict';

    const root = document.getElementById('mf-app');
    if (!root) {
        return;
    }
    const isAdmin = root.dataset.isAdmin === '1';
    const I18N = window.MeshI18n || {
        getLang: () => 'en',
        t: (k) => k,
        applyDom: () => {},
        mountLangSwitch: () => {},
    };
    const t = (k, vars) => I18N.t(k, vars);

    function url(path) {
        return window.OC && OC.generateUrl
            ? OC.generateUrl('/apps/mesh_federation' + path)
            : '/index.php/apps/mesh_federation' + path;
    }

    async function api(path, method = 'GET', body = null) {
        const headers = {
            'Accept': 'application/json',
            'requesttoken': window.OC ? OC.requestToken : '',
        };
        const opts = { method, headers, credentials: 'same-origin' };
        if (body !== null) {
            headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(body);
        }
        const resp = await fetch(url(path), opts);
        const data = await resp.json().catch(() => ({}));
        if (!resp.ok) {
            const msg = [data.message || data.error || ('HTTP ' + resp.status), data.detail].filter(Boolean).join(' — ');
            throw new Error(msg);
        }
        return data;
    }

    function showAlert(msg, isError = false) {
        const box = document.getElementById('mf-alert');
        box.style.display = 'block';
        box.style.borderColor = isError ? '#dc2626' : '#16a34a';
        box.textContent = msg;
    }

    function esc(str) {
        const div = document.createElement('div');
        div.textContent = str == null ? '' : String(str);
        return div.innerHTML;
    }

    let topologyCache = null;
    let localFilesCache = null;
    let resourcesCache = null;
    let nginxStatusCache = null;
    let docsLoadedLang = null;
    let principalsCache = {};

    function updateFailoverHint() {
        const failoverSel = document.getElementById('mf-failover-mode');
        const failoverHint = document.getElementById('mf-failover-hint');
        if (!failoverSel || !failoverHint) return;
        const keyMap = {
            priority_quorum: 'failover_hint_quorum',
            priority_auto: 'failover_hint_auto',
            manual_branch: 'failover_hint_manual',
        };
        const k = keyMap[failoverSel.value];
        failoverHint.textContent = k ? t(k) : '';
    }

    I18N.applyDom(document);
    I18N.mountLangSwitch(document.getElementById('mf-lang-switch'), () => {
        if (topologyCache) {
            renderTopologyData(topologyCache);
        } else if (!isAdmin) {
            const summaryEl = document.getElementById('mf-local-summary');
            if (summaryEl) summaryEl.textContent = t('user_mode');
        }
        if (localFilesCache) renderLocalFiles(localFilesCache);
        if (resourcesCache) renderResources(resourcesCache);
        if (nginxStatusCache) renderNginxApplyStatus(nginxStatusCache);
        const sharePeer = document.getElementById('mf-share-peer');
        if (sharePeer && sharePeer.value && principalsCache[sharePeer.value]) {
            renderSharePrincipalOptions(principalsCache[sharePeer.value]);
        }
        updateFailoverHint();
        const docsPanel = document.getElementById('mf-tab-docs');
        if (docsPanel && docsPanel.style.display !== 'none') {
            loadDocsList(true);
        } else {
            docsLoadedLang = null;
        }
    });

    // Tabs
    document.querySelectorAll('.mf-tab-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.mf-tab-btn').forEach((b) => b.classList.remove('active'));
            document.querySelectorAll('.mf-tab-panel').forEach((p) => { p.style.display = 'none'; });
            btn.classList.add('active');
            const panel = document.getElementById('mf-tab-' + btn.dataset.tab);
            if (panel) {
                panel.style.display = 'block';
            }
            if (btn.dataset.tab === 'nginx') {
                loadNginxSnippet();
            } else if (btn.dataset.tab === 'docs') {
                loadDocsList(docsLoadedLang !== I18N.getLang());
            }
        });
    });

    function renderTopologyData(data) {
        const summaryEl = document.getElementById('mf-local-summary');
        const local = data.local_node;
        if (local) {
            const jwtLabel = data.ds_jwt_enabled ? 'JWT: ON' : 'JWT: OFF';
            const tlsLabel = data.allow_insecure_tls ? 'TLS: relaxed' : 'TLS: strict';
            summaryEl.textContent = t('node_summary', {
                name: local.display_name,
                uid: local.node_uid,
                ds: local.ds_public_url,
                jwt: jwtLabel,
                tls: tlsLabel,
            });
            document.getElementById('mf-node-name').value = local.display_name || '';
            document.getElementById('mf-node-base-url').value = local.base_url || '';
            document.getElementById('mf-node-ds-public').value = local.ds_public_url || '';
            document.getElementById('mf-node-ds-internal').value = local.ds_internal_url || '';
        } else {
            summaryEl.textContent = t('node_not_initialized');
        }
        document.getElementById('mf-node-ds-jwt-enabled').checked = Boolean(data.ds_jwt_enabled);
        document.getElementById('mf-node-allow-insecure-tls').checked = Boolean(data.allow_insecure_tls);
        document.getElementById('mf-node-ds-jwt').placeholder = data.has_ds_jwt_secret
            ? t('local_node_jwt_set_ph')
            : t('local_node_jwt_unset_ph');
        document.getElementById('mf-local-bootstrap-token').value = data.bootstrap_token || '';

        const sysCfg = data.system_config || {};
        const sysStatusEl = document.getElementById('mf-syscfg-status');
        if (sysStatusEl) {
            const allowTxt = sysCfg.allow_local_remote_servers ? t('syscfg_allow_ok') : t('syscfg_allow_fix');
            const inetTxt = sysCfg.has_internet_connection === false
                ? t('syscfg_inet_false')
                : (sysCfg.has_internet_connection === true ? t('syscfg_inet_true') : t('syscfg_inet_unset'));
            sysStatusEl.textContent = `allow_local_remote_servers: ${allowTxt} | has_internet_connection: ${inetTxt}`;
        }
        const offlineChk = document.getElementById('mf-syscfg-offline');
        if (offlineChk) {
            offlineChk.checked = Boolean(sysCfg.is_offline);
        }

        renderPeersTable(data);
        renderSharePeerOptions(data);
    }

    async function loadTopology() {
        const summaryEl = document.getElementById('mf-local-summary');
        if (!isAdmin) {
            summaryEl.textContent = t('user_mode');
            return;
        }
        try {
            const data = await api('/api/v1/topology');
            topologyCache = data;
            renderTopologyData(data);
        } catch (err) {
            summaryEl.textContent = t('topology_load_err', { err: err.message });
        }
    }

    function renderPeersTable(data) {
        const tbody = document.getElementById('mf-peers-tbody');
        if (!tbody) return;
        const linkByPeer = {};
        (data.links || []).forEach((l) => { linkByPeer[l.peer_node_uid] = l; });

        const peers = (data.nodes || []).filter((n) => !n.is_local);
        tbody.innerHTML = peers.map((n) => {
            const link = linkByPeer[n.node_uid] || { connection_mode: 'proxy', latency_ms: 0, status: n.status };
            return `<tr>
                <td><strong>${esc(n.display_name)}</strong></td>
                <td><code>${esc(n.node_uid)}</code></td>
                <td>${esc(n.base_url)}</td>
                <td>
                    <select class="mf-mode-select" data-uid="${esc(n.node_uid)}">
                        <option value="proxy" ${link.connection_mode === 'proxy' ? 'selected' : ''}>proxy</option>
                        <option value="direct" ${link.connection_mode === 'direct' ? 'selected' : ''}>direct</option>
                    </select>
                </td>
                <td><span class="mf-badge ${esc(n.status)}">${esc(n.status)} (${esc(link.latency_ms)} ms)</span></td>
                <td class="mf-actions">
                    <button type="button" class="mf-btn mf-probe-btn" data-uid="${esc(n.node_uid)}" data-tip="${esc(t('probe_btn_tip'))}">Probe</button>
                    <button type="button" class="mf-btn danger mf-del-peer-btn" data-uid="${esc(n.node_uid)}" data-tip="${esc(t('del_peer_btn_tip'))}">${esc(t('btn_delete'))}</button>
                </td>
            </tr>`;
        }).join('') || `<tr><td colspan="6">${esc(t('no_peers'))}</td></tr>`;

        tbody.querySelectorAll('.mf-mode-select').forEach((sel) => {
            sel.addEventListener('change', async () => {
                try {
                    const res = await api('/api/v1/peers/' + encodeURIComponent(sel.dataset.uid), 'PUT', {
                        connection_mode: sel.value,
                    });
                    notifyNginxApply(res, t('peer_mode_updated', { mode: sel.value }));
                } catch (e) {
                    showAlert(e.message, true);
                }
            });
        });

        tbody.querySelectorAll('.mf-probe-btn').forEach((btn) => {
            btn.addEventListener('click', async () => {
                try {
                    const res = await api('/api/v1/peers/' + encodeURIComponent(btn.dataset.uid) + '/probe', 'POST', {});
                    showAlert(res.online ? t('peer_online', { ms: res.latency_ms }) : t('peer_offline', { err: res.error }), !res.online);
                    loadTopology();
                } catch (e) {
                    showAlert(e.message, true);
                }
            });
        });

        tbody.querySelectorAll('.mf-del-peer-btn').forEach((btn) => {
            btn.addEventListener('click', async () => {
                try {
                    const res = await api('/api/v1/peers/' + encodeURIComponent(btn.dataset.uid), 'DELETE');
                    notifyNginxApply(res, t('peer_deleted'));
                    loadTopology();
                } catch (e) {
                    showAlert(e.message, true);
                }
            });
        });
    }

    function renderSharePeerOptions(data) {
        const sel = document.getElementById('mf-share-peer');
        if (!sel) return;
        const prev = sel.value;
        const nodes = data.nodes || [];
        const sorted = [...nodes].sort((a, b) => Number(!!a.is_local) - Number(!!b.is_local));
        sel.innerHTML = sorted.map((n) => {
            const label = n.is_local
                ? `${n.display_name} ${t('share_local_suffix')}`
                : `${n.display_name} (${n.base_url})`;
            return `<option value="${esc(n.node_uid)}">${esc(label)}</option>`;
        }).join('');
        if (prev && sorted.some((n) => n.node_uid === prev)) {
            sel.value = prev;
        }
    }

    function syncPrincipalInputVisibility() {
        const sel = document.getElementById('mf-share-principal-select');
        const input = document.getElementById('mf-share-principal-id');
        if (!sel || !input) return;
        const isManual = !sel.value || sel.value === '__manual__';
        input.style.display = isManual ? 'block' : 'none';
    }

    function renderSharePrincipalOptions(data) {
        const sel = document.getElementById('mf-share-principal-select');
        const typeEl = document.getElementById('mf-share-principal-type');
        const hintEl = document.getElementById('mf-share-principal-hint');
        if (!sel || !typeEl) return;

        const pType = typeEl.value === 'group' ? 'group' : 'user';
        const items = pType === 'group' ? ((data && data.groups) || []) : ((data && data.users) || []);
        const prevVal = sel.value;

        const options = items.map((item) => {
            const id = String(item.id || '');
            const disp = String(item.display_name || '').trim();
            const label = disp && disp !== id ? `${disp} (${id})` : id;
            return `<option value="${esc(id)}">${esc(label)}</option>`;
        });
        options.push(`<option value="__manual__">${esc(t('share_manual_option'))}</option>`);
        sel.innerHTML = options.join('');

        if (items.length > 0) {
            const keepPrev = prevVal && prevVal !== '__manual__' && items.some((it) => String(it.id) === prevVal);
            sel.value = keepPrev ? prevVal : String(items[0].id);
        } else {
            sel.value = '__manual__';
        }
        syncPrincipalInputVisibility();

        if (hintEl) {
            if (!data) {
                hintEl.textContent = t('share_hint_remote_unreachable');
            } else if (items.length > 0) {
                if (data.is_local) {
                    hintEl.textContent = t(pType === 'group' ? 'share_hint_local_groups' : 'share_hint_local_users', { count: items.length });
                } else if (data.scoped) {
                    hintEl.textContent = t('share_hint_remote_scoped', { count: items.length });
                } else {
                    hintEl.textContent = t(pType === 'group' ? 'share_hint_remote_groups' : 'share_hint_remote_users', { count: items.length });
                }
            } else if (data.reason === 'discovery_disabled' || data.reason === 'discovery_disabled_remote') {
                hintEl.textContent = t('share_hint_discovery_disabled');
            } else if (!data.discovery_available) {
                hintEl.textContent = t('share_hint_remote_unreachable');
            } else {
                hintEl.textContent = t(pType === 'group' ? 'share_hint_no_groups' : 'share_hint_no_users');
            }
        }
    }

    async function loadSharePrincipals(nodeUid, forceRefresh = false) {
        const sel = document.getElementById('mf-share-principal-select');
        const hintEl = document.getElementById('mf-share-principal-hint');
        if (!sel || !nodeUid) return;

        if (!forceRefresh && principalsCache[nodeUid]) {
            renderSharePrincipalOptions(principalsCache[nodeUid]);
            return;
        }

        sel.innerHTML = `<option value="__manual__">${esc(t('share_principals_loading'))}</option>`;
        if (hintEl) hintEl.textContent = t('share_principals_loading');
        syncPrincipalInputVisibility();

        try {
            const data = await api('/api/v1/discovery/principals?node_uid=' + encodeURIComponent(nodeUid));
            principalsCache[nodeUid] = data;
            const currentPeer = document.getElementById('mf-share-peer');
            if (!currentPeer || currentPeer.value === nodeUid) {
                renderSharePrincipalOptions(data);
            }
        } catch (_) {
            renderSharePrincipalOptions(null);
        }
    }

    function renderLocalFiles(files) {
        const sel = document.getElementById('mf-local-file-select');
        if (!sel) return;
        const prev = sel.value;
        const filterEl = document.getElementById('mf-local-file-filter');
        const q = filterEl ? filterEl.value.trim().toLowerCase() : '';
        const filtered = (files || []).filter((f) => {
            if (f.is_folder) return false;
            if (!q) return true;
            const hay = ((f.path || f.name || '') + '').toLowerCase();
            return hay.includes(q);
        });
        sel.innerHTML = filtered.map((f) => `<option value="${esc(f.id)}">${esc(f.path)} (${esc(f.size)} B)</option>`).join('')
            || `<option value="">${esc(t('no_root_files'))}</option>`;
        if (prev && filtered.some((f) => String(f.id) === String(prev))) {
            sel.value = prev;
        }
    }

    async function loadLocalFiles() {
        const sel = document.getElementById('mf-local-file-select');
        if (!sel) return;
        try {
            const data = await api('/api/v1/local-files?recursive=1');
            localFilesCache = data.files || [];
            renderLocalFiles(localFilesCache);
        } catch (e) {
            showAlert(t('local_files_err', { err: e.message }), true);
        }
    }

    function renderResources(list) {
        const tbody = document.getElementById('mf-resources-tbody');
        if (!tbody) return;
        const nodeNameByUid = {};
        if (topologyCache && Array.isArray(topologyCache.nodes)) {
            topologyCache.nodes.forEach((n) => { nodeNameByUid[n.node_uid] = n.display_name; });
        }
        tbody.innerHTML = (list || []).map((r) => {
            const isOffice = r.onlyoffice_supported !== false;
            const editorHref = url('/editor/' + encodeURIComponent(r.resource_uid));
            const downloadHref = url('/api/v1/resources/' + encodeURIComponent(r.resource_uid) + '/download');
            const localPath = String(r.local_path || '/');
            const parentDir = localPath.includes('/') ? (localPath.slice(0, localPath.lastIndexOf('/')) || '/') : '/';
            const filesBase = window.OC && OC.generateUrl ? OC.generateUrl('/apps/files/files') : '/index.php/apps/files/files';
            const filesHref = filesBase + '?dir=' + encodeURIComponent(parentDir);
            const masterName = nodeNameByUid[r.active_master_uid];
            const masterLabel = masterName
                ? `<strong>${esc(masterName)}</strong><br><code title="${esc(r.active_master_uid)}">${esc(r.active_master_uid.slice(0, 8))}…</code>`
                : `<code title="${esc(r.active_master_uid)}">${esc(r.active_master_uid)}</code>`;
            const sharesHtml = (r.shares || []).map((s) => {
                const nName = nodeNameByUid[s.target_node_uid] || (s.target_node_uid || '').slice(0, 8);
                const permLabel = (Number(s.permissions) & 2) ? 'R/W' : 'R';
                return `<span class="mf-badge mf-share-pill">
                    <span>${esc(nName)}: ${esc(s.principal_type)}:${esc(s.principal_id)} (${permLabel})</span>
                    <button type="button" class="mf-del-share-btn" data-uid="${esc(r.resource_uid)}" data-share-id="${esc(s.id)}" title="${esc(t('del_share_title'))}">×</button>
                </span>`;
            }).join('') || `<span style="opacity:0.65;">${esc(t('no_shares'))}</span>`;
            const typeBadge = `<span class="mf-badge ${isOffice ? 'type-oo' : 'type-sync'}">${esc(t(isOffice ? 'mode_onlyoffice' : 'mode_file_sync'))}</span>`;
            const primaryAction = isOffice
                ? `<a class="mf-btn primary" href="${esc(editorHref)}" data-tip="${esc(t('btn_open_oo_tip'))}">${esc(t('btn_open_oo'))}</a>`
                : `<a class="mf-btn primary" href="${esc(downloadHref)}" data-tip="${esc(t('btn_download_tip'))}">${esc(t('btn_download'))}</a>
                   <a class="mf-btn" href="${esc(filesHref)}" data-tip="${esc(t('btn_open_files_tip'))}">${esc(t('btn_open_files'))}</a>`;
            return `<tr>
                <td><strong>${esc(r.file_name)}</strong> ${typeBadge}<br><small>${esc(r.local_path)}</small></td>
                <td>${masterLabel}</td>
                <td>e${esc(r.epoch)} / r${esc(r.revision)}</td>
                <td><span class="mf-badge ${esc(r.state)}">${esc(r.state)}</span></td>
                <td><div class="mf-shares-list">${sharesHtml}</div></td>
                <td>
                    <div class="mf-actions">
                        ${primaryAction}
                        <button type="button" class="mf-btn mf-open-share-btn" data-uid="${esc(r.resource_uid)}" data-name="${esc(r.file_name)}" data-tip="${esc(t('btn_share_tip'))}">${esc(t('btn_share'))}</button>
                        <button type="button" class="mf-btn mf-failover-btn" data-uid="${esc(r.resource_uid)}" data-tip="${esc(t('btn_failover_tip'))}">${esc(t('btn_failover'))}</button>
                        <button type="button" class="mf-btn danger mf-del-resource-btn" data-uid="${esc(r.resource_uid)}" data-name="${esc(r.file_name)}" data-tip="${esc(t('btn_delete_tip'))}">${esc(t('btn_delete'))}</button>
                    </div>
                </td>
            </tr>`;
        }).join('') || `<tr><td colspan="6">${esc(t('no_resources'))}</td></tr>`;

        tbody.querySelectorAll('.mf-del-share-btn').forEach((btn) => {
            btn.addEventListener('click', async () => {
                try {
                    await api('/api/v1/resources/' + encodeURIComponent(btn.dataset.uid) + '/shares/' + encodeURIComponent(btn.dataset.shareId), 'DELETE');
                    showAlert(t('share_deleted'));
                    loadResources();
                } catch (e) {
                    showAlert(e.message, true);
                }
            });
        });

        tbody.querySelectorAll('.mf-open-share-btn').forEach((btn) => {
            btn.addEventListener('click', () => {
                document.getElementById('mf-share-resource-uid').value = btn.dataset.uid;
                document.getElementById('mf-share-title').textContent = btn.dataset.name;
                const panel = document.getElementById('mf-share-panel');
                panel.style.display = 'block';
                const peerSel = document.getElementById('mf-share-peer');
                if (peerSel && peerSel.value) {
                    loadSharePrincipals(peerSel.value, true);
                }
                panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            });
        });

        tbody.querySelectorAll('.mf-failover-btn').forEach((btn) => {
            btn.addEventListener('click', async () => {
                try {
                    const res = await api('/api/v1/resources/' + encodeURIComponent(btn.dataset.uid) + '/failover', 'POST', { force_local: false });
                    showAlert('Failover: ' + JSON.stringify(res));
                    loadResources();
                } catch (e) {
                    showAlert(e.message, true);
                }
            });
        });

        tbody.querySelectorAll('.mf-del-resource-btn').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const name = btn.dataset.name || btn.dataset.uid;
                if (!window.confirm(t('confirm_delete_resource', { name }))) {
                    return;
                }
                try {
                    await api('/api/v1/resources/' + encodeURIComponent(btn.dataset.uid), 'DELETE');
                    showAlert(t('resource_deleted', { name }));
                    loadResources();
                } catch (e) {
                    showAlert(e.message, true);
                }
            });
        });
    }

    async function loadResources() {
        const tbody = document.getElementById('mf-resources-tbody');
        if (!tbody) return;
        try {
            const data = await api('/api/v1/resources');
            resourcesCache = data.resources || [];
            renderResources(resourcesCache);
        } catch (e) {
            showAlert(t('resources_load_err', { err: e.message }), true);
        }
    }

    async function loadNginxSnippet() {
        const pre = document.getElementById('mf-nginx-pre');
        if (!pre) return;
        try {
            const data = await api('/api/v1/nginx-config');
            pre.textContent = data.nginx_config || '';
            renderNginxApplyStatus(data.apply_status);
        } catch (e) {
            pre.textContent = 'Error: ' + e.message;
        }
    }

    function renderNginxApplyStatus(st) {
        nginxStatusCache = st || null;
        const badge = document.getElementById('mf-nginx-apply-status');
        const btn = document.getElementById('mf-apply-nginx');
        const cmdEl = document.getElementById('mf-nginx-installer-cmd');
        const elevatePanel = document.getElementById('mf-nginx-elevate-panel');
        if (!badge) return;
        if (!st) { badge.textContent = ''; return; }
        if (cmdEl && st.installer_command) {
            cmdEl.textContent = st.installer_command;
        }
        if (st.helper_installed) {
            const last = st.last_apply;
            badge.textContent = last
                ? (last.ok
                    ? t('nginx_status_applied', { time: new Date(last.applied_at * 1000).toLocaleTimeString() })
                    : t('nginx_status_err', { err: last.error || '' }))
                : t('nginx_status_ready');
            badge.className = 'mf-badge ' + (last && !last.ok ? 'offline' : 'online');
            if (btn) btn.disabled = false;
            if (elevatePanel) elevatePanel.style.display = 'none';
        } else if (st.can_elevate) {
            badge.textContent = t('nginx_status_elevate');
            badge.className = 'mf-badge readonly';
            if (btn) btn.disabled = false;
        } else if (st.has_local_nginx === false) {
            badge.textContent = t('nginx_status_docker');
            badge.className = 'mf-badge readonly';
            if (btn) btn.disabled = true;
        } else {
            badge.textContent = t('nginx_status_manual');
            badge.className = 'mf-badge offline';
            if (btn) btn.disabled = true;
        }
    }

    function notifyNginxApply(res, baseMsg = '') {
        if (!res || !res.nginx_apply) {
            if (baseMsg) showAlert(baseMsg);
            return;
        }
        const r = res.nginx_apply;
        const prefix = baseMsg ? baseMsg + ' | ' : '';
        if (r.ok) {
            showAlert(prefix + t('nginx_auto_ok'));
        } else {
            const errDetail = [r.message || r.error || 'error', r.detail].filter(Boolean).join(' — ');
            showAlert(prefix + t('nginx_auto_fail', { err: errDetail }), true);
        }
    }

    function formatInlineMd(text) {
        let s = esc(text);
        s = s.replace(/!\[([^\]]*)\]\((?:\.\.\/)?assets\/([a-zA-Z0-9._-]+)\)/g, (_, alt, file) => {
            const src = url('/api/v1/docs/assets/' + encodeURIComponent(file));
            return `<img src="${esc(src)}" alt="${alt}" class="mf-doc-img">`;
        });
        s = s.replace(/`([^`]+)`/g, '<code>$1</code>');
        s = s.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
        s = s.replace(/\[\[([^\]|#]+)(?:#[^\]]+)?\]\]/g, '<a href="#" class="mf-doc-wikilink" data-doc="$1.md">$1</a>');
        return s;
    }

    function renderMarkdown(md) {
        const lines = String(md || '').replace(/\r\n/g, '\n').split('\n');
        const out = [];
        let inCode = false;
        let codeLang = '';
        let codeLines = [];
        let inList = false;
        let inTable = false;

        const closeList = () => {
            if (inList) {
                out.push('</ul>');
                inList = false;
            }
        };
        const closeTable = () => {
            if (inTable) {
                out.push('</tbody></table>');
                inTable = false;
            }
        };

        for (let i = 0; i < lines.length; i++) {
            const line = lines[i];
            if (line.startsWith('```')) {
                closeList();
                closeTable();
                if (!inCode) {
                    inCode = true;
                    codeLang = line.slice(3).trim();
                    codeLines = [];
                } else {
                    out.push(`<pre><code class="lang-${esc(codeLang)}">${esc(codeLines.join('\n'))}</code></pre>`);
                    inCode = false;
                }
                continue;
            }
            if (inCode) {
                codeLines.push(line);
                continue;
            }
            if (/^---+$/.test(line.trim())) {
                closeList();
                closeTable();
                out.push('<hr>');
                continue;
            }
            if (line.trim().startsWith('|') && line.trim().endsWith('|')) {
                closeList();
                const cells = line.trim().slice(1, -1).split('|').map((c) => c.trim());
                if (cells.every((c) => /^:?-+:?$/.test(c))) {
                    continue;
                }
                if (!inTable) {
                    const nextLine = (lines[i + 1] || '').trim();
                    const isHeader = nextLine.startsWith('|') && nextLine.includes('---');
                    out.push('<table>');
                    if (isHeader) {
                        out.push('<thead><tr>' + cells.map((c) => `<th>${formatInlineMd(c)}</th>`).join('') + '</tr></thead><tbody>');
                    } else {
                        out.push('<tbody><tr>' + cells.map((c) => `<td>${formatInlineMd(c)}</td>`).join('') + '</tr>');
                    }
                    inTable = true;
                } else {
                    out.push('<tr>' + cells.map((c) => `<td>${formatInlineMd(c)}</td>`).join('') + '</tr>');
                }
                continue;
            }
            closeTable();

            const heading = line.match(/^(#{1,3})\s+(.+)$/);
            if (heading) {
                closeList();
                const lvl = heading[1].length;
                out.push(`<h${lvl}>${formatInlineMd(heading[2])}</h${lvl}>`);
                continue;
            }
            const listItem = line.match(/^\s*(?:-|\*|\d+\.)\s+(.+)$/);
            if (listItem) {
                if (!inList) {
                    out.push('<ul>');
                    inList = true;
                }
                out.push(`<li>${formatInlineMd(listItem[1])}</li>`);
                continue;
            }
            closeList();

            if (line.startsWith('>')) {
                out.push(`<blockquote>${formatInlineMd(line.replace(/^>\s?/, ''))}</blockquote>`);
                continue;
            }
            if (line.trim() === '') {
                continue;
            }
            out.push(`<p>${formatInlineMd(line)}</p>`);
        }
        closeList();
        closeTable();
        return out.join('\n');
    }

    async function loadDocContent(name) {
        const contentEl = document.getElementById('mf-doc-content');
        const dlEl = document.getElementById('mf-doc-download');
        if (!contentEl || !name) return;
        const lang = I18N.getLang();
        if (dlEl) {
            dlEl.href = url('/api/v1/docs/' + encodeURIComponent(name) + '?download=1&lang=' + encodeURIComponent(lang));
            dlEl.setAttribute('download', name);
        }
        contentEl.textContent = t('docs_doc_loading');
        try {
            const data = await api('/api/v1/docs/' + encodeURIComponent(name) + '?lang=' + encodeURIComponent(lang));
            contentEl.innerHTML = renderMarkdown(data.content || '');
            contentEl.querySelectorAll('.mf-doc-wikilink').forEach((link) => {
                link.addEventListener('click', (e) => {
                    e.preventDefault();
                    const target = link.dataset.doc;
                    const sel = document.getElementById('mf-doc-select');
                    if (sel && Array.from(sel.options).some((o) => o.value === target)) {
                        sel.value = target;
                        loadDocContent(target);
                    }
                });
            });
        } catch (e) {
            contentEl.textContent = t('docs_load_err', { err: e.message });
        }
    }

    async function loadDocsList(forceReload = false) {
        const sel = document.getElementById('mf-doc-select');
        if (!sel) return;
        const lang = I18N.getLang();
        if (!forceReload && sel.options.length > 0 && docsLoadedLang === lang) {
            return;
        }
        const prevSelected = sel.value;
        try {
            const data = await api('/api/v1/docs?lang=' + encodeURIComponent(lang));
            const docs = data.docs || [];
            docsLoadedLang = lang;
            sel.innerHTML = docs.map((d) => `<option value="${esc(d.name)}">${esc(d.title)} (${esc(d.name)})</option>`).join('');
            if (docs.length > 0) {
                const pick = docs.some((d) => d.name === prevSelected) ? prevSelected : docs[0].name;
                sel.value = pick;
                loadDocContent(pick);
            } else {
                document.getElementById('mf-doc-content').textContent = t('docs_empty');
            }
            if (!sel.dataset.bound) {
                sel.dataset.bound = '1';
                sel.addEventListener('change', () => loadDocContent(sel.value));
            }
        } catch (e) {
            document.getElementById('mf-doc-content').textContent = t('docs_list_err', { err: e.message });
        }
    }

    // Event bindings
    const publishBtn = document.getElementById('mf-publish-btn');
    if (publishBtn) {
        publishBtn.addEventListener('click', async () => {
            const fileId = parseInt(document.getElementById('mf-local-file-select').value, 10);
            const failoverMode = document.getElementById('mf-failover-mode').value;
            if (!fileId) {
                showAlert(t('select_file_err'), true);
                return;
            }
            try {
                await api('/api/v1/resources/publish', 'POST', {
                    file_id: fileId,
                    failover_mode: failoverMode,
                    priority: 10,
                });
                showAlert(t('file_published_ok'));
                loadResources();
            } catch (e) {
                showAlert(e.message, true);
            }
        });
    }

    const sharePeerSel = document.getElementById('mf-share-peer');
    if (sharePeerSel) {
        sharePeerSel.addEventListener('change', () => {
            loadSharePrincipals(sharePeerSel.value, false);
        });
    }

    const shareTypeSel = document.getElementById('mf-share-principal-type');
    if (shareTypeSel) {
        shareTypeSel.addEventListener('change', () => {
            const peerVal = sharePeerSel ? sharePeerSel.value : '';
            if (peerVal && principalsCache[peerVal]) {
                renderSharePrincipalOptions(principalsCache[peerVal]);
            } else if (peerVal) {
                loadSharePrincipals(peerVal, false);
            }
        });
    }

    const sharePrincipalSel = document.getElementById('mf-share-principal-select');
    if (sharePrincipalSel) {
        sharePrincipalSel.addEventListener('change', syncPrincipalInputVisibility);
    }

    const shareRefreshBtn = document.getElementById('mf-share-refresh-principals');
    if (shareRefreshBtn) {
        shareRefreshBtn.addEventListener('click', () => {
            if (sharePeerSel && sharePeerSel.value) {
                loadSharePrincipals(sharePeerSel.value, true);
            }
        });
    }

    const shareSubmit = document.getElementById('mf-share-submit');
    if (shareSubmit) {
        shareSubmit.addEventListener('click', async () => {
            const resourceUid = document.getElementById('mf-share-resource-uid').value;
            const targetNodeUid = document.getElementById('mf-share-peer').value;
            const principalType = document.getElementById('mf-share-principal-type').value;
            const selectEl = document.getElementById('mf-share-principal-select');
            const inputEl = document.getElementById('mf-share-principal-id');
            const principalId = (selectEl && selectEl.value && selectEl.value !== '__manual__')
                ? selectEl.value.trim()
                : (inputEl ? inputEl.value.trim() : '');
            const priority = parseInt(document.getElementById('mf-share-priority').value, 10) || 100;

            if (!principalId) {
                showAlert(t('share_principal_required'), true);
                return;
            }

            try {
                await api('/api/v1/resources/' + encodeURIComponent(resourceUid) + '/share', 'POST', {
                    target_node_uid: targetNodeUid,
                    principal_type: principalType,
                    principal_id: principalId,
                    permissions: 3,
                    priority,
                });
                document.getElementById('mf-share-panel').style.display = 'none';
                showAlert(t('share_sent', { uid: targetNodeUid }));
                loadResources();
            } catch (e) {
                showAlert(e.message, true);
            }
        });
    }

    const shareCancel = document.getElementById('mf-share-cancel');
    if (shareCancel) {
        shareCancel.addEventListener('click', () => {
            document.getElementById('mf-share-panel').style.display = 'none';
        });
    }

    if (isAdmin) {
        document.getElementById('mf-save-local-node').addEventListener('click', async () => {
            try {
                const res = await api('/api/v1/node/init', 'POST', {
                    display_name: document.getElementById('mf-node-name').value,
                    base_url: document.getElementById('mf-node-base-url').value,
                    ds_public_url: document.getElementById('mf-node-ds-public').value,
                    ds_internal_url: document.getElementById('mf-node-ds-internal').value,
                    ds_jwt_secret: document.getElementById('mf-node-ds-jwt').value,
                    ds_jwt_enabled: document.getElementById('mf-node-ds-jwt-enabled').checked,
                    allow_insecure_tls: document.getElementById('mf-node-allow-insecure-tls').checked,
                });
                notifyNginxApply(res, t('local_node_saved'));
                loadTopology();
            } catch (e) {
                showAlert(e.message, true);
            }
        });

        document.getElementById('mf-add-peer-btn').addEventListener('click', async () => {
            const groupsRaw = document.getElementById('mf-peer-groups').value.trim();
            const groups = groupsRaw ? groupsRaw.split(',').map((s) => s.trim()).filter(Boolean) : [];
            try {
                const res = await api('/api/v1/peers', 'POST', {
                    base_url: document.getElementById('mf-peer-url').value,
                    bootstrap_token: document.getElementById('mf-peer-token').value,
                    connection_mode: document.getElementById('mf-peer-mode').value,
                    allow_discovery: true,
                    allowed_groups: groups,
                });
                notifyNginxApply(res, t('peer_linked_ok'));
                loadTopology();
            } catch (e) {
                showAlert(e.message, true);
            }
        });

        document.getElementById('mf-refresh-nginx').addEventListener('click', loadNginxSnippet);

        document.getElementById('mf-apply-nginx').addEventListener('click', async () => {
            if (nginxStatusCache && !nginxStatusCache.helper_installed && nginxStatusCache.can_elevate) {
                const panel = document.getElementById('mf-nginx-elevate-panel');
                if (panel) {
                    panel.style.display = 'block';
                    const userInput = document.getElementById('mf-os-user');
                    if (userInput) userInput.focus();
                }
                return;
            }
            const btn = document.getElementById('mf-apply-nginx');
            btn.disabled = true;
            try {
                const res = await api('/api/v1/nginx-config/apply', 'POST', {});
                const errDetail = [res.message || res.error, res.detail].filter(Boolean).join(' — ');
                showAlert(res.ok ? t('nginx_apply_ok') : errDetail, !res.ok);
            } catch (e) {
                showAlert(e.message, true);
            } finally {
                btn.disabled = false;
                loadNginxSnippet();
            }
        });

        const elevateCancel = document.getElementById('mf-nginx-elevate-cancel');
        if (elevateCancel) {
            elevateCancel.addEventListener('click', () => {
                document.getElementById('mf-os-password').value = '';
                document.getElementById('mf-nginx-elevate-panel').style.display = 'none';
            });
        }

        const elevateSubmit = document.getElementById('mf-nginx-elevate-submit');
        if (elevateSubmit) {
            elevateSubmit.addEventListener('click', async () => {
                const osUser = document.getElementById('mf-os-user').value.trim();
                const osPassEl = document.getElementById('mf-os-password');
                const osPassword = osPassEl.value;
                if (!osUser || !osPassword) {
                    showAlert(t('nginx_elevate_need_creds'), true);
                    return;
                }
                elevateSubmit.disabled = true;
                try {
                    const res = await api('/api/v1/nginx-config/apply', 'POST', {
                        os_user: osUser,
                        os_password: osPassword,
                    });
                    if (res.ok) {
                        document.getElementById('mf-nginx-elevate-panel').style.display = 'none';
                        showAlert(t('nginx_elevate_ok'));
                    } else {
                        const errDetail = [res.message || res.error, res.detail].filter(Boolean).join(' — ');
                        showAlert(t('nginx_elevate_err', { err: errDetail }), true);
                    }
                } catch (e) {
                    showAlert(t('nginx_elevate_err', { err: e.message }), true);
                } finally {
                    osPassEl.value = '';
                    elevateSubmit.disabled = false;
                    loadNginxSnippet();
                }
            });
        }

        const failoverSel = document.getElementById('mf-failover-mode');
        if (failoverSel) {
            failoverSel.addEventListener('change', updateFailoverHint);
            updateFailoverHint();
        }

        const fileFilterEl = document.getElementById('mf-local-file-filter');
        if (fileFilterEl) {
            fileFilterEl.addEventListener('input', () => {
                if (localFilesCache) renderLocalFiles(localFilesCache);
            });
        }

        const sysCfgBtn = document.getElementById('mf-syscfg-check-btn');
        if (sysCfgBtn) {
            sysCfgBtn.addEventListener('click', async () => {
                try {
                    const offlineMode = document.getElementById('mf-syscfg-offline').checked;
                    const res = await api('/api/v1/system-config/check', 'POST', { offline_mode: offlineMode });
                    const r = res.report || {};
                    const changedKeys = Object.keys(r).filter((k) => r[k] && r[k].changed);
                    showAlert(changedKeys.length
                        ? t('syscfg_updated', { keys: changedKeys.join(', ') })
                        : t('syscfg_already_ok'));
                    loadTopology();
                } catch (e) {
                    showAlert(e.message, true);
                }
            });
        }
    }

    loadLocalFiles();
    loadTopology().then(() => loadResources());
})();
