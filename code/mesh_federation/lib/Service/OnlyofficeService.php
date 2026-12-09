<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Service;

use OCA\MeshFederation\Db\AuditLogMapper;
use OCA\MeshFederation\Db\Link;
use OCA\MeshFederation\Db\LinkMapper;
use OCA\MeshFederation\Db\NodeMapper;
use OCA\MeshFederation\Db\Resource;
use OCA\MeshFederation\Db\ResourceMapper;
use OCA\MeshFederation\Db\Share;
use OCA\MeshFederation\Db\ShareMapper;
use OCP\Http\Client\IClientService;
use OCP\IDBConnection;
use RuntimeException;

class OnlyofficeService {
    public const SUPPORTED_EXTENSIONS = [
        'xlsx', 'xls', 'xlsm', 'xlt', 'xltx', 'xltm', 'ods', 'ots', 'fods', 'csv',
        'docx', 'doc', 'docm', 'dot', 'dotx', 'dotm', 'odt', 'ott', 'fodt', 'rtf',
        'pptx', 'ppt', 'pptm', 'pot', 'potx', 'pps', 'ppsx', 'odp', 'otp', 'fodp',
    ];

    public static function isOnlyofficeSupported(string $fileName): bool {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        return $ext !== '' && in_array($ext, self::SUPPORTED_EXTENSIONS, true);
    }

    public function __construct(
        private IDBConnection $db,
        private IClientService $httpClient,
        private TopologyService $topology,
        private CryptoService $crypto,
        private StorageService $storage,
        private ReplicationService $replication,
        private FailoverService $failover,
        private S2sClient $s2sClient,
        private NodeMapper $nodeMapper,
        private LinkMapper $linkMapper,
        private ResourceMapper $resourceMapper,
        private ShareMapper $shareMapper,
        private AuditLogMapper $auditLog,
    ) {}

