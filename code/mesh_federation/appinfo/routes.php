<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

return [
    'routes' => [
        // UI Pages
        ['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
        ['name' => 'page#editor', 'url' => '/editor/{resourceUid}', 'verb' => 'GET'],

        // Local authenticated User/Admin UI API
        ['name' => 'admin_api#getTopology', 'url' => '/api/v1/topology', 'verb' => 'GET'],
        ['name' => 'admin_api#initLocalNode', 'url' => '/api/v1/node/init', 'verb' => 'POST'],
        ['name' => 'admin_api#addPeer', 'url' => '/api/v1/peers', 'verb' => 'POST'],
        ['name' => 'admin_api#updatePeer', 'url' => '/api/v1/peers/{nodeUid}', 'verb' => 'PUT'],
        ['name' => 'admin_api#deletePeer', 'url' => '/api/v1/peers/{nodeUid}', 'verb' => 'DELETE'],
        ['name' => 'admin_api#probePeer', 'url' => '/api/v1/peers/{nodeUid}/probe', 'verb' => 'POST'],
        ['name' => 'admin_api#getNginxSnippet', 'url' => '/api/v1/nginx-config', 'verb' => 'GET'],
        ['name' => 'admin_api#applyNginxConfig', 'url' => '/api/v1/nginx-config/apply', 'verb' => 'POST'],
        ['name' => 'admin_api#checkSystemConfig', 'url' => '/api/v1/system-config/check', 'verb' => 'POST'],
        ['name' => 'admin_api#listDocs', 'url' => '/api/v1/docs', 'verb' => 'GET'],
        ['name' => 'admin_api#getDocAsset', 'url' => '/api/v1/docs/assets/{file}', 'verb' => 'GET'],
        ['name' => 'admin_api#getDoc', 'url' => '/api/v1/docs/{name}', 'verb' => 'GET'],

        // Resource & Share Management API
        ['name' => 'resource_api#listResources', 'url' => '/api/v1/resources', 'verb' => 'GET'],
        ['name' => 'resource_api#listLocalFiles', 'url' => '/api/v1/local-files', 'verb' => 'GET'],
        ['name' => 'resource_api#publishFile', 'url' => '/api/v1/resources/publish', 'verb' => 'POST'],
        ['name' => 'resource_api#deleteResource', 'url' => '/api/v1/resources/{resourceUid}', 'verb' => 'DELETE'],
        ['name' => 'resource_api#shareResource', 'url' => '/api/v1/resources/{resourceUid}/share', 'verb' => 'POST'],
        ['name' => 'resource_api#unshareResource', 'url' => '/api/v1/resources/{resourceUid}/shares/{shareId}', 'verb' => 'DELETE'],
        ['name' => 'resource_api#getEditorSession', 'url' => '/api/v1/resources/{resourceUid}/session', 'verb' => 'GET'],
        ['name' => 'resource_api#downloadResource', 'url' => '/api/v1/resources/{resourceUid}/download', 'verb' => 'GET'],
        ['name' => 'resource_api#listFederatedFileMap', 'url' => '/api/v1/files/federated', 'verb' => 'GET'],
        ['name' => 'resource_api#resolveFile', 'url' => '/api/v1/files/resolve', 'verb' => 'GET'],
        ['name' => 'resource_api#triggerForceSave', 'url' => '/api/v1/resources/{resourceUid}/forcesave', 'verb' => 'POST'],
        ['name' => 'resource_api#triggerFailover', 'url' => '/api/v1/resources/{resourceUid}/failover', 'verb' => 'POST'],
        ['name' => 'resource_api#createAutonomousBranch', 'url' => '/api/v1/resources/{resourceUid}/branch', 'verb' => 'POST'],
        ['name' => 'resource_api#getAuditLog', 'url' => '/api/v1/resources/{resourceUid}/audit', 'verb' => 'GET'],
        ['name' => 'resource_api#discoverPrincipals', 'url' => '/api/v1/discovery/principals', 'verb' => 'GET'],

        // OnlyOffice DocumentServer Endpoints (token/JWT authenticated)
        ['name' => 'onlyoffice#download', 'url' => '/onlyoffice/download/{resourceUid}', 'verb' => 'GET'],
        ['name' => 'onlyoffice#callback', 'url' => '/onlyoffice/callback/{resourceUid}', 'verb' => 'POST'],

        // Server-to-Server (S2S) Ed25519 Signed Mesh Protocol
        ['name' => 's2s#health', 'url' => '/s2s/v1/health', 'verb' => 'GET'],
        ['name' => 's2s#handshake', 'url' => '/s2s/v1/handshake', 'verb' => 'POST'],
        ['name' => 's2s#requestSession', 'url' => '/s2s/v1/resources/{resourceUid}/session', 'verb' => 'POST'],
        ['name' => 's2s#requestForceSave', 'url' => '/s2s/v1/resources/{resourceUid}/forcesave', 'verb' => 'POST'],
        ['name' => 's2s#receiveShareInvite', 'url' => '/s2s/v1/resources/{resourceUid}/invite', 'verb' => 'POST'],
        ['name' => 's2s#receiveUnshare', 'url' => '/s2s/v1/resources/{resourceUid}/unshare', 'verb' => 'POST'],
        ['name' => 's2s#receiveDeleteResource', 'url' => '/s2s/v1/resources/{resourceUid}/delete', 'verb' => 'POST'],
        ['name' => 's2s#receiveReplication', 'url' => '/s2s/v1/resources/{resourceUid}/replicate', 'verb' => 'POST'],
        ['name' => 's2s#receiveReplicationAck', 'url' => '/s2s/v1/resources/{resourceUid}/replicate-ack', 'verb' => 'POST'],
        ['name' => 's2s#pullReplication', 'url' => '/s2s/v1/resources/{resourceUid}/pull', 'verb' => 'GET'],
        ['name' => 's2s#failoverVote', 'url' => '/s2s/v1/resources/{resourceUid}/failover-vote', 'verb' => 'POST'],
        ['name' => 's2s#notifyMasterChange', 'url' => '/s2s/v1/resources/{resourceUid}/master-announce', 'verb' => 'POST'],
        ['name' => 's2s#discoverPrincipals', 'url' => '/s2s/v1/discovery/principals', 'verb' => 'GET'],
    ],
];
