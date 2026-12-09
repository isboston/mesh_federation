<?php
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
script('mesh_federation', 'i18n');
script('mesh_federation', 'editor');
style('mesh_federation', 'style');
$isAdmin = !empty($_['isAdmin']);
?>
<div id="mf-editor-root" class="mf-editor-wrap" data-resource-uid="<?php p($_['resourceUid']); ?>" data-is-admin="<?php p($isAdmin ? '1' : '0'); ?>">
    <div class="mf-editor-bar">
        <div class="mf-editor-meta">
            <strong id="mf-ed-title" data-i18n="ed_loading">Loading document...</strong>
            <span id="mf-ed-master" class="mf-badge">Master: -</span>
            <span id="mf-ed-epoch" class="mf-badge">Epoch: - / Rev: -</span>
            <span id="mf-ed-mode" class="mf-badge">Mode: -</span>
            <span id="mf-ed-state" class="mf-badge">-</span>
        </div>
        <div class="mf-actions">
            <?php if ($isAdmin): ?>
                <button type="button" id="mf-ed-forcesave" class="mf-btn" data-i18n="ed_forcesave" data-i18n-tip="ed_forcesave_tip" data-tip="Forces DocumentServer to flush in-memory edits to disk and replicate to peers immediately">ForceSave Now</button>
                <button type="button" id="mf-ed-failover" class="mf-btn" data-i18n="ed_failover" data-i18n-tip="ed_failover_tip" data-tip="Checks current Master availability and promotes a standby Master by quorum if needed">Check / Take Over Master</button>
                <button type="button" id="mf-ed-branch" class="mf-btn" data-i18n="ed_branch" data-i18n-tip="ed_branch_tip" data-tip="Creates an independent local copy of the document to edit without quorum during network split">Autonomous Branch</button>
                <button type="button" id="mf-ed-refresh" class="mf-btn" data-i18n="ed_refresh" data-i18n-tip="ed_refresh_tip" data-tip="Reloads editor session and refreshes document status">Refresh</button>
                <a href="<?php p(\OC::$server->getURLGenerator()->linkToRoute('mesh_federation.page.index')); ?>" class="mf-btn" data-i18n="ed_back_mesh" data-i18n-tip="ed_back_mesh_tip" data-tip="Return to Mesh Federation control panel">Back to Mesh</a>
            <?php else: ?>
                <button type="button" class="mf-btn" disabled aria-disabled="true" data-i18n="ed_forcesave" data-i18n-tip="ed_admin_only_tip" data-tip="Administrators only">ForceSave Now</button>
                <button type="button" class="mf-btn" disabled aria-disabled="true" data-i18n="ed_failover" data-i18n-tip="ed_admin_only_tip" data-tip="Administrators only">Check / Take Over Master</button>
                <button type="button" class="mf-btn" disabled aria-disabled="true" data-i18n="ed_branch" data-i18n-tip="ed_admin_only_tip" data-tip="Administrators only">Autonomous Branch</button>
                <button type="button" id="mf-ed-refresh" class="mf-btn" data-i18n="ed_refresh" data-i18n-tip="ed_refresh_tip" data-tip="Reloads editor session and refreshes document status">Refresh</button>
                <a href="<?php p(\OC::$server->getURLGenerator()->linkToRoute('files.view.index')); ?>" class="mf-btn" data-i18n="ed_back_files" data-i18n-tip="ed_back_files_tip" data-tip="Return to Nextcloud Files">Back to Files</a>
            <?php endif; ?>
            <div id="mf-lang-switch" class="mf-lang-switch" aria-label="Language"></div>
        </div>
    </div>
    <div id="mf-ed-error" class="mf-card" style="display:none; margin:16px;"></div>
    <div class="mf-editor-frame">
        <div id="mf-onlyoffice-container"></div>
    </div>
</div>
