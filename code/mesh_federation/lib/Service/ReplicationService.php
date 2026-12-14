<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Service;

use OCA\MeshFederation\Db\AuditLogMapper;
use OCA\MeshFederation\Db\NodeMapper;
use OCA\MeshFederation\Db\Resource;
use OCA\MeshFederation\Db\ResourceMapper;
use OCA\MeshFederation\Db\ResourcePeer;
use OCA\MeshFederation\Db\ResourcePeerMapper;
use OCA\MeshFederation\Db\Share;
use OCA\MeshFederation\Db\ShareMapper;
use OCA\MeshFederation\Db\SyncQueueItem;
use OCA\MeshFederation\Db\SyncQueueMapper;
use OCP\Constants;
use OCP\Files\File;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Share\IManager as ShareManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;
use RuntimeException;

class ReplicationService {
    public const INLINE_TRANSFER_LIMIT_BYTES = 4194304; // 4 MiB; larger files stream directly via pull
    private const PULL_PREFIX = '__PULL__:';

    private static bool $syncingLocalShares = false;
    private static int $suppressWriteDepth = 0;

    public static function isSyncingLocalShares(): bool {
        return self::$syncingLocalShares;
    }

    public static function isSuppressingFileWriteEvents(): bool {
        return self::$suppressWriteDepth > 0;
    }

    /**
     * Execute a write callback without re-triggering NodeWrittenEvent propagation.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function runWithWriteEventsSuppressed(callable $callback): mixed {
        self::$suppressWriteDepth++;
        try {
            return $callback();
        } finally {
            self::$suppressWriteDepth = max(0, self::$suppressWriteDepth - 1);
        }
    }

    public function __construct(
        private IDBConnection $db,
        private TopologyService $topology,
        private StorageService $storage,
        private CryptoService $crypto,
        private S2sClient $s2sClient,
        private NodeMapper $nodeMapper,
        private ResourceMapper $resourceMapper,
        private ResourcePeerMapper $peerMapper,
        private ShareMapper $shareMapper,
        private SyncQueueMapper $syncQueueMapper,
        private AuditLogMapper $auditLog,
        private IGroupManager $groupManager,
        private ShareManager $shareManager,
        private IUserManager $userManager,
        private LoggerInterface $logger,
    ) {}

    /**
     * Publish a local Nextcloud file as a Mesh federated resource.
     */
    public function publishLocalFile(
        string $userId,
        int $fileId,
        string $failoverMode = Resource::FAILOVER_QUORUM,
        int $localPriority = 10,
    ): Resource {
        $existing = $this->resourceMapper->findByLocalFileId($fileId);
        if ($existing !== null) {
            return $existing;
        }

        $localNode = $this->topology->getLocalNode();
        $meta = $this->storage->getFileMetaForUser($userId, '', $fileId);
        $hash = (string)$meta['sha256'];
        $relativePath = (string)$meta['path'];
        $resourceUid = $this->crypto->generateUuidV4();

        $res = new Resource();
        $res->setResourceUid($resourceUid);
        $res->setOwnerUser($userId);
        $res->setLocalFileId((int)$meta['file_id']);
        $res->setLocalPath($relativePath);
        $res->setFileName((string)$meta['name']);
        $res->setMimeType((string)$meta['mime_type']);
        $res->setOriginNodeUid($localNode->getNodeUid());
        $res->setActiveMasterUid($localNode->getNodeUid());
        $res->setEpoch(1);
        $res->setRevision(1);
        $res->setSessionNonce(bin2hex(random_bytes(8)));
        $res->setContentHash($hash);
        $res->setFailoverMode($failoverMode);
        $res->setState(Resource::STATE_SYNCED);
        $res->setUpdatedAt(time());
        $this->resourceMapper->insert($res);

        $rp = new ResourcePeer();
        $rp->setResourceUid($resourceUid);
        $rp->setNodeUid($localNode->getNodeUid());
        $rp->setPriority($localPriority);
        $rp->setSyncedEpoch(1);
        $rp->setSyncedRevision(1);
        $rp->setSyncedHash($hash);
        $rp->setLastSyncAt(time());
        $this->peerMapper->insert($rp);

        $this->auditLog->append($resourceUid, 'resource_published', $localNode->getNodeUid(), $userId, [
            'file_name' => (string)$meta['name'],
            'path' => $relativePath,
            'failover_mode' => $failoverMode,
            'size' => (int)$meta['size'],
        ]);

        return $res;
    }

