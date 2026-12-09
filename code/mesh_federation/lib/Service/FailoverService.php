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
use OCP\IDBConnection;
use RuntimeException;

class FailoverService {
    public function __construct(
        private IDBConnection $db,
        private TopologyService $topology,
        private ReplicationService $replication,
        private StorageService $storage,
        private S2sClient $s2sClient,
        private NodeMapper $nodeMapper,
        private ResourceMapper $resourceMapper,
        private ResourcePeerMapper $peerMapper,
        private AuditLogMapper $auditLog,
    ) {}

    /**
     * Evaluate whether local node or a higher-priority peer should take over mastership.
     */
    public function attemptFailover(Resource $resource, string $actorUser = 'system', bool $forceLocal = false): array {
        $localNode = $this->topology->getLocalNode();
        $resourceUid = $resource->getResourceUid();

        // First verify the current master is truly unreachable (unless forced manually)
        $currentMaster = $this->nodeMapper->findByUid($resource->getActiveMasterUid());
        if (!$forceLocal && $currentMaster !== null && !$currentMaster->getIsLocal() && $this->topology->isPeerOnline($currentMaster)) {
            return [
                'switched' => false,
                'reason' => 'current_master_online',
                'active_master_uid' => $currentMaster->getNodeUid(),
            ];
        }

        $participants = $this->peerMapper->findByResource($resourceUid);
        if (empty($participants)) {
            throw new RuntimeException('No participants registered for resource: ' . $resourceUid);
        }

        if ($resource->getFailoverMode() === Resource::FAILOVER_MANUAL && !$forceLocal) {
            return [
                'switched' => false,
                'reason' => 'manual_branch_required',
                'active_master_uid' => $resource->getActiveMasterUid(),
            ];
        }

        // Gather reachable peers and vote
        $totalCount = count($participants);
        $quorumNeeded = (int)floor($totalCount / 2) + 1;
        $reachablePeers = [];
        $votesReceived = 0;
        $proposedEpoch = $resource->getEpoch() + 1;

        foreach ($participants as $rp) {
            if ($rp->getNodeUid() === $localNode->getNodeUid()) {
                $reachablePeers[] = $rp;
                $votesReceived++;
                continue;
            }
            $peerNode = $this->nodeMapper->findByUid($rp->getNodeUid());
            if ($peerNode === null) {
                continue;
            }
            try {
                $voteResp = $this->s2sClient->requestJson($peerNode, 'POST', '/s2s/v1/resources/' . $resourceUid . '/failover-vote', [
                    'candidate_uid' => $localNode->getNodeUid(),
                    'proposed_epoch' => $proposedEpoch,
                    'local_epoch' => $resource->getEpoch(),
                    'local_revision' => $resource->getRevision(),
                ], 4);
                if (!empty($voteResp['reachable'])) {
                    $reachablePeers[] = $rp;
                    if (!empty($voteResp['vote_granted'])) {
                        $votesReceived++;
                    }
                }
            } catch (\Throwable) {
                // Peer unreachable
            }
        }

        if ($resource->getFailoverMode() === Resource::FAILOVER_QUORUM && !$forceLocal && $votesReceived < $quorumNeeded) {
            $resource->setState(Resource::STATE_READONLY);
            $resource->setUpdatedAt(time());
            $this->resourceMapper->update($resource);

            $this->auditLog->append($resourceUid, 'failover_no_quorum', $localNode->getNodeUid(), $actorUser, [
                'votes' => $votesReceived,
                'quorum_needed' => $quorumNeeded,
                'total' => $totalCount,
            ]);

            return [
                'switched' => false,
                'reason' => 'no_quorum',
                'votes' => $votesReceived,
                'quorum_needed' => $quorumNeeded,
            ];
        }

        // Pick highest priority (lowest priority integer, tie-break by node_uid) among reachable peers
        usort($reachablePeers, static function (ResourcePeer $a, ResourcePeer $b): int {
            $cmp = $a->getPriority() <=> $b->getPriority();
            return $cmp !== 0 ? $cmp : strcmp($a->getNodeUid(), $b->getNodeUid());
        });

        $elected = $forceLocal ? $localNode->getNodeUid() : ($reachablePeers[0]->getNodeUid() ?? $localNode->getNodeUid());

        if ($elected !== $localNode->getNodeUid()) {
            // Ask elected peer to take over, or update local pointer if it already took over
            $electedNode = $this->nodeMapper->findByUid($elected);
            if ($electedNode !== null) {
                try {
                    $announce = $this->s2sClient->requestJson($electedNode, 'POST', '/s2s/v1/resources/' . $resourceUid . '/master-announce', [
                        'request_takeover' => true,
                        'proposed_epoch' => $proposedEpoch,
                        'requester_uid' => $localNode->getNodeUid(),
                    ], 5);
                    if (!empty($announce['active_master_uid'])) {
                        $this->applyMasterAnnouncement($resourceUid, (string)$announce['active_master_uid'], (int)$announce['epoch'], $actorUser);
                        return [
                            'switched' => true,
                            'active_master_uid' => (string)$announce['active_master_uid'],
                            'epoch' => (int)$announce['epoch'],
                        ];
                    }
                } catch (\Throwable) {
                    // Fallback to local if elected peer failed mid-election
                    $elected = $localNode->getNodeUid();
                }
            }
        }

        // Local node becomes the new Master
        return $this->promoteLocalToMaster($resource, $proposedEpoch, $actorUser, $participants);
    }

