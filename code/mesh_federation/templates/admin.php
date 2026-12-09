<?php
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
style('mesh_federation', 'style');
$snapshot = $_['snapshot'] ?? [];
$nginxSnippet = $_['nginxSnippet'] ?? '';
?>
<div id="mf-admin-settings" class="section">
    <h2>Mesh Federation</h2>
    <p class="settings-hint">
        Manage the N-node federation mesh and OnlyOffice DocumentServer routing in the
        <a class="button" href="<?php p(\OC::$server->getURLGenerator()->linkToRoute('mesh_federation.page.index')); ?>">Open Mesh Federation Dashboard</a>
    </p>
    <div class="mf-card">
        <h3>Local Node</h3>
        <pre class="mf-pre"><?php p((string)json_encode($snapshot['local_node'] ?? null, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)); ?></pre>
        <h4>Bootstrap Token</h4>
        <code><?php p((string)($snapshot['bootstrap_token'] ?? '')); ?></code>
    </div>
    <div class="mf-card">
        <h3>Nginx Proxy Config</h3>
        <pre class="mf-pre"><?php p($nginxSnippet); ?></pre>
    </div>
</div>