    /**
     * Share a published resource with a remote peer node and specific principal(s).
     */
    public function shareWithPeer(
        string $resourceUid,
        string $actorUser,
        string $targetNodeUid,
        string $principalType,
        string $principalId,
        int $permissions = Share::PERM_READ | Share::PERM_WRITE,
        int $peerPriority = 100,
    ): array {
        $localNode = $this->topology->getLocalNode();
        $resource = $this->resourceMapper->findByUid($resourceUid);
        if ($resource === null) {
            throw new RuntimeException('Resource not found: ' . $resourceUid);
        }

        $principalType = strtolower(trim($principalType));
        if ($principalType !== 'user' && $principalType !== 'group') {
            throw new RuntimeException('Invalid principal_type: ' . $principalType);
        }

        $targetNode = $this->nodeMapper->findByUid($targetNodeUid);
        if ($targetNode === null) {
            throw new RuntimeException('Target node not found: ' . $targetNodeUid);
        }
        $isLocalTarget = $targetNode->getIsLocal() || $targetNodeUid === $localNode->getNodeUid();
        if ($isLocalTarget) {
            $principalId = $this->resolvePrincipalIdForLocalNode($principalType, $principalId, true);
        } else {
            $principalId = trim($principalId);
        }

        $existingShare = $this->shareMapper->findExact($resourceUid, $targetNodeUid, $principalType, $principalId);
        if ($existingShare === null) {
            $share = new Share();
            $share->setResourceUid($resourceUid);
            $share->setTargetNodeUid($targetNodeUid);
            $share->setPrincipalType($principalType);
            $share->setPrincipalId($principalId);
            $share->setPermissions($permissions);
            $share->setCreatedAt(time());
            $this->shareMapper->insert($share);
        } else {
            $existingShare->setPermissions($permissions);
            $this->shareMapper->update($existingShare);
        }

        if ($this->peerMapper->findOne($resourceUid, $targetNodeUid) === null) {
            $rp = new ResourcePeer();
            $rp->setResourceUid($resourceUid);
            $rp->setNodeUid($targetNodeUid);
            $rp->setPriority($peerPriority);
            $this->peerMapper->insert($rp);
        }

        $participants = array_map(static fn (ResourcePeer $p) => $p->toArray(), $this->peerMapper->findByResource($resourceUid));
        $shares = array_map(static fn (Share $s) => $s->toArray(), $this->shareMapper->findByResource($resourceUid));

        $transferredInline = true;
        if ($isLocalTarget) {
            $this->syncLocalNextcloudShares($resource, $shares, $localNode->getNodeUid());
            $resp = ['local' => true];
        } else {
            $meta = $this->storage->getFileMetaForUser($resource->getOwnerUser(), $resource->getLocalPath(), $resource->getLocalFileId());
            if ((int)$meta['size'] > self::INLINE_TRANSFER_LIMIT_BYTES) {
                $transferredInline = false;
                $invitePayload = [
                    'resource' => $resource->toArray(),
                    'participants' => $participants,
                    'shares' => $shares,
                    'transfer_mode' => 'pull',
                    'pull_from_uid' => $localNode->getNodeUid(),
                    'file_size' => (int)$meta['size'],
                    'content_hash' => (string)$meta['sha256'],
                ];
            } else {
                $content = $this->storage->readContent($resource->getOwnerUser(), $resource->getLocalPath(), $resource->getLocalFileId());
                $invitePayload = [
                    'resource' => $resource->toArray(),
                    'participants' => $participants,
                    'shares' => $shares,
                    'content_b64' => base64_encode($content),
                ];
            }
            $resp = $this->s2sClient->requestJson($targetNode, 'POST', '/s2s/v1/resources/' . $resourceUid . '/invite', $invitePayload, 15);
            if (($resp['status'] ?? '') === 'pull_queued') {
                $transferredInline = false;
            }
        }

        // Propagate updated participants & shares to all other already-linked peers of this resource
        foreach ($this->peerMapper->findByResource($resourceUid) as $otherRp) {
            $otherUid = $otherRp->getNodeUid();
            if ($otherUid === $localNode->getNodeUid() || $otherUid === $targetNodeUid) {
                continue;
            }
            $otherNode = $this->nodeMapper->findByUid($otherUid);
            if ($otherNode === null) {
                continue;
            }
            try {
                $this->s2sClient->requestJson($otherNode, 'POST', '/s2s/v1/resources/' . $resourceUid . '/invite', [
                    'resource' => $resource->toArray(),
                    'participants' => $participants,
                    'shares' => $shares,
                    'metadata_only' => true,
                ], 8);
            } catch (\Throwable) {
                // Non-fatal if peer is temporarily offline
            }
        }

        if ($transferredInline) {
            $rp = $this->peerMapper->findOne($resourceUid, $targetNodeUid);
            if ($rp !== null) {
                $rp->setSyncedEpoch($resource->getEpoch());
                $rp->setSyncedRevision($resource->getRevision());
                $rp->setSyncedHash($resource->getContentHash());
                $rp->setLastSyncAt(time());
                $this->peerMapper->update($rp);
            }
        }

        $this->auditLog->append($resourceUid, 'resource_shared', $localNode->getNodeUid(), $actorUser, [
            'target_node' => $targetNodeUid,
            'principal' => $principalType . ':' . $principalId,
            'permissions' => $permissions,
        ]);

        return $resp;
    }