    /**
     * Resolve editor session for a local Nextcloud user (routes to Active Master DS, with automatic failover).
     */
    public function resolveSessionForUser(string $resourceUid, string $userId, string $displayName, array $groupIds): array {
        $localNode = $this->topology->getLocalNode();
        $resource = $this->resourceMapper->findByUid($resourceUid);
        if ($resource === null) {
            throw new RuntimeException('Resource not found: ' . $resourceUid);
        }

        $permissions = $this->resolveUserPermissions($resource, $localNode->getNodeUid(), $userId, $groupIds);
        if (($permissions & Share::PERM_READ) === 0) {
            throw new RuntimeException('Access denied to mesh resource.');
        }
        $canWrite = ($permissions & Share::PERM_WRITE) === Share::PERM_WRITE
            && $resource->getState() !== Resource::STATE_READONLY;

        if (!self::isOnlyofficeSupported($resource->getFileName())) {
            $masterNode = $this->nodeMapper->findByUid($resource->getActiveMasterUid());
            $fileSize = null;
            try {
                $meta = $this->storage->getFileMetaForUser($resource->getOwnerUser(), $resource->getLocalPath(), $resource->getLocalFileId());
                $fileSize = (int)$meta['size'];
            } catch (\Throwable) {
                // Local replica might not exist yet while syncing
            }
            return [
                'status' => 'file_sync',
                'onlyoffice_supported' => false,
                'connection_mode' => 'file_sync',
                'file_size' => $fileSize,
                'download_url' => '/index.php/apps/mesh_federation/api/v1/resources/' . $resourceUid . '/download',
                'resource' => $resource->toArray(),
                'master_node' => $masterNode?->toPublicArray(),
                'local_node' => $localNode->toPublicArray(),
            ];
        }

        $activeMasterUid = $resource->getActiveMasterUid();

        // Case 1: Local node is the active master
        if ($activeMasterUid === $localNode->getNodeUid()) {
            $session = $this->buildMasterEditorConfig($resource, $userId, $displayName, $localNode->getNodeUid(), $canWrite);
            $session['ds_browser_url'] = $localNode->getDsPublicUrl();
            $session['local_proxy_path'] = '/mf-ds-proxy/' . $this->topology->sanitizeSlug($localNode->getNodeUid());
            $session['connection_mode'] = 'local';
            return $session;
        }

        // Case 2: Remote node is active master — request session over S2S
        $masterNode = $this->nodeMapper->findByUid($activeMasterUid);
        if ($masterNode !== null) {
            try {
                $remoteSession = $this->s2sClient->requestJson($masterNode, 'POST', '/s2s/v1/resources/' . $resourceUid . '/session', [
                    'viewer_node_uid' => $localNode->getNodeUid(),
                    'viewer_raw_user_id' => $userId,
                    'viewer_groups' => $groupIds,
                    'viewer_user_id' => $localNode->getNodeUid() . ':' . $userId,
                    'viewer_display_name' => $displayName . ' (' . $localNode->getDisplayName() . ')',
                ], 6);

                if ($resource->getState() === Resource::STATE_READONLY) {
                    $resource->setState(Resource::STATE_SYNCED);
                    $resource->setUpdatedAt(time());
                    $this->resourceMapper->update($resource);
                    $remoteSession['resource'] = $resource->toArray();
                }

                $link = $this->linkMapper->findByPeerUid($masterNode->getNodeUid());
                $mode = $link !== null ? $link->getConnectionMode() : Link::MODE_PROXY;

                if ($mode === Link::MODE_PROXY) {
                    $prefix = $link !== null && $link->getProxyPathPrefix() !== ''
                        ? $link->getProxyPathPrefix()
                        : '/mf-ds-proxy/' . $this->topology->sanitizeSlug($masterNode->getNodeUid());
                    $prefix = '/' . trim($prefix, '/');
                    $remoteSession['ds_proxy_path'] = $prefix;
                    $remoteSession['ds_browser_url'] = $prefix;
                    $remoteSession['connection_mode'] = 'proxy';
                } else {
                    $remoteSession['ds_browser_url'] = $masterNode->getDsPublicUrl();
                    $remoteSession['connection_mode'] = 'direct';
                }

                return $remoteSession;
            } catch (\Throwable $e) {
                // Master unreachable -> attempt failover
                $failoverResult = $this->failover->attemptFailover($resource, $userId, false);
                if (!empty($failoverResult['switched'])) {
                    return $this->resolveSessionForUser($resourceUid, $userId, $displayName, $groupIds);
                }

                $fresh = $this->resourceMapper->findByUid($resourceUid) ?? $resource;
                if ($fresh->getState() !== Resource::STATE_READONLY && $fresh->getState() !== Resource::STATE_CONFLICT && $fresh->getState() !== Resource::STATE_AUTONOMOUS) {
                    $fresh->setState(Resource::STATE_READONLY);
                    $fresh->setUpdatedAt(time());
                    $this->resourceMapper->update($fresh);
                }

                if ($this->hasLocalReplica($fresh)) {
                    $roSession = $this->buildReadOnlyFallbackConfig($fresh, $userId, $displayName, $localNode);
                    $roSession['status'] = 'readonly_fallback';
                    $roSession['readonly_reason'] = (string)($failoverResult['reason'] ?? 'master_unreachable');
                    $roSession['error'] = $e->getMessage();
                    $roSession['failover'] = $failoverResult;
                    $roSession['active_master_uid'] = $fresh->getActiveMasterUid();
                    $roSession['active_master_name'] = $masterNode->getDisplayName();
                    $roSession['ds_browser_url'] = $localNode->getDsPublicUrl();
                    $roSession['local_proxy_path'] = '/mf-ds-proxy/' . $this->topology->sanitizeSlug($localNode->getNodeUid());
                    $roSession['connection_mode'] = 'local_readonly';
                    return $roSession;
                }

                return [
                    'status' => 'master_unreachable',
                    'error' => $e->getMessage(),
                    'failover' => $failoverResult,
                    'resource' => $fresh->toArray(),
                ];
            }
        }

        throw new RuntimeException('Active master node metadata missing: ' . $activeMasterUid);
    }

