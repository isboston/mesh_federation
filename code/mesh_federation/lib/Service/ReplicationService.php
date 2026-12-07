<?php

declare(strict_types=1);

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
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\Share\IManager as ShareManager;
use OCP\Share\IShare;
use RuntimeException;

class ReplicationService {
    private static bool $syncingLocalShares = false;

    public static function isSyncingLocalShares(): bool {
        return self::$syncingLocalShares;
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
        $file = $this->storage->getFileByIdForUser($userId, $fileId);
        $content = $file->getContent();
        $hash = hash('sha256', $content);

        $relativePath = $this->storage->getRelativePathForUser($userId, $file);
        $resourceUid = $this->crypto->generateUuidV4();

        $res = new Resource();
        $res->setResourceUid($resourceUid);
        $res->setOwnerUser($userId);
        $res->setLocalFileId((int)$file->getId());
        $res->setLocalPath($relativePath);
        $res->setFileName($file->getName());
        $res->setMimeType($file->getMimeType());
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
            'file_name' => $file->getName(),
            'path' => $relativePath,
            'failover_mode' => $failoverMode,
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

        $targetNode = $this->nodeMapper->findByUid($targetNodeUid);
        if ($targetNode === null) {
            throw new RuntimeException('Target node not found: ' . $targetNodeUid);
        }
        $isLocalTarget = $targetNode->getIsLocal() || $targetNodeUid === $localNode->getNodeUid();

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

        if ($isLocalTarget) {
            $this->syncLocalNextcloudShares($resource, $shares, $localNode->getNodeUid());
            $resp = ['local' => true];
        } else {
            $content = $this->storage->readContent($resource->getOwnerUser(), $resource->getLocalPath(), $resource->getLocalFileId());
            $invitePayload = [
                'resource' => $resource->toArray(),
                'participants' => $participants,
                'shares' => $shares,
                'content_b64' => base64_encode($content),
            ];
            $resp = $this->s2sClient->requestJson($targetNode, 'POST', '/s2s/v1/resources/' . $resourceUid . '/invite', $invitePayload, 15);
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

        $rp = $this->peerMapper->findOne($resourceUid, $targetNodeUid);
        if ($rp !== null) {
            $rp->setSyncedEpoch($resource->getEpoch());
            $rp->setSyncedRevision($resource->getRevision());
            $rp->setSyncedHash($resource->getContentHash());
            $rp->setLastSyncAt(time());
            $this->peerMapper->update($rp);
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
        $contentB64 = (string)($payload['content_b64'] ?? '');
        $content = $metadataOnly ? '' : base64_decode($contentB64, true);
        if (!$metadataOnly && $content === false) {
            throw new RuntimeException('Invalid base64 payload in share invite.');
        }

        $shares = $payload['shares'] ?? [];
        $localAssignee = $this->resolveLocalOwnerForShares($shares, $localNode->getNodeUid());
        $baseName = basename((string)$resData['file_name']);
        $targetPath = '/Federation/' . $baseName;
        if ($this->storage->fileExistsForUser($localAssignee, $targetPath)) {
            $originSlug = $this->topology->sanitizeSlug((string)($resData['origin_node_uid'] ?? 'origin'));
            $targetPath = '/Federation/' . $originSlug . '-' . $baseName;
        }

        $this->db->beginTransaction();
        try {
            $existing = $this->resourceMapper->findByUid($resourceUid);
            if ($existing === null) {
                if ($metadataOnly) {
                    throw new RuntimeException('Cannot accept metadata_only invite for unknown resource: ' . $resourceUid);
                }
                $written = $this->storage->writeOrCreateFile($localAssignee, $targetPath, (string)$content);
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
                $res->setContentHash($written['sha256']);
                $res->setFailoverMode((string)($resData['failover_mode'] ?? Resource::FAILOVER_QUORUM));
                $res->setState(Resource::STATE_SYNCED);
                $res->setUpdatedAt(time());
                $this->resourceMapper->insert($res);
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
                $pType = (string)($s['principal_type'] ?? 'user');
                $pId = (string)($s['principal_id'] ?? '');
                if ($tNode === '' || $pId === '') {
                    continue;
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
            $this->syncLocalNextcloudShares($res, $shares, $localNode->getNodeUid());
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
                $targetNode = $this->nodeMapper->findByUid($item->getTargetNodeUid());
                if ($resource === null || $targetNode === null) {
                    $this->syncQueueMapper->delete($item);
                    continue;
                }

                $content = $this->storage->readContent($resource->getOwnerUser(), $resource->getLocalPath(), $resource->getLocalFileId());
                $reply = $this->s2sClient->requestJson($targetNode, 'POST', '/s2s/v1/resources/' . $resource->getResourceUid() . '/replicate', [
                    'active_master_uid' => $resource->getActiveMasterUid(),
                    'epoch' => $resource->getEpoch(),
                    'revision' => $resource->getRevision(),
                    'session_nonce' => $resource->getSessionNonce(),
                    'content_hash' => $resource->getContentHash(),
                    'content_b64' => base64_encode($content),
                ], 15);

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

            $localEpoch = $resource->getEpoch();
            $localRev = $resource->getRevision();

            // Reject stale epochs or older revisions (prevents version rollback)
            if ($incomingEpoch < $localEpoch || ($incomingEpoch === $localEpoch && $incomingRev < $localRev)) {
                $this->auditLog->append($resourceUid, 'replication_rejected_stale', $senderNodeUid, 'system', [
                    'incoming' => [$incomingEpoch, $incomingRev],
                    'local' => [$localEpoch, $localRev],
                ]);
                $this->db->commit();
                return ['status' => 'rejected_stale', 'epoch' => $localEpoch, 'revision' => $localRev];
            }

            // Detect split-brain divergence at the exact same (epoch, revision) with different content
            if ($incomingEpoch === $localEpoch && $incomingRev === $localRev) {
                if (hash_equals($resource->getContentHash(), $actualHash)) {
                    $this->db->commit();
                    return ['status' => 'already_up_to_date', 'epoch' => $localEpoch, 'revision' => $localRev];
                }

                $conflictPath = $this->storage->createConflictCopy(
                    $resource->getOwnerUser(),
                    $resource->getLocalPath(),
                    $senderNodeUid,
                    $content
                );
                $resource->setState(Resource::STATE_CONFLICT);
                $resource->setUpdatedAt(time());
                $this->resourceMapper->update($resource);

                $this->auditLog->append($resourceUid, 'split_brain_conflict_detected', $senderNodeUid, 'system', [
                    'epoch' => $localEpoch,
                    'revision' => $localRev,
                    'conflict_copy' => $conflictPath,
                ]);
                $this->db->commit();
                return ['status' => 'conflict_saved', 'conflict_path' => $conflictPath];
            }

            // If this node was in autonomous mode, do not overwrite local edits silently
            if ($resource->getState() === Resource::STATE_AUTONOMOUS) {
                $conflictPath = $this->storage->createConflictCopy(
                    $resource->getOwnerUser(),
                    $resource->getLocalPath(),
                    $senderNodeUid,
                    $content
                );
                $resource->setState(Resource::STATE_CONFLICT);
                $resource->setUpdatedAt(time());
                $this->resourceMapper->update($resource);
                $this->db->commit();
                return ['status' => 'conflict_with_autonomous', 'conflict_path' => $conflictPath];
            }

            // Newer version: apply atomically
            $written = $this->storage->writeOrCreateFile($resource->getOwnerUser(), $resource->getLocalPath(), $content);
            $resource->setLocalFileId($written['file_id']);
            $resource->setActiveMasterUid($incomingMaster);
            $resource->setEpoch($incomingEpoch);
            $resource->setRevision($incomingRev);
            $resource->setSessionNonce((string)($payload['session_nonce'] ?? ''));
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

            $this->db->commit();
            return ['status' => 'applied', 'epoch' => $incomingEpoch, 'revision' => $incomingRev];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function resolveLocalOwnerForShares(array $shares, string $localNodeUid): string {
        foreach ($shares as $s) {
            if (($s['target_node_uid'] ?? '') === $localNodeUid && ($s['principal_type'] ?? '') === 'user') {
                return (string)$s['principal_id'];
            }
        }
        return 'admin';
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
        if ($existing !== null) {
            $this->shareMapper->delete($existing);
        }

        if ($targetNodeUid === $localNode->getNodeUid()) {
            $this->removeLocalNextcloudShares($resource, $principalType, $principalId);
            $this->cleanupRecipientReplicaAfterUnshare($resource, $localNode->getNodeUid(), $principalType, $principalId);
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
            $fileNode = null;
            try {
                $fileNode = $this->storage->getFileByIdForUser($owner, $resource->getLocalFileId());
            } catch (\Throwable) {
                try {
                    $fileNode = $this->storage->getFileByPathForUser($owner, $resource->getLocalPath());
                } catch (\Throwable) {
                    $fileNode = null;
                }
            }
            if ($fileNode !== null) {
                $existingShares = $this->shareManager->getSharesBy($owner, IShare::TYPE_USER, $fileNode, false, 200);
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
        try {
            $fileNode = $this->storage->getFileByIdForUser($owner, $res->getLocalFileId());
        } catch (\Throwable) {
            try {
                $fileNode = $this->storage->getFileByPathForUser($owner, $res->getLocalPath());
            } catch (\Throwable) {
                return;
            }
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

            $targetUsers = [];
            if ($pType === 'user') {
                $targetUsers = [$pId];
            } elseif ($pType === 'group') {
                $group = $this->groupManager->get($pId);
                if ($group !== null) {
                    foreach ($group->getUsers() as $member) {
                        $targetUsers[] = $member->getUID();
                    }
                }
            }

            foreach (array_unique($targetUsers) as $uid) {
                if ($uid === $owner || $uid === '') {
                    continue;
                }
                try {
                    $this->storage->ensureUserFolder($uid, 'Federation');
                    $existingShares = $this->shareManager->getSharesBy($owner, \OCP\Share\IShare::TYPE_USER, $fileNode, false, 100);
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
                } catch (\Throwable) {
                    // Best-effort local Nextcloud share creation; Mesh DB share remains authoritative
                }
            }
        }
    }

    private function removeLocalNextcloudShares(Resource $res, string $principalType, string $principalId): void {
        self::$syncingLocalShares = true;
        try {
            $owner = $res->getOwnerUser();
            try {
                $fileNode = $this->storage->getFileByIdForUser($owner, $res->getLocalFileId());
            } catch (\Throwable) {
                try {
                    $fileNode = $this->storage->getFileByPathForUser($owner, $res->getLocalPath());
                } catch (\Throwable) {
                    return;
                }
            }

            $targetUsers = [];
            if ($principalType === 'user') {
                $targetUsers = [$principalId];
            } elseif ($principalType === 'group') {
                $group = $this->groupManager->get($principalId);
                if ($group !== null) {
                    foreach ($group->getUsers() as $member) {
                        $targetUsers[] = $member->getUID();
                    }
                }
            }

            $existingShares = $this->shareManager->getSharesBy($owner, IShare::TYPE_USER, $fileNode, false, 100);
            foreach ($existingShares as $es) {
                if (in_array($es->getSharedWith(), $targetUsers, true)) {
                    $this->shareManager->deleteShare($es);
                }
            }
        } catch (\Throwable) {
            // Best-effort local Nextcloud share removal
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
            $newOwner = 'admin';
            foreach ($remainingLocal as $rem) {
                if ($rem->getPrincipalType() === 'user' && $rem->getPrincipalId() !== '') {
                    $newOwner = $rem->getPrincipalId();
                    break;
                }
            }
            if ($newOwner !== $removedPrincipalId) {
                try {
                    $content = $this->storage->readContent($removedPrincipalId, $resource->getLocalPath(), $resource->getLocalFileId());
                    $baseName = basename($resource->getFileName());
                    $newPath = '/Federation/' . $baseName;
                    if ($this->storage->fileExistsForUser($newOwner, $newPath)) {
                        $originSlug = $this->topology->sanitizeSlug($resource->getOriginNodeUid());
                        $newPath = '/Federation/' . $originSlug . '-' . $baseName;
                    }
                    $written = $this->storage->writeOrCreateFile($newOwner, $newPath, $content);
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