    /**
     * Receive initial share invite on a target node.
     */
    public function acceptShareInvite(string $senderNodeUid, array $payload): Resource {
        $localNode = $this->topology->getLocalNode();
        $resData = $payload['resource'] ?? [];
        $resourceUid = (string)($resData['resource_uid'] ?? '');
        if ($resourceUid === '') {
            throw new RuntimeException('Missing resource_uid in share invite.');
        }

        $metadataOnly = !empty($payload['metadata_only']);
        $isPullTransfer = ($payload['transfer_mode'] ?? '') === 'pull';
        $contentB64 = (string)($payload['content_b64'] ?? '');
        $content = ($metadataOnly || $isPullTransfer) ? '' : base64_decode($contentB64, true);
        if (!$metadataOnly && !$isPullTransfer && $content === false) {
            throw new RuntimeException('Invalid base64 payload in share invite.');
        }

        $shares = $payload['shares'] ?? [];
        $localAssignee = $this->resolveLocalOwnerForShares($shares, $localNode->getNodeUid());

        $this->db->beginTransaction();
        try {
            $existing = $this->resourceMapper->findByUid($resourceUid);
            if ($existing === null) {
                if ($metadataOnly) {
                    throw new RuntimeException('Cannot accept metadata_only invite for unknown resource: ' . $resourceUid);
                }
                $written = self::runWithWriteEventsSuppressed(
                    fn () => $this->storage->createReplica(
                        $localAssignee,
                        (string)$resData['file_name'],
                        $this->topology->sanitizeSlug((string)($resData['origin_node_uid'] ?? 'origin')),
                        $isPullTransfer ? '' : (string)$content,
                    )
                );
                $res = new Resource();
                $res->setResourceUid($resourceUid);
                $res->setOwnerUser($localAssignee);
                $res->setLocalFileId($written['file_id']);
                $res->setLocalPath($written['path']);
                $res->setFileName((string)$resData['file_name']);
                $res->setMimeType((string)($resData['mime_type'] ?? $written['mime_type']));
                $res->setOriginNodeUid((string)$resData['origin_node_uid']);
                $res->setActiveMasterUid((string)$resData['active_master_uid']);
                $res->setEpoch((int)$resData['epoch']);
                $res->setRevision((int)$resData['revision']);
                $res->setSessionNonce((string)($resData['session_nonce'] ?? ''));
                $res->setContentHash($isPullTransfer ? (string)($payload['content_hash'] ?? ($resData['content_hash'] ?? '')) : $written['sha256']);
                $res->setFailoverMode((string)($resData['failover_mode'] ?? Resource::FAILOVER_QUORUM));
                $res->setState($isPullTransfer ? Resource::STATE_SYNCING : Resource::STATE_SYNCED);
                $res->setUpdatedAt(time());
                $this->resourceMapper->insert($res);

                if ($isPullTransfer) {
                    $pullFromUid = (string)($payload['pull_from_uid'] ?? $senderNodeUid);
                    $this->upsertPullQueueItem(
                        $resourceUid,
                        $localNode->getNodeUid(),
                        $pullFromUid,
                        (int)$resData['epoch'],
                        (int)$resData['revision'],
                        (string)$res->getContentHash(),
                        (string)$resData['active_master_uid'],
                        (string)($resData['session_nonce'] ?? ''),
                    );
                }
            } else {
                $res = $existing;
            }

            foreach (($payload['participants'] ?? []) as $p) {
                $pNodeUid = (string)($p['node_uid'] ?? '');
                if ($pNodeUid === '') {
                    continue;
                }
                if ($this->peerMapper->findOne($resourceUid, $pNodeUid) === null) {
                    $rp = new ResourcePeer();
                    $rp->setResourceUid($resourceUid);
                    $rp->setNodeUid($pNodeUid);
                    $rp->setPriority((int)($p['priority'] ?? 100));
                    $rp->setSyncedEpoch((int)($p['synced_epoch'] ?? 0));
                    $rp->setSyncedRevision((int)($p['synced_revision'] ?? 0));
                    $rp->setSyncedHash((string)($p['synced_hash'] ?? ''));
                    $rp->setLastSyncAt((int)($p['last_sync_at'] ?? 0));
                    $this->peerMapper->insert($rp);
                }
            }

            foreach ($shares as $s) {
                $tNode = (string)($s['target_node_uid'] ?? '');
                $pType = strtolower(trim((string)($s['principal_type'] ?? 'user')));
                $pId = trim((string)($s['principal_id'] ?? ''));
                if ($tNode === '' || $pId === '') {
                    continue;
                }
                if ($tNode === $localNode->getNodeUid()) {
                    $pId = $this->resolvePrincipalIdForLocalNode($pType, $pId, false);
                }
                $existingShare = $this->shareMapper->findExact($resourceUid, $tNode, $pType, $pId);
                $perms = (int)($s['permissions'] ?? (Share::PERM_READ | Share::PERM_WRITE));
                if ($existingShare === null) {
                    $sh = new Share();
                    $sh->setResourceUid($resourceUid);
                    $sh->setTargetNodeUid($tNode);
                    $sh->setPrincipalType($pType);
                    $sh->setPrincipalId($pId);
                    $sh->setPermissions($perms);
                    $sh->setCreatedAt(time());
                    $this->shareMapper->insert($sh);
                } elseif ($existingShare->getPermissions() !== $perms) {
                    $existingShare->setPermissions($perms);
                    $this->shareMapper->update($existingShare);
                }
            }

            $this->auditLog->append($resourceUid, 'invite_accepted', $senderNodeUid, $localAssignee, [
                'epoch' => $res->getEpoch(),
                'revision' => $res->getRevision(),
            ]);

            $this->db->commit();
            $localShares = array_map(static fn (Share $s): array => $s->toArray(), $this->shareMapper->findByResource($resourceUid));
            $this->syncLocalNextcloudShares($res, $localShares, $localNode->getNodeUid());
            return $res;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Enqueue replication to all peer participants after a save on the active master.
     */
    public function enqueueReplicationToPeers(Resource $resource): void {
        $localNode = $this->topology->getLocalNode();
        $peers = $this->peerMapper->findByResource($resource->getResourceUid());

        foreach ($peers as $rp) {
            if ($rp->getNodeUid() === $localNode->getNodeUid()) {
                $rp->setSyncedEpoch($resource->getEpoch());
                $rp->setSyncedRevision($resource->getRevision());
                $rp->setSyncedHash($resource->getContentHash());
                $rp->setLastSyncAt(time());
                $this->peerMapper->update($rp);
                continue;
            }

            $item = $this->syncQueueMapper->findByTarget($resource->getResourceUid(), $rp->getNodeUid());
            if ($item === null) {
                $item = new SyncQueueItem();
                $item->setResourceUid($resource->getResourceUid());
                $item->setTargetNodeUid($rp->getNodeUid());
                $item->setEpoch($resource->getEpoch());
                $item->setRevision($resource->getRevision());
                $item->setAttempts(0);
                $item->setNextRetryAt(time());
                $item->setLastError('');
                $this->syncQueueMapper->insert($item);
            } else {
                $item->setEpoch($resource->getEpoch());
                $item->setRevision($resource->getRevision());
                $item->setAttempts(0);
                $item->setNextRetryAt(time());
                $item->setLastError('');
                $this->syncQueueMapper->update($item);
            }
        }
    }

    /**
     * Dispatch pending replication items immediately (used after saves and by SyncQueueJob).
     */
    public function processReplicationQueue(int $limit = 50): array {
        $now = time();
        $due = $this->syncQueueMapper->findDue($now, $limit);
        $stats = ['sent' => 0, 'failed' => 0];

        foreach ($due as $item) {
            try {
                $resource = $this->resourceMapper->findByUid($item->getResourceUid());
                if ($resource === null) {
                    $this->syncQueueMapper->delete($item);
                    continue;
                }

                $lastErr = (string)$item->getLastError();
                if (str_starts_with($lastErr, self::PULL_PREFIX)) {
                    $pullMeta = json_decode(substr($lastErr, strlen(self::PULL_PREFIX)), true);
                    if (!is_array($pullMeta) || empty($pullMeta['from'])) {
                        $this->syncQueueMapper->delete($item);
                        continue;
                    }
                    $this->executeQueuedPullItem($item, $resource, $pullMeta);
                    $stats['sent']++;
                    continue;
                }

                $targetNode = $this->nodeMapper->findByUid($item->getTargetNodeUid());
                if ($targetNode === null) {
                    $this->syncQueueMapper->delete($item);
                    continue;
                }

                $meta = $this->storage->getFileMetaForUser($resource->getOwnerUser(), $resource->getLocalPath(), $resource->getLocalFileId());
                $usePull = !empty($meta) && (int)($meta['size'] ?? 0) > self::INLINE_TRANSFER_LIMIT_BYTES;
                if ($usePull) {
                    $localNode = $this->topology->getLocalNode();
                    $reqPayload = [
                        'active_master_uid' => $resource->getActiveMasterUid(),
                        'epoch' => $resource->getEpoch(),
                        'revision' => $resource->getRevision(),
                        'session_nonce' => $resource->getSessionNonce(),
                        'content_hash' => (string)$meta['sha256'],
                        'file_size' => (int)$meta['size'],
                        'transfer_mode' => 'pull',
                        'pull_from_uid' => $localNode->getNodeUid(),
                    ];
                } else {
                    $content = $this->storage->readContent($resource->getOwnerUser(), $resource->getLocalPath(), $resource->getLocalFileId());
                    $reqPayload = [
                        'active_master_uid' => $resource->getActiveMasterUid(),
                        'epoch' => $resource->getEpoch(),
                        'revision' => $resource->getRevision(),
                        'session_nonce' => $resource->getSessionNonce(),
                        'content_hash' => $resource->getContentHash(),
                        'content_b64' => base64_encode($content),
                    ];
                }

                $reply = $this->s2sClient->requestJson($targetNode, 'POST', '/s2s/v1/resources/' . $resource->getResourceUid() . '/replicate', $reqPayload, 15);

                $status = $reply['status'] ?? null;
                if (in_array($status, ['rejected_stale', 'conflict_saved', 'conflict_with_autonomous'], true)) {
                    // This version was refused. Replaying a conflict can create another conflict copy.
                    $this->auditLog->append($resource->getResourceUid(), 'replication_refused', $targetNode->getNodeUid(), 'system', [
                        'status' => $status, 'epoch' => $resource->getEpoch(), 'revision' => $resource->getRevision(),
                    ]);
                    $this->syncQueueMapper->delete($item);
                    $stats['failed']++;
                    continue;
                }
                if ($status === 'pull_queued') {
                    // Peer queued an asynchronous streaming pull and will acknowledge via /replicate-ack once verified.
                    $this->syncQueueMapper->delete($item);
                    $stats['sent']++;
                    continue;
                }
                if (!in_array($status, ['applied', 'already_up_to_date'], true)) {
                    throw new RuntimeException('Peer did not acknowledge replication.');
                }

                $rp = $this->peerMapper->findOne($resource->getResourceUid(), $targetNode->getNodeUid());
                if ($rp !== null) {
                    $rp->setSyncedEpoch($resource->getEpoch());
                    $rp->setSyncedRevision($resource->getRevision());
                    $rp->setSyncedHash($resource->getContentHash());
                    $rp->setLastSyncAt(time());
                    $this->peerMapper->update($rp);
                }

                $this->syncQueueMapper->delete($item);
                $stats['sent']++;
            } catch (\Throwable $e) {
                $attempts = $item->getAttempts() + 1;
                $delay = min(600, (int)(5 * (2 ** min($attempts, 7))));
                $item->setAttempts($attempts);
                $item->setNextRetryAt(time() + $delay);
                $item->setLastError($e->getMessage());
                $this->syncQueueMapper->update($item);
                $stats['failed']++;
            }
        }

        return $stats;
    }

    /**
     * Apply incoming replication from the active master with strict (epoch, revision) rollback protection.
     */
    public function applyIncomingReplication(string $senderNodeUid, string $resourceUid, array $payload): array {
        $incomingEpoch = (int)($payload['epoch'] ?? 0);
        $incomingRev = (int)($payload['revision'] ?? 0);
        $incomingHash = (string)($payload['content_hash'] ?? '');
        $incomingMaster = (string)($payload['active_master_uid'] ?? $senderNodeUid);
        $isPullTransfer = ($payload['transfer_mode'] ?? '') === 'pull';

        if ($isPullTransfer) {
            $localNode = $this->topology->getLocalNode();
            $this->db->beginTransaction();
            try {
                $resource = $this->resourceMapper->findByUid($resourceUid);
                if ($resource === null) {
                    throw new RuntimeException('Unknown resource for replication: ' . $resourceUid);
                }
                $localEpoch = $resource->getEpoch();
                $localRev = $resource->getRevision();
                if ($incomingEpoch < $localEpoch || ($incomingEpoch === $localEpoch && $incomingRev < $localRev)) {
                    $this->auditLog->append($resourceUid, 'replication_rejected_stale', $senderNodeUid, 'system', [
                        'incoming' => [$incomingEpoch, $incomingRev],
                        'local' => [$localEpoch, $localRev],
                    ]);
                    $this->db->commit();
                    return ['status' => 'rejected_stale', 'epoch' => $localEpoch, 'revision' => $localRev];
                }
                if (
                    $incomingEpoch === $localEpoch
                    && $incomingRev === $localRev
                    && $resource->getState() !== Resource::STATE_SYNCING
                    && $incomingHash !== ''
                    && hash_equals($resource->getContentHash(), $incomingHash)
                ) {
                    $this->db->commit();
                    return ['status' => 'already_up_to_date', 'epoch' => $localEpoch, 'revision' => $localRev];
                }

                $pullFromUid = (string)($payload['pull_from_uid'] ?? $senderNodeUid);
                $this->upsertPullQueueItem(
                    $resourceUid,
                    $localNode->getNodeUid(),
                    $pullFromUid,
                    $incomingEpoch,
                    $incomingRev,
                    $incomingHash,
                    $incomingMaster,
                    (string)($payload['session_nonce'] ?? ''),
                );
                if ($resource->getState() === Resource::STATE_SYNCED || $resource->getState() === Resource::STATE_READONLY) {
                    $resource->setState(Resource::STATE_SYNCING);
                    $resource->setUpdatedAt(time());
                    $this->resourceMapper->update($resource);
                }
                $this->db->commit();
                return ['status' => 'pull_queued', 'epoch' => $incomingEpoch, 'revision' => $incomingRev];
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        }

        $contentB64 = (string)($payload['content_b64'] ?? '');
        $content = base64_decode($contentB64, true);
        if ($content === false) {
            throw new RuntimeException('Invalid base64 content in replication payload.');
        }

        $actualHash = hash('sha256', $content);
        if ($incomingHash !== '' && !hash_equals($incomingHash, $actualHash)) {
            throw new RuntimeException('Content SHA-256 mismatch in replication payload.');
        }

        $this->db->beginTransaction();
        try {
            $resource = $this->resourceMapper->findByUid($resourceUid);
            if ($resource === null) {
                throw new RuntimeException('Unknown resource for replication: ' . $resourceUid);
            }

            $result = $this->commitReplicatedVersion(
                $resource,
                $senderNodeUid,
                $incomingMaster,
                $incomingEpoch,
                $incomingRev,
                (string)($payload['session_nonce'] ?? ''),
                $actualHash,
                fn () => $this->storage->writeOrCreateFile($resource->getOwnerUser(), $resource->getLocalPath(), $content),
                fn () => $this->storage->createConflictCopy($resource->getOwnerUser(), $resource->getLocalPath(), $senderNodeUid, $content),
            );
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Record a peer's acknowledgement after an asynchronous streaming pull completes.
     */
    public function recordPeerPullAck(string $peerNodeUid, string $resourceUid, array $payload): array {
        $ackEpoch = (int)($payload['epoch'] ?? 0);
        $ackRev = (int)($payload['revision'] ?? 0);
        $ackHash = (string)($payload['content_hash'] ?? '');
        $status = (string)($payload['status'] ?? 'applied');

        $resource = $this->resourceMapper->findByUid($resourceUid);
        if ($resource === null) {
            return ['ok' => false, 'error' => 'Resource not found'];
        }

        if (in_array($status, ['rejected_stale', 'conflict_saved', 'conflict_with_autonomous'], true)) {
            $this->auditLog->append($resourceUid, 'replication_refused', $peerNodeUid, 'system', [
                'status' => $status,
                'epoch' => $ackEpoch,
                'revision' => $ackRev,
            ]);
            return ['ok' => true, 'status' => $status];
        }

        $rp = $this->peerMapper->findOne($resourceUid, $peerNodeUid);
        if ($rp !== null) {
            if ($ackEpoch > $rp->getSyncedEpoch() || ($ackEpoch === $rp->getSyncedEpoch() && $ackRev >= $rp->getSyncedRevision())) {
                $rp->setSyncedEpoch($ackEpoch);
                $rp->setSyncedRevision($ackRev);
                if ($ackHash !== '') {
                    $rp->setSyncedHash($ackHash);
                }
                $rp->setLastSyncAt(time());
                $this->peerMapper->update($rp);
            }
        }
        return ['ok' => true, 'status' => 'ack_recorded'];
    }

    /**
     * Propagate direct file updates (e.g. overwritten archives, PDFs, images in Nextcloud Files) to peers.
     */
    public function handleLocalFileUpdated(Resource $resource, File $file): bool {
        if (self::isSuppressingFileWriteEvents()) {
            return false;
        }
        $localNode = $this->topology->getLocalNode();
        if ($resource->getActiveMasterUid() !== $localNode->getNodeUid()) {
            return false;
        }
        if ($resource->getState() === Resource::STATE_EDITING) {
            return false;
        }

        $newHash = (string)$file->hash('sha256');
        if ($newHash === '' || hash_equals($resource->getContentHash(), $newHash)) {
            return false;
        }

        $resourceUid = $resource->getResourceUid();
        $resource->setLocalFileId((int)$file->getId());
        $resource->setLocalPath($this->storage->getRelativePathForUser($resource->getOwnerUser(), $file));
        $resource->setFileName($file->getName());
        $resource->setMimeType($file->getMimeType());
        $resource->setRevision($resource->getRevision() + 1);
        $resource->setContentHash($newHash);
        $resource->setState(Resource::STATE_SYNCED);
        $resource->setUpdatedAt(time());
        $this->resourceMapper->update($resource);

        $this->auditLog->append($resourceUid, 'local_file_updated', $localNode->getNodeUid(), $resource->getOwnerUser(), [
            'epoch' => $resource->getEpoch(),
            'revision' => $resource->getRevision(),
            'hash' => $newHash,
            'size' => (int)$file->getSize(),
        ]);

        $this->enqueueReplicationToPeers($resource);
        $replication = $this;
        register_shutdown_function(static function () use ($replication): void {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            @ignore_user_abort(true);
            @set_time_limit(0);
            try {
                $replication->processReplicationQueue(10);
            } catch (\Throwable) {
                // Retry continues via SyncQueueJob
            }
        });

        return true;
    }

    private function upsertPullQueueItem(
        string $resourceUid,
        string $localNodeUid,
        string $fromNodeUid,
        int $epoch,
        int $revision,
        string $hash,
        string $masterUid,
        string $sessionNonce,
    ): void {
        $meta = self::PULL_PREFIX . json_encode([
            'from' => $fromNodeUid,
            'epoch' => $epoch,
            'revision' => $revision,
            'hash' => $hash,
            'master' => $masterUid,
            'nonce' => $sessionNonce,
        ], JSON_UNESCAPED_SLASHES);

        $existing = $this->syncQueueMapper->findByTarget($resourceUid, $localNodeUid);
        if ($existing === null) {
            $item = new SyncQueueItem();
            $item->setResourceUid($resourceUid);
            $item->setTargetNodeUid($localNodeUid);
            $item->setEpoch($epoch);
            $item->setRevision($revision);
            $item->setAttempts(0);
            $item->setNextRetryAt(time());
            $item->setLastError($meta);
            $this->syncQueueMapper->insert($item);
        } else {
            $existing->setEpoch($epoch);
            $existing->setRevision($revision);
            $existing->setAttempts(0);
            $existing->setNextRetryAt(time());
            $existing->setLastError($meta);
            $this->syncQueueMapper->update($existing);
        }
    }

    private function executeQueuedPullItem(SyncQueueItem $item, Resource $resource, array $pullMeta): void {
        @set_time_limit(0);
        $sourceNode = $this->nodeMapper->findByUid((string)$pullMeta['from']);
        if ($sourceNode === null) {
            $this->syncQueueMapper->delete($item);
            return;
        }

        $resourceUid = $resource->getResourceUid();
        $expectedHash = (string)($pullMeta['hash'] ?? '');
        $incomingEpoch = (int)($pullMeta['epoch'] ?? $resource->getEpoch());
        $incomingRev = (int)($pullMeta['revision'] ?? $resource->getRevision());
        $incomingMaster = (string)($pullMeta['master'] ?? $sourceNode->getNodeUid());
        $sessionNonce = (string)($pullMeta['nonce'] ?? '');

        $tmpPath = $this->s2sClient->downloadToTempFile($sourceNode, '/s2s/v1/resources/' . $resourceUid . '/pull', 3600);
        try {
            $actualHash = hash_file('sha256', $tmpPath);
            if ($actualHash === false) {
                throw new RuntimeException('Failed to compute SHA-256 of pulled file.');
            }
            if ($expectedHash !== '' && !hash_equals($expectedHash, $actualHash)) {
                throw new RuntimeException('Pulled file SHA-256 mismatch for ' . $resourceUid);
            }

            $this->db->beginTransaction();
            try {
                $fresh = $this->resourceMapper->findByUid($resourceUid);
                if ($fresh === null) {
                    $this->syncQueueMapper->delete($item);
                    $this->db->commit();
                    return;
                }

                $result = $this->commitReplicatedVersion(
                    $fresh,
                    $sourceNode->getNodeUid(),
                    $incomingMaster,
                    $incomingEpoch,
                    $incomingRev,
                    $sessionNonce,
                    $actualHash,
                    fn () => $this->storage->writeFromLocalPath($fresh->getOwnerUser(), $fresh->getLocalPath(), $tmpPath),
                    fn () => $this->storage->createConflictCopyFromLocalPath($fresh->getOwnerUser(), $fresh->getLocalPath(), $sourceNode->getNodeUid(), $tmpPath),
                );
                $this->syncQueueMapper->delete($item);
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }

            try {
                $this->s2sClient->requestJson($sourceNode, 'POST', '/s2s/v1/resources/' . $resourceUid . '/replicate-ack', [
                    'status' => $result['status'] ?? 'applied',
                    'epoch' => $incomingEpoch,
                    'revision' => $incomingRev,
                    'content_hash' => $actualHash,
                ], 8);
            } catch (\Throwable) {
                // ACK failure is non-fatal; data is already committed locally
            }
        } finally {
            @unlink($tmpPath);
        }
    }

    /**
     * Shared version-check & storage commit helper for both inline and streamed replication.
     * Must be invoked inside an active DB transaction.
     */
    private function commitReplicatedVersion(
        Resource $resource,
        string $senderNodeUid,
        string $incomingMaster,
        int $incomingEpoch,
        int $incomingRev,
        string $sessionNonce,
        string $actualHash,
        callable $writeFn,
        callable $conflictFn,
    ): array {
        $resourceUid = $resource->getResourceUid();
        $localEpoch = $resource->getEpoch();
        $localRev = $resource->getRevision();
        $isInitialPlaceholder = $resource->getState() === Resource::STATE_SYNCING && $incomingEpoch === $localEpoch && $incomingRev === $localRev;

        // Reject stale epochs or older revisions (prevents version rollback)
        if ($incomingEpoch < $localEpoch || ($incomingEpoch === $localEpoch && $incomingRev < $localRev)) {
            $this->auditLog->append($resourceUid, 'replication_rejected_stale', $senderNodeUid, 'system', [
                'incoming' => [$incomingEpoch, $incomingRev],
                'local' => [$localEpoch, $localRev],
            ]);
            return ['status' => 'rejected_stale', 'epoch' => $localEpoch, 'revision' => $localRev];
        }

        // Detect split-brain divergence at the exact same (epoch, revision) with different content
        if (!$isInitialPlaceholder && $incomingEpoch === $localEpoch && $incomingRev === $localRev) {
            if (hash_equals($resource->getContentHash(), $actualHash)) {
                return ['status' => 'already_up_to_date', 'epoch' => $localEpoch, 'revision' => $localRev];
            }

            $conflictPath = self::runWithWriteEventsSuppressed($conflictFn);
            $resource->setState(Resource::STATE_CONFLICT);
            $resource->setUpdatedAt(time());
            $this->resourceMapper->update($resource);

            $this->auditLog->append($resourceUid, 'split_brain_conflict_detected', $senderNodeUid, 'system', [
                'epoch' => $localEpoch,
                'revision' => $localRev,
                'conflict_copy' => $conflictPath,
            ]);
            return ['status' => 'conflict_saved', 'conflict_path' => $conflictPath];
        }

        // If this node was in autonomous mode, do not overwrite local edits silently
        if ($resource->getState() === Resource::STATE_AUTONOMOUS) {
            $conflictPath = self::runWithWriteEventsSuppressed($conflictFn);
            $resource->setState(Resource::STATE_CONFLICT);
            $resource->setUpdatedAt(time());
            $this->resourceMapper->update($resource);
            return ['status' => 'conflict_with_autonomous', 'conflict_path' => $conflictPath];
        }

        // Apply payload atomically
        $written = self::runWithWriteEventsSuppressed($writeFn);
        $resource->setLocalFileId((int)$written['file_id']);
        $resource->setActiveMasterUid($incomingMaster);
        $resource->setEpoch($incomingEpoch);
        $resource->setRevision($incomingRev);
        $resource->setSessionNonce($sessionNonce);
        $resource->setContentHash($actualHash);
        $resource->setState(Resource::STATE_SYNCED);
        $resource->setUpdatedAt(time());
        $this->resourceMapper->update($resource);

        $localNode = $this->topology->getLocalNode();
        $rp = $this->peerMapper->findOne($resourceUid, $localNode->getNodeUid());
        if ($rp !== null) {
            $rp->setSyncedEpoch($incomingEpoch);
            $rp->setSyncedRevision($incomingRev);
            $rp->setSyncedHash($actualHash);
            $rp->setLastSyncAt(time());
            $this->peerMapper->update($rp);
        }

        $this->auditLog->append($resourceUid, 'replication_applied', $senderNodeUid, 'system', [
            'epoch' => $incomingEpoch,
            'revision' => $incomingRev,
            'hash' => $actualHash,
        ]);

        return ['status' => 'applied', 'epoch' => $incomingEpoch, 'revision' => $incomingRev];
    }

    private function resolveLocalOwnerForShares(array $shares, string $localNodeUid): string {
        return $this->resolveFallbackLocalUser($shares, $localNodeUid, null);
    }

    private function resolveFallbackLocalUser(array $shares, string $localNodeUid, ?string $excludeUser): string {
        foreach ($shares as $s) {
            if (($s['target_node_uid'] ?? '') === $localNodeUid && ($s['principal_type'] ?? '') === 'user') {
                $resolved = $this->topology->resolveUser((string)($s['principal_id'] ?? ''));
                if ($resolved !== null && $resolved->getUID() !== $excludeUser) {
                    return $resolved->getUID();
                }
            }
        }
        if ($excludeUser !== 'admin' && $this->userManager->userExists('admin')) {
            return 'admin';
        }
        $adminGroup = $this->topology->resolveGroup('admin');
        if ($adminGroup !== null) {
            foreach ($adminGroup->getUsers() as $member) {
                if ($member->getUID() !== $excludeUser) {
                    return $member->getUID();
                }
            }
        }
        foreach ($shares as $s) {
            if (($s['target_node_uid'] ?? '') === $localNodeUid && ($s['principal_type'] ?? '') === 'group') {
                $group = $this->topology->resolveGroup((string)($s['principal_id'] ?? ''));
                if ($group !== null) {
                    foreach ($group->getUsers() as $member) {
                        if ($member->getUID() !== $excludeUser) {
                            return $member->getUID();
                        }
                    }
                }
            }
        }
        foreach ($this->userManager->search('', 5) as $candidate) {
            if ($candidate->getUID() !== $excludeUser) {
                return $candidate->getUID();
            }
        }
        return 'admin';
    }

    private function resolvePrincipalIdForLocalNode(string $principalType, string $principalId, bool $strict): string {
        $trimmed = trim($principalId);
        if ($principalType === 'group') {
            $group = $this->topology->resolveGroup($trimmed);
            if ($group !== null) {
                return $group->getGID();
            }
            if ($strict) {
                throw new RuntimeException('Local group not found: ' . $trimmed);
            }
            return $trimmed;
        }
        if ($principalType === 'user') {
            $user = $this->topology->resolveUser($trimmed);
            if ($user !== null) {
                return $user->getUID();
            }
            if ($strict) {
                throw new RuntimeException('Local user not found: ' . $trimmed);
            }
            return $trimmed;
        }
        return $trimmed;
    }

    /**
     * @return string[]
     */
    private function resolvePrincipalUserIds(string $principalType, string $principalId): array {
        if ($principalType === 'user') {
            $user = $this->topology->resolveUser($principalId);
            return [$user !== null ? $user->getUID() : $principalId];
        }
        if ($principalType === 'group') {
            $group = $this->topology->resolveGroup($principalId);
            if ($group === null) {
                return [];
            }
            $uids = [];
            foreach ($group->getUsers() as $member) {
                $uids[] = $member->getUID();
            }
            return array_values(array_unique($uids));
        }
        return [];
    }

    private function resolveLocalFileNode(Resource $res): ?File {
        $owner = $res->getOwnerUser();
        try {
            return $this->storage->getFileByIdForUser($owner, $res->getLocalFileId());
        } catch (\Throwable) {
            try {
                return $this->storage->getFileByPathForUser($owner, $res->getLocalPath());
            } catch (\Throwable) {
                return null;
            }
        }
    }

    /**
     * Remove a share by ID and propagate removal to all participants.
     */
    public function unshareById(string $resourceUid, int $shareId, string $actorUser): array {
        $share = $this->shareMapper->findById($shareId);
        if ($share === null || $share->getResourceUid() !== $resourceUid) {
            throw new RuntimeException('Share not found: ' . $shareId);
        }
        return $this->unshareResource(
            $resourceUid,
            $actorUser,
            $share->getTargetNodeUid(),
            $share->getPrincipalType(),
            $share->getPrincipalId(),
            true
        );
    }

    /**
     * Remove a share for (target_node_uid, principal_type, principal_id) and optionally propagate via S2S.
     */
    public function unshareResource(
        string $resourceUid,
        string $actorUser,
        string $targetNodeUid,
        string $principalType,
        string $principalId,
        bool $propagate = true,
    ): array {
        $localNode = $this->topology->getLocalNode();
        $resource = $this->resourceMapper->findByUid($resourceUid);
        if ($resource === null) {
            throw new RuntimeException('Resource not found: ' . $resourceUid);
        }

        $existing = $this->shareMapper->findExact($resourceUid, $targetNodeUid, $principalType, $principalId);
        if ($existing === null && $targetNodeUid === $localNode->getNodeUid()) {
            $canonicalId = $this->resolvePrincipalIdForLocalNode($principalType, $principalId, false);
            if ($canonicalId !== $principalId) {
                $existing = $this->shareMapper->findExact($resourceUid, $targetNodeUid, $principalType, $canonicalId);
                if ($existing !== null) {
                    $principalId = $canonicalId;
                }
            }
        }
        if ($existing !== null) {
            $this->shareMapper->delete($existing);
        }

        if ($targetNodeUid === $localNode->getNodeUid()) {
            $this->removeLocalNextcloudShares($resource, $principalType, $principalId);
            $this->cleanupRecipientReplicaAfterUnshare($resource, $localNode->getNodeUid(), $principalType, $principalId);
            $fresh = $this->resourceMapper->findByUid($resourceUid);
            if ($fresh !== null) {
                $remainingShares = array_map(
                    static fn (Share $s): array => $s->toArray(),
                    $this->shareMapper->findByResource($resourceUid)
                );
                $this->syncLocalNextcloudShares($fresh, $remainingShares, $localNode->getNodeUid());
            }
        }

        if ($propagate) {
            foreach ($this->peerMapper->findByResource($resourceUid) as $rp) {
                $peerUid = $rp->getNodeUid();
                if ($peerUid === $localNode->getNodeUid()) {
                    continue;
                }
                $peerNode = $this->nodeMapper->findByUid($peerUid);
                if ($peerNode === null) {
                    continue;
                }
                try {
                    $this->s2sClient->requestJson($peerNode, 'POST', '/s2s/v1/resources/' . $resourceUid . '/unshare', [
                        'target_node_uid' => $targetNodeUid,
                        'principal_type' => $principalType,
                        'principal_id' => $principalId,
                        'actor_user' => $actorUser,
                    ], 8);
                } catch (\Throwable) {
                    // Best-effort if peer is temporarily offline
                }
            }
        }

        $this->auditLog->append($resourceUid, 'resource_unshared', $localNode->getNodeUid(), $actorUser, [
            'target_node' => $targetNodeUid,
            'principal' => $principalType . ':' . $principalId,
        ]);

        return ['unshared' => true, 'target_node_uid' => $targetNodeUid, 'principal_id' => $principalId];
    }

    /**
     * Unpublish/delete a federated resource from Mesh Federation across all participating nodes.
     * On recipient nodes, removes the replicated file in /Federation/; on origin, keeps the user's source file intact.
     */
    public function deleteResource(string $resourceUid, string $actorUser, bool $propagate = true): array {
        $localNode = $this->topology->getLocalNode();
        $resource = $this->resourceMapper->findByUid($resourceUid);
        if ($resource === null) {
            return ['deleted' => true, 'already_missing' => true];
        }

        $peers = $this->peerMapper->findByResource($resourceUid);
        if ($propagate) {
            foreach ($peers as $rp) {
                $peerUid = $rp->getNodeUid();
                if ($peerUid === $localNode->getNodeUid()) {
                    continue;
                }
                $peerNode = $this->nodeMapper->findByUid($peerUid);
                if ($peerNode === null) {
                    continue;
                }
                try {
                    $this->s2sClient->requestJson($peerNode, 'POST', '/s2s/v1/resources/' . $resourceUid . '/delete', [
                        'actor_user' => $actorUser,
                    ], 8);
                } catch (\Throwable) {
                    // Best-effort if peer is temporarily offline
                }
            }
        }

        // Remove all local Nextcloud child shares
        self::$syncingLocalShares = true;
        try {
            $owner = $resource->getOwnerUser();
            $fileNode = $this->resolveLocalFileNode($resource);
            if ($fileNode !== null) {
                $existingShares = $this->shareManager->getSharesBy($owner, IShare::TYPE_USER, $fileNode, false, -1);
                foreach ($existingShares as $es) {
                    $this->shareManager->deleteShare($es);
                }
            }
        } catch (\Throwable) {
            // Best-effort
        } finally {
            self::$syncingLocalShares = false;
        }

        // On recipient nodes, also remove the replicated file from /Federation/
        if ($resource->getOriginNodeUid() !== $localNode->getNodeUid()) {
            $this->storage->deleteFileForUser($resource->getOwnerUser(), $resource->getLocalPath(), $resource->getLocalFileId());
        }

        foreach ($this->shareMapper->findByResource($resourceUid) as $sh) {
            $this->shareMapper->delete($sh);
        }
        foreach ($peers as $rp) {
            $this->peerMapper->delete($rp);
        }
        foreach ($this->peerMapper->findByResource($resourceUid) as $rp) {
            $this->peerMapper->delete($rp);
        }
        $sq = $this->syncQueueMapper->findByTarget($resourceUid, $localNode->getNodeUid());
        if ($sq !== null) {
            $this->syncQueueMapper->delete($sq);
        }
        foreach ($peers as $rp) {
            $sqPeer = $this->syncQueueMapper->findByTarget($resourceUid, $rp->getNodeUid());
            if ($sqPeer !== null) {
                $this->syncQueueMapper->delete($sqPeer);
            }
        }

        $this->resourceMapper->delete($resource);
        $this->auditLog->append($resourceUid, 'resource_deleted', $localNode->getNodeUid(), $actorUser, [
            'file_name' => $resource->getFileName(),
        ]);

        return ['deleted' => true, 'resource_uid' => $resourceUid];
    }

    /**
     * Refresh local Nextcloud /Federation shares for all federated resources (e.g. after group membership changes).
     */
    public function syncLocalSharesForAllResources(): void {
        try {
            $localNode = $this->topology->getLocalNode();
        } catch (\Throwable) {
            return;
        }
        $localUid = $localNode->getNodeUid();
        foreach ($this->resourceMapper->findAll() as $res) {
            $shares = array_map(
                static fn (Share $s): array => $s->toArray(),
                $this->shareMapper->findByResource($res->getResourceUid())
            );
            if (!empty($shares)) {
                $this->syncLocalNextcloudShares($res, $shares, $localUid);
            }
        }
    }

    /**
     * Ensure every local user/group granted access sees the federated file inside their /Federation folder.
     */
    private function syncLocalNextcloudShares(Resource $res, array $shares, string $localNodeUid): void {
        self::$syncingLocalShares = true;
        try {
            $this->doSyncLocalNextcloudShares($res, $shares, $localNodeUid);
        } finally {
            self::$syncingLocalShares = false;
        }
    }

    private function doSyncLocalNextcloudShares(Resource $res, array $shares, string $localNodeUid): void {
        $owner = $res->getOwnerUser();
        $fileNode = $this->resolveLocalFileNode($res);
        if ($fileNode === null) {
            $this->logger->warning('Mesh Federation: failed to locate local file for share sync', [
                'resource_uid' => $res->getResourceUid(),
                'owner' => $owner,
            ]);
            return;
        }

        $targetRelPath = '/Federation/' . basename($res->getFileName());
        foreach ($shares as $s) {
            if (($s['target_node_uid'] ?? '') !== $localNodeUid) {
                continue;
            }
            $pType = (string)($s['principal_type'] ?? 'user');
            $pId = (string)($s['principal_id'] ?? '');
            if ($pId === '') {
                continue;
            }
            $perms = (int)($s['permissions'] ?? (Share::PERM_READ | Share::PERM_WRITE));
            $ncPerms = Constants::PERMISSION_READ;
            if (($perms & Share::PERM_WRITE) !== 0) {
                $ncPerms |= Constants::PERMISSION_UPDATE;
            }

            $targetUsers = $this->resolvePrincipalUserIds($pType, $pId);
            if (empty($targetUsers) && $pType === 'group') {
                $this->logger->info('Mesh Federation: group share resolved to zero users on this node', [
                    'resource_uid' => $res->getResourceUid(),
                    'group_id' => $pId,
                ]);
            }

            foreach ($targetUsers as $uid) {
                if ($uid === $owner || $uid === '') {
                    continue;
                }
                try {
                    $this->storage->ensureUserFolder($uid, 'Federation');
                    $existingShares = $this->shareManager->getSharesBy($owner, \OCP\Share\IShare::TYPE_USER, $fileNode, false, -1);
                    $already = null;
                    foreach ($existingShares as $es) {
                        if ($es->getSharedWith() === $uid) {
                            $already = $es;
                            break;
                        }
                    }
                    if ($already === null) {
                        $ncShare = $this->shareManager->newShare();
                        $ncShare->setNode($fileNode);
                        $ncShare->setShareType(IShare::TYPE_USER);
                        $ncShare->setSharedWith($uid);
                        $ncShare->setSharedBy($owner);
                        $ncShare->setPermissions($ncPerms);
                        $created = $this->shareManager->createShare($ncShare);
                        $created->setTarget($targetRelPath);
                        $this->shareManager->moveShare($created, $uid);
                    } else {
                        $already->setPermissions($ncPerms);
                        $this->shareManager->updateShare($already);
                        if ($already->getTarget() !== $targetRelPath) {
                            $already->setTarget($targetRelPath);
                            $this->shareManager->moveShare($already, $uid);
                        }
                    }
                } catch (\Throwable $e) {
                    $this->logger->warning('Mesh Federation: failed to sync local Nextcloud share', [
                        'resource_uid' => $res->getResourceUid(),
                        'target_user' => $uid,
                        'principal' => $pType . ':' . $pId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    private function removeLocalNextcloudShares(Resource $res, string $principalType, string $principalId): void {
        self::$syncingLocalShares = true;
        try {
            $owner = $res->getOwnerUser();
            $fileNode = $this->resolveLocalFileNode($res);
            if ($fileNode === null) {
                return;
            }

            $targetUsers = $this->resolvePrincipalUserIds($principalType, $principalId);
            $existingShares = $this->shareManager->getSharesBy($owner, IShare::TYPE_USER, $fileNode, false, -1);
            foreach ($existingShares as $es) {
                if (in_array($es->getSharedWith(), $targetUsers, true)) {
                    $this->shareManager->deleteShare($es);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Mesh Federation: failed to remove local Nextcloud share', [
                'resource_uid' => $res->getResourceUid(),
                'principal' => $principalType . ':' . $principalId,
                'error' => $e->getMessage(),
            ]);
        } finally {
            self::$syncingLocalShares = false;
        }
    }

    private function cleanupRecipientReplicaAfterUnshare(
        Resource $resource,
        string $localNodeUid,
        string $removedPrincipalType,
        string $removedPrincipalId,
    ): void {
        if ($resource->getOriginNodeUid() === $localNodeUid) {
            return;
        }

        $resourceUid = $resource->getResourceUid();
        $allShares = $this->shareMapper->findByResource($resourceUid);
        $remainingLocal = array_values(array_filter(
            $allShares,
            static fn (Share $s): bool => $s->getTargetNodeUid() === $localNodeUid
        ));

        if (empty($remainingLocal)) {
            $this->storage->deleteFileForUser($resource->getOwnerUser(), $resource->getLocalPath(), $resource->getLocalFileId());
            foreach ($this->peerMapper->findByResource($resourceUid) as $rp) {
                $this->peerMapper->delete($rp);
            }
            $sq = $this->syncQueueMapper->findByTarget($resourceUid, $localNodeUid);
            if ($sq !== null) {
                $this->syncQueueMapper->delete($sq);
            }
            $this->resourceMapper->delete($resource);
            return;
        }

        if ($removedPrincipalType === 'user' && $removedPrincipalId === $resource->getOwnerUser()) {
            $remainingLocalArr = array_map(static fn (Share $s): array => $s->toArray(), $remainingLocal);
            $newOwner = $this->resolveFallbackLocalUser($remainingLocalArr, $localNodeUid, $removedPrincipalId);
            if ($newOwner !== $removedPrincipalId) {
                try {
                    $written = self::runWithWriteEventsSuppressed(
                        fn () => $this->storage->copyReplicaToUser(
                            $removedPrincipalId,
                            $resource->getLocalPath(),
                            $resource->getLocalFileId(),
                            $newOwner,
                            $resource->getFileName(),
                            $this->topology->sanitizeSlug($resource->getOriginNodeUid()),
                        )
                    );
                    $this->storage->deleteFileForUser($removedPrincipalId, $resource->getLocalPath(), $resource->getLocalFileId());

                    $resource->setOwnerUser($newOwner);
                    $resource->setLocalFileId($written['file_id']);
                    $resource->setLocalPath($written['path']);
                    $resource->setUpdatedAt(time());
                    $this->resourceMapper->update($resource);

                    $sharesArr = array_map(static fn (Share $s): array => $s->toArray(), $allShares);
                    $this->syncLocalNextcloudShares($resource, $sharesArr, $localNodeUid);
                } catch (\Throwable) {
                    // Best-effort ownership transfer
                }
            }
        }
    }
}