    /**
     * Build authoritative OnlyOffice editor configuration on the Active Master node.
     */
    public function buildMasterEditorConfig(
        Resource $resource,
        string $userId,
        string $displayName,
        string $viewerNodeUid,
        bool $canWrite,
    ): array {
        $localNode = $this->topology->getLocalNode();
        $baseUrl = rtrim($localNode->getBaseUrl(), '/');
        $downloadToken = $this->crypto->createDownloadToken($resource->getResourceUid(), 7200);
        $ext = strtolower(pathinfo($resource->getFileName(), PATHINFO_EXTENSION));

        $config = [
            'documentType' => $this->resolveDocumentType($ext),
            'document' => [
                'fileType' => $ext !== '' ? $ext : 'xlsx',
                'key' => $resource->buildDocumentKey(),
                'title' => $resource->getFileName(),
                'url' => $baseUrl . '/index.php/apps/mesh_federation/onlyoffice/download/' . $resource->getResourceUid() . '?token=' . urlencode($downloadToken),
                'permissions' => [
                    'edit' => $canWrite,
                    'download' => true,
                    'print' => true,
                    'review' => $canWrite,
                    'comment' => true,
                ],
            ],
            'editorConfig' => [
                'mode' => $canWrite ? 'edit' : 'view',
                'lang' => 'en',
                'callbackUrl' => $baseUrl . '/index.php/apps/mesh_federation/onlyoffice/callback/' . $resource->getResourceUid(),
                'user' => [
                    'id' => $viewerNodeUid . ':' . $userId,
                    'name' => $displayName,
                ],
                'customization' => [
                    'forcesave' => true,
                    'autosave' => true,
                    'compactHeader' => false,
                ],
            ],
        ];

        $jwtSecret = $this->crypto->getDsJwtSecret();
        if ($jwtSecret !== '') {
            $config['token'] = $this->crypto->encodeJwt($config, $jwtSecret);
        }

        return [
            'status' => 'ok',
            'resource' => $resource->toArray(),
            'active_master_uid' => $localNode->getNodeUid(),
            'active_master_name' => $localNode->getDisplayName(),
            'document_key' => $config['document']['key'],
            'editor_config' => $config,
        ];
    }