    public function promoteLocalToMaster(Resource $resource, int $newEpoch, string $actorUser, ?array $participants = null): array {
        $localNode = $this->topology->getLocalNode();
        $resourceUid = $resource->getResourceUid();

        $this->db->beginTransaction();
        try {
            $fresh = $this->resourceMapper->findByUid($resourceUid);
            if ($fresh === null) {
                throw new RuntimeException('Resource disappeared during failover.');
            }
            if ($newEpoch <= $fresh->getEpoch()) {
                $newEpoch = $fresh->getEpoch() + 1;
            }
            $fresh->setActiveMasterUid($localNode->getNodeUid());
            $fresh->setEpoch($newEpoch);
            $fresh->setSessionNonce(bin2hex(random_bytes(8)));
            $fresh->setState(Resource::STATE_SYNCED);
            $fresh->setUpdatedAt(time());
            $this->resourceMapper->update($fresh);

            $this->auditLog->append($resourceUid, 'master_promoted', $localNode->getNodeUid(), $actorUser, [
                'new_master' => $localNode->getNodeUid(),
                'epoch' => $newEpoch,
                'revision' => $fresh->getRevision(),
            ]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        $peers = $participants ?? $this->peerMapper->findByResource($resourceUid);
        foreach ($peers as $rp) {
            if ($rp->getNodeUid() === $localNode->getNodeUid()) {
                continue;
            }
            $peerNode = $this->nodeMapper->findByUid($rp->getNodeUid());
            if ($peerNode === null) {
                continue;
            }
            try {
                $this->s2sClient->requestJson($peerNode, 'POST', '/s2s/v1/resources/' . $resourceUid . '/master-announce', [
                    'active_master_uid' => $localNode->getNodeUid(),
                    'epoch' => $newEpoch,
                    'revision' => $fresh->getRevision(),
                ], 4);
            } catch (\Throwable) {
                // Offline peer will receive update when sync queue runs
            }
        }

        $this->replication->enqueueReplicationToPeers($fresh);
        return [
            'switched' => true,
            'active_master_uid' => $localNode->getNodeUid(),
            'epoch' => $newEpoch,
        ];
    }

    public function applyMasterAnnouncement(string $resourceUid, string $newMasterUid, int $newEpoch, string $actorUser = 's2s'): array {
        $resource = $this->resourceMapper->findByUid($resourceUid);
        if ($resource === null) {
            throw new RuntimeException('Resource not found: ' . $resourceUid);
        }
        if ($newEpoch < $resource->getEpoch()) {
            return ['accepted' => false, 'reason' => 'stale_epoch', 'epoch' => $resource->getEpoch()];
        }
        $resource->setActiveMasterUid($newMasterUid);
        $resource->setEpoch($newEpoch);
        $resource->setState(Resource::STATE_SYNCED);
        $resource->setUpdatedAt(time());
        $this->resourceMapper->update($resource);

        $this->auditLog->append($resourceUid, 'master_changed_remote', $newMasterUid, $actorUser, [
            'new_master' => $newMasterUid,
            'epoch' => $newEpoch,
        ]);

        return ['accepted' => true, 'active_master_uid' => $newMasterUid, 'epoch' => $newEpoch];
    }

    public function handleFailoverVote(string $senderNodeUid, string $resourceUid, array $payload): array {
        $resource = $this->resourceMapper->findByUid($resourceUid);
        if ($resource === null) {
            return ['reachable' => true, 'vote_granted' => false, 'reason' => 'unknown_resource'];
        }
        $proposedEpoch = (int)($payload['proposed_epoch'] ?? 0);
        $currentMaster = $this->nodeMapper->findByUid($resource->getActiveMasterUid());
        $masterStillAlive = $currentMaster !== null && !$currentMaster->getIsLocal() && $this->topology->isPeerOnline($currentMaster);

        $grant = !$masterStillAlive && $proposedEpoch > $resource->getEpoch();
        return [
            'reachable' => true,
            'vote_granted' => $grant,
            'local_epoch' => $resource->getEpoch(),
            'local_revision' => $resource->getRevision(),
            'master_alive' => $masterStillAlive,
        ];
    }

    /**
     * Allow an isolated node to create an autonomous editable branch without risking silent overwrites.
     */
    public function createAutonomousBranch(string $resourceUid, string $userId): Resource {
        $localNode = $this->topology->getLocalNode();
        $resource = $this->resourceMapper->findByUid($resourceUid);
        if ($resource === null) {
            throw new RuntimeException('Resource not found: ' . $resourceUid);
        }

        $content = $this->storage->readContent($resource->getOwnerUser(), $resource->getLocalPath(), $resource->getLocalFileId());
        $branchUid = $this->topology->getLocalNode()->getNodeUid();
        $info = pathinfo(ltrim($resource->getLocalPath(), '/'));
        $dir = ($info['dirname'] ?? '.') !== '.' ? $info['dirname'] . '/' : '';
        $ext = isset($info['extension']) && $info['extension'] !== '' ? '.' . $info['extension'] : '';
        $branchPath = sprintf('/%s%s (autonomous %s)%s', $dir, $info['filename'], gmdate('Ymd_His'), $ext);

        $written = $this->storage->writeOrCreateFile($userId, $branchPath, $content);

        $branchRes = new Resource();
        $branchRes->setResourceUid($this->cryptoGenerateUuid());
        $branchRes->setOwnerUser($userId);
        $branchRes->setLocalFileId($written['file_id']);
        $branchRes->setLocalPath($written['path']);
        $branchRes->setFileName(basename($written['path']));
        $branchRes->setMimeType($resource->getMimeType());
        $branchRes->setOriginNodeUid($localNode->getNodeUid());
        $branchRes->setActiveMasterUid($localNode->getNodeUid());
        $branchRes->setEpoch(1);
        $branchRes->setRevision(1);
        $branchRes->setSessionNonce(bin2hex(random_bytes(8)));
        $branchRes->setContentHash($written['sha256']);
        $branchRes->setFailoverMode(Resource::FAILOVER_MANUAL);
        $branchRes->setState(Resource::STATE_AUTONOMOUS);
        $branchRes->setUpdatedAt(time());
        $this->resourceMapper->insert($branchRes);

        $this->auditLog->append($resourceUid, 'autonomous_branch_created', $branchUid, $userId, [
            'branch_resource_uid' => $branchRes->getResourceUid(),
            'branch_path' => $written['path'],
        ]);

        return $branchRes;
    }

    private function cryptoGenerateUuid(): string {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
