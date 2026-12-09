/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

(() => {
    'use strict';

    const supportedExt = new Set([
        'xlsx', 'xls', 'xlsm', 'xlt', 'xltx', 'xltm', 'ods', 'ots', 'fods', 'csv',
        'docx', 'doc', 'docm', 'dot', 'dotx', 'dotm', 'odt', 'ott', 'fodt', 'rtf',
        'pptx', 'ppt', 'pptm', 'pot', 'potx', 'pps', 'ppsx', 'odp', 'otp', 'fodp',
    ]);
    let byFileId = {};
    let byPath = {};

    function apiUrl(path) {
        return window.OC && OC.generateUrl
            ? OC.generateUrl('/apps/mesh_federation' + path)
            : '/index.php/apps/mesh_federation' + path;
    }

    function openEditor(resourceUid) {
        window.location.href = apiUrl('/editor/' + encodeURIComponent(resourceUid));
    }

    function getNodePath(node) {
        if (!node) return '';
        const raw = typeof node.path === 'string'
            ? node.path
            : (typeof node.getPath === 'function' ? node.getPath() : '');
        if (raw) {
            return '/' + raw.replace(/^\/+/, '');
        }
        const name = typeof node.getName === 'function' ? node.getName() : (node.basename || node.displayname || '');
        return name ? '/' + name.replace(/^\/+/, '') : '';
    }

    function getNodeFileId(node) {
        if (!node) return 0;
        return Number(node.fileid || node.id || (node._attributes && node._attributes.fileid) || 0) || 0;
    }

    function lookupCachedResource(fileId, path) {
        if (fileId > 0 && byFileId[String(fileId)]) {
            return byFileId[String(fileId)];
        }
        if (path && byPath[path]) {
            return byPath[path];
        }
        return '';
    }

    async function preloadFederatedMap() {
        try {
            const resp = await fetch(apiUrl('/api/v1/files/federated'), {
                headers: {
                    'Accept': 'application/json',
                    'requesttoken': window.OC ? OC.requestToken : '',
                },
                credentials: 'same-origin',
            });
            if (!resp.ok) return;
            const data = await resp.json();
            byFileId = data.by_file_id || {};
            byPath = data.by_path || {};
        } catch (_) {
            // Ignore preload errors
        }
    }

    async function resolveAndOpen(fileId, path) {
        const cached = lookupCachedResource(fileId, path);
        if (cached) {
            openEditor(cached);
            return true;
        }
        try {
            const q = `?file_id=${encodeURIComponent(String(fileId || 0))}&path=${encodeURIComponent(path || '')}`;
            const resp = await fetch(apiUrl('/api/v1/files/resolve' + q), {
                headers: {
                    'Accept': 'application/json',
                    'requesttoken': window.OC ? OC.requestToken : '',
                },
                credentials: 'same-origin',
            });
            const data = await resp.json().catch(() => ({}));
            if (data.federated && data.resource_uid) {
                openEditor(data.resource_uid);
                return true;
            }
        } catch (_) {
            // Fall through
        }
        return false;
    }

    // Direct capture-phase click interception in Nextcloud 31 Files list
    document.addEventListener('click', (e) => {
        if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) {
            return;
        }
        const target = e.target;
        if (!target || typeof target.closest !== 'function') {
            return;
        }
        // Ignore clicks on checkboxes, action menus, rename inputs, etc.
        if (target.closest('.files-list__row-actions, .action-menu, input, .v-popper__popper, [data-cy-files-list-row-actions]')) {
            return;
        }
        const clickTrigger = target.closest('.files-list__row-name-link, .files-list__row-name, button[aria-label="Download"], a.name, td.filename');
        if (!clickTrigger) {
            return;
        }
        const row = target.closest('tr[data-id], tr[data-cy-files-list-row], .files-list__row');
        if (!row) {
            return;
        }

        const fileId = Number(row.dataset.id || row.dataset.fileid || row.getAttribute('data-cy-files-list-row-fileid') || 0) || 0;
        const nameEl = row.querySelector('.files-list__row-name-text, .nametext, .innernametext');
        const fileName = (row.getAttribute('data-cy-files-list-row-name') || (nameEl ? nameEl.textContent : '') || '').trim();
        const dir = new URLSearchParams(window.location.search).get('dir') || '/';
        const fullPath = fileName ? ((dir === '/' ? '' : dir.replace(/\/+$/, '')) + '/' + fileName) : '';

        const cached = lookupCachedResource(fileId, fullPath);
        const ext = (fileName.split('.').pop() || '').toLowerCase();
        const isOffice = supportedExt.has(ext);
        const inFedFolder = fullPath.startsWith('/Federation/') || fullPath.startsWith('/MeshFederation/');

        if (isOffice && (cached || inFedFolder)) {
            e.preventDefault();
            e.stopPropagation();
            if (typeof e.stopImmediatePropagation === 'function') {
                e.stopImmediatePropagation();
            }
            resolveAndOpen(fileId, fullPath);
        }
    }, true);

    function registerModernNcAction() {
        if (!window._nc_file_actions || !Array.isArray(window._nc_file_actions)) {
            return false;
        }
        window._nc_file_actions.push({
            id: 'mesh-federation-open',
            displayName: () => {
                let lang = 'en';
                try {
                    const stored = window.localStorage.getItem('mf_lang');
                    if (stored === 'ru' || stored === 'en') {
                        lang = stored;
                    } else {
                        const docLang = (document.documentElement.lang || '').toLowerCase();
                        lang = docLang.startsWith('ru') ? 'ru' : 'en';
                    }
                } catch (_) {}
                return lang === 'ru' ? 'Открыть в OnlyOffice (Federation)' : 'Open in OnlyOffice (Federation)';
            },
            default: true,
            order: -100,
            iconSvgInline: () => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="5" r="2.5"/><circle cx="5" cy="18" r="2.5"/><circle cx="19" cy="18" r="2.5"/><line x1="10.8" y1="7.2" x2="6.2" y2="15.8"/><line x1="13.2" y1="7.2" x2="17.8" y2="15.8"/><line x1="7.5" y1="18" x2="16.5" y2="18"/></svg>',
            enabled: (nodes) => {
                if (!Array.isArray(nodes) || nodes.length !== 1) return false;
                const node = nodes[0];
                const fid = getNodeFileId(node);
                const path = getNodePath(node);
                const ext = path.split('.').pop().toLowerCase();
                if (!supportedExt.has(ext)) return false;
                if (lookupCachedResource(fid, path)) return true;
                return path.startsWith('/Federation/') || path.startsWith('/MeshFederation/');
            },
            exec: async (node) => {
                const fid = getNodeFileId(node);
                const path = getNodePath(node);
                const opened = await resolveAndOpen(fid, path);
                if (!opened) {
                    window.location.href = apiUrl('/');
                }
                return true;
            },
        });
        return true;
    }

    preloadFederatedMap();
    if (!registerModernNcAction()) {
        window.addEventListener('DOMContentLoaded', () => {
            registerModernNcAction();
        });
    }
})();
