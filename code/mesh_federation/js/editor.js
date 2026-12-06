(() => {
    'use strict';

    const root = document.getElementById('mf-editor-root');
    if (!root) {
        return;
    }
    const resourceUid = root.dataset.resourceUid;
    const I18N = window.MeshI18n || {
        getLang: () => 'en',
        t: (k) => k,
        applyDom: () => {},
        mountLangSwitch: () => {},
    };
    const t = (k, vars) => I18N.t(k, vars);

    I18N.applyDom(document);
    I18N.mountLangSwitch(document.getElementById('mf-lang-switch'), () => {
        if (lastSessionErrorKey) {
            showError(t(lastSessionErrorKey, lastSessionErrorVars));
        }
    });

    let lastSessionErrorKey = '';
    let lastSessionErrorVars = {};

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
            throw new Error(data.error || ('HTTP ' + resp.status));
        }
        return data;
    }

    function showError(msg) {
        const box = document.getElementById('mf-ed-error');
        box.style.display = 'block';
        box.textContent = msg;
    }

    function loadScript(src) {
        return new Promise((resolve, reject) => {
            const s = document.createElement('script');
            s.src = src;
            s.onload = resolve;
            s.onerror = () => reject(new Error('Failed to load OnlyOffice API script: ' + src));
            document.head.appendChild(s);
        });
    }

    async function initEditor() {
        try {
            const session = await api('/api/v1/resources/' + encodeURIComponent(resourceUid) + '/session');
            const res = session.resource || {};

            document.getElementById('mf-ed-title').textContent = res.file_name || resourceUid;
            const masterEl = document.getElementById('mf-ed-master');
            if (masterEl) {
                masterEl.textContent = 'Master: ' + (session.active_master_name || session.active_master_uid || res.active_master_uid || '-');
            }
            const epochEl = document.getElementById('mf-ed-epoch');
            if (epochEl) {
                epochEl.textContent = `Epoch: ${res.epoch ?? '-'} / Rev: ${res.revision ?? '-'}`;
            }
            const modeEl = document.getElementById('mf-ed-mode');
            if (modeEl) {
                modeEl.textContent = 'Mode: ' + (session.connection_mode || '-');
            }

            const stateEl = document.getElementById('mf-ed-state');
            if (stateEl) {
                stateEl.textContent = res.state || 'unknown';
                stateEl.className = 'mf-badge ' + (res.state || '');
            }

            const isOk = session.status === 'ok' || session.status === 'readonly_fallback';
            if (!isOk || !session.editor_config || !session.ds_browser_url) {
                const isAdmin = root.dataset.isAdmin === '1';
                lastSessionErrorKey = isAdmin ? 'ed_master_unreachable_admin' : 'ed_master_unreachable_user';
                lastSessionErrorVars = { err: session.error || session.status };
                showError(t(lastSessionErrorKey, lastSessionErrorVars));
                return;
            }

            if (session.status === 'readonly_fallback') {
                const isAdmin = root.dataset.isAdmin === '1';
                lastSessionErrorKey = isAdmin ? 'ed_readonly_admin' : 'ed_readonly_user';
                lastSessionErrorVars = {};
                showError(t(lastSessionErrorKey));
            }

            let dsBase = (session.ds_browser_url || '').replace(/\/+$/, '');
            if (session.connection_mode === 'proxy' && session.ds_proxy_path) {
                dsBase = window.location.origin + '/' + session.ds_proxy_path.replace(/^\/+/, '').replace(/\/+$/, '');
            } else if (window.location.protocol === 'https:' && dsBase.startsWith('http://') && session.local_proxy_path) {
                dsBase = window.location.origin + '/' + session.local_proxy_path.replace(/^\/+/, '').replace(/\/+$/, '');
            } else if (dsBase.startsWith('/')) {
                dsBase = window.location.origin + dsBase;
            }
            await loadScript(dsBase + '/web-apps/apps/api/documents/api.js');

            if (!window.DocsAPI || !window.DocsAPI.DocEditor) {
                throw new Error('DocsAPI.DocEditor is unavailable after loading ' + dsBase);
            }

            const cfg = session.editor_config;
            cfg.editorConfig = cfg.editorConfig || {};
            cfg.editorConfig.lang = I18N.getLang();
            cfg.width = '100%';
            cfg.height = '100%';
            new window.DocsAPI.DocEditor('mf-onlyoffice-container', cfg);
        } catch (err) {
            showError(t('ed_init_err', { err: err.message }));
        }
    }

    const forcesaveBtn = document.getElementById('mf-ed-forcesave');
    if (forcesaveBtn) {
        forcesaveBtn.addEventListener('click', async () => {
            try {
                const res = await api('/api/v1/resources/' + encodeURIComponent(resourceUid) + '/forcesave', 'POST', {});
                alert(t('ed_forcesave_sent', { res: JSON.stringify(res) }));
            } catch (e) {
                showError(t('ed_forcesave_err', { err: e.message }));
            }
        });
    }

    const failoverBtn = document.getElementById('mf-ed-failover');
    if (failoverBtn) {
        failoverBtn.addEventListener('click', async () => {
            try {
                const res = await api('/api/v1/resources/' + encodeURIComponent(resourceUid) + '/failover', 'POST', { force_local: false });
                alert(t('ed_failover_res', { res: JSON.stringify(res) }));
                window.location.reload();
            } catch (e) {
                showError(t('ed_failover_err', { err: e.message }));
            }
        });
    }

    const branchBtn = document.getElementById('mf-ed-branch');
    if (branchBtn) {
        branchBtn.addEventListener('click', async () => {
            try {
                const res = await api('/api/v1/resources/' + encodeURIComponent(resourceUid) + '/branch', 'POST', {});
                const branchUid = res.branch && res.branch.resource_uid;
                if (branchUid) {
                    window.location.href = url('/editor/' + encodeURIComponent(branchUid));
                }
            } catch (e) {
                showError(t('ed_branch_err', { err: e.message }));
            }
        });
    }

    const refreshBtn = document.getElementById('mf-ed-refresh');
    if (refreshBtn) {
        refreshBtn.addEventListener('click', () => {
            window.location.reload();
        });
    }

    initEditor();
})();