    private function hasLocalReplica(Resource $resource): bool {
        if ($resource->getLocalPath() !== '' && $this->storage->fileExistsForUser($resource->getOwnerUser(), $resource->getLocalPath())) {
            return true;
        }
        try {
            $this->storage->readContent($resource->getOwnerUser(), $resource->getLocalPath(), $resource->getLocalFileId());
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function buildReadOnlyFallbackConfig(
        Resource $resource,
        string $userId,
        string $displayName,
        \OCA\MeshFederation\Db\Node $localNode,
    ): array {
        $baseUrl = rtrim($localNode->getBaseUrl(), '/');
        $downloadToken = $this->crypto->createDownloadToken($resource->getResourceUid(), 7200);
        $ext = strtolower(pathinfo($resource->getFileName(), PATHINFO_EXTENSION));
        $roKey = $resource->buildDocumentKey() . '_ro';

        $config = [
            'documentType' => $this->resolveDocumentType($ext),
            'document' => [
                'fileType' => $ext !== '' ? $ext : 'xlsx',
                'key' => $roKey,
                'title' => $resource->getFileName(),
                'url' => $baseUrl . '/index.php/apps/mesh_federation/onlyoffice/download/' . $resource->getResourceUid() . '?token=' . urlencode($downloadToken),
                'permissions' => [
                    'edit' => false,
                    'download' => true,
                    'print' => true,
                    'review' => false,
                    'comment' => false,
                ],
            ],
            'editorConfig' => [
                'mode' => 'view',
                'lang' => 'en',
                'user' => [
                    'id' => $localNode->getNodeUid() . ':' . $userId,
                    'name' => $displayName . ' (' . $localNode->getDisplayName() . ')',
                ],
                'customization' => [
                    'forcesave' => false,
                    'autosave' => false,
                    'compactHeader' => false,
                ],
            ],
        ];

        $jwtSecret = $this->crypto->getDsJwtSecret();
        if ($jwtSecret !== '') {
            $config['token'] = $this->crypto->encodeJwt($config, $jwtSecret);
        }

        return [
            'status' => 'readonly_fallback',
            'resource' => $resource->toArray(),
            'document_key' => $roKey,
            'editor_config' => $config,
        ];
    }

    /**
     * Handle OnlyOffice DocumentServer callback (status 2 = MustSave, status 6 = ForceSave).
     */
    public function handleCallback(string $resourceUid, array $payload, string $authHeader = ''): array {
        $jwtSecret = $this->crypto->getDsJwtSecret();
        if ($jwtSecret !== '') {
            $decoded = $this->extractVerifiedJwt($payload, $authHeader, $jwtSecret);
            if ($decoded === null) {
                throw new RuntimeException('Invalid OnlyOffice callback JWT.');
            }
            if (isset($decoded['payload']) && is_array($decoded['payload'])) {
                $payload = $decoded['payload'];
            } elseif (isset($decoded['status'])) {
                $payload = $decoded;
            }
        }

        $status = (int)($payload['status'] ?? 0);
        $resource = $this->resourceMapper->findByUid($resourceUid);
        if ($resource === null) {
            return ['error' => 0];
        }

        $localNode = $this->topology->getLocalNode();
        if ($resource->getActiveMasterUid() !== $localNode->getNodeUid()) {
            // Do not accept writes if this node is no longer master
            return ['error' => 1];
        }

        // 1 = editing, 2 = must save, 3 = corrupted, 4 = closed no changes, 6 = forcesave, 7 = forcesave error
        if ($status === 1) {
            if ($resource->getState() !== Resource::STATE_EDITING) {
                $resource->setState(Resource::STATE_EDITING);
                $resource->setUpdatedAt(time());
                $this->resourceMapper->update($resource);
            }
            return ['error' => 0];
        }

        if ($status === 4) {
            $resource->setState(Resource::STATE_SYNCED);
            $resource->setUpdatedAt(time());
            $this->resourceMapper->update($resource);
            return ['error' => 0];
        }

        if (($status === 2 || $status === 6) && !empty($payload['url'])) {
            $downloadUrl = $this->rewriteCallbackDownloadUrl((string)$payload['url'], $localNode);
            $client = $this->httpClient->newClient();
            $resp = $client->get($downloadUrl, [
                'timeout' => 30,
                'verify' => !$this->crypto->isAllowInsecureTls(),
            ]);
            if ($resp->getStatusCode() >= 400) {
                throw new RuntimeException('Failed to fetch saved document from DS: HTTP ' . $resp->getStatusCode());
            }
            $binary = $resp->getBody();
            $hash = hash('sha256', $binary);

            $this->db->beginTransaction();
            try {
                $fresh = $this->resourceMapper->findByUid($resourceUid);
                if ($fresh === null || $fresh->getActiveMasterUid() !== $localNode->getNodeUid()) {
                    $this->db->rollBack();
                    return ['error' => 1];
                }

                if (!hash_equals($fresh->getContentHash(), $hash)) {
                    $written = ReplicationService::runWithWriteEventsSuppressed(
                        fn () => $this->storage->writeOrCreateFile($fresh->getOwnerUser(), $fresh->getLocalPath(), $binary)
                    );
                    $fresh->setLocalFileId($written['file_id']);
                    $fresh->setRevision($fresh->getRevision() + 1);
                    $fresh->setContentHash($hash);
                }

                if ($status === 2) {
                    // Rotate session nonce after final close so next open gets a fresh document.key
                    $fresh->setSessionNonce(bin2hex(random_bytes(8)));
                    $fresh->setState(Resource::STATE_SYNCED);
                } else {
                    $fresh->setState(Resource::STATE_EDITING);
                }

                $fresh->setUpdatedAt(time());
                $this->resourceMapper->update($fresh);

                $this->auditLog->append($resourceUid, $status === 2 ? 'document_saved' : 'document_forcesaved', $localNode->getNodeUid(), 'onlyoffice', [
                    'epoch' => $fresh->getEpoch(),
                    'revision' => $fresh->getRevision(),
                    'hash' => $hash,
                    'forcesavetype' => $payload['forcesavetype'] ?? null,
                ]);
                $this->db->commit();

                $this->replication->enqueueReplicationToPeers($fresh);
                if (function_exists('fastcgi_finish_request')) {
                    // Respond to DocumentServer immediately before pushing large files to peers
                    echo json_encode(['error' => 0]);
                    fastcgi_finish_request();
                    $this->replication->processReplicationQueue(20);
                }
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        }

        return ['error' => 0];
    }

    /**
     * Trigger Command Service forcesave on the active Master DocumentServer (via S2S if remote).
     */
    public function triggerForceSave(string $resourceUid): array {
        $localNode = $this->topology->getLocalNode();
        $resource = $this->resourceMapper->findByUid($resourceUid);
        if ($resource === null) {
            throw new RuntimeException('Resource not found: ' . $resourceUid);
        }

        $targetMaster = $this->nodeMapper->findByUid($resource->getActiveMasterUid());
        if ($targetMaster === null) {
            throw new RuntimeException('Master node missing.');
        }

        if ($targetMaster->getNodeUid() !== $localNode->getNodeUid()) {
            return $this->s2sClient->requestJson(
                $targetMaster,
                'POST',
                '/s2s/v1/resources/' . $resourceUid . '/forcesave',
                ['requested_by' => $localNode->getNodeUid()],
                10
            );
        }

        $dsBase = rtrim($targetMaster->getDsInternalUrl() !== '' ? $targetMaster->getDsInternalUrl() : $targetMaster->getDsPublicUrl(), '/');
        $key = $resource->buildDocumentKey();
        $bodyPayload = [
            'c' => 'forcesave',
            'key' => $key,
            'userdata' => $localNode->getNodeUid(),
        ];

        $jwtSecret = $this->crypto->getDsJwtSecret();
        $headers = ['Content-Type' => 'application/json'];
        if ($jwtSecret !== '') {
            $token = $this->crypto->encodeJwt($bodyPayload, $jwtSecret);
            $bodyPayload['token'] = $token;
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        $client = $this->httpClient->newClient();
        $endpoint = $dsBase . '/command?shardkey=' . urlencode($key);
        $resp = $client->post($endpoint, [
            'headers' => $headers,
            'body' => (string)json_encode($bodyPayload),
            'timeout' => 8,
            'verify' => !$this->crypto->isAllowInsecureTls(),
        ]);

        $decoded = json_decode($resp->getBody(), true);
        return is_array($decoded) ? $decoded : ['http_status' => $resp->getStatusCode()];
    }

    public function resolveUserPermissions(Resource $resource, string $nodeUid, string $userId, array $groupIds): int {
        if ($resource->getOwnerUser() === $userId) {
            return Share::PERM_ALL;
        }
        $shares = $this->shareMapper->findForPrincipal($resource->getResourceUid(), $nodeUid, $userId, $groupIds);
        $mask = 0;
        foreach ($shares as $s) {
            $mask |= $s->getPermissions();
        }
        return $mask;
    }

    /**
     * Rewrite DocumentServer callback file URL (which may contain a browser-facing host or /mf-ds-proxy/<uid> subpath)
     * to the Master node's internal DS URL so the server fetches directly from its local DS.
     */
    private function rewriteCallbackDownloadUrl(string $downloadUrl, \OCA\MeshFederation\Db\Node $localNode): string {
        $dsInternal = rtrim($localNode->getDsInternalUrl() !== '' ? $localNode->getDsInternalUrl() : $localNode->getDsPublicUrl(), '/');
        if ($dsInternal === '') {
            return $downloadUrl;
        }
        $parts = parse_url($downloadUrl);
        if (!is_array($parts) || empty($parts['path'])) {
            return $downloadUrl;
        }
        $path = preg_replace('#^/mf-ds-proxy/[^/]+#', '', $parts['path']) ?? $parts['path'];
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';
        return $dsInternal . '/' . ltrim($path, '/') . $query;
    }

    private function extractVerifiedJwt(array $payload, string $authHeader, string $secret): ?array {
        $token = '';
        if (preg_match('/^Bearer\s+(.+)$/i', trim($authHeader), $m)) {
            $token = trim($m[1]);
        } elseif (!empty($payload['token'])) {
            $token = (string)$payload['token'];
        }
        if ($token === '') {
            return null;
        }
        return $this->crypto->decodeJwt($token, $secret);
    }

    private function resolveDocumentType(string $ext): string {
        return match ($ext) {
            'xls', 'xlsx', 'xlsm', 'xlt', 'xltx', 'ods', 'ots', 'csv' => 'cell',
            'ppt', 'pptx', 'pps', 'ppsx', 'odp', 'otp' => 'slide',
            default => 'word',
        };
    }
}
