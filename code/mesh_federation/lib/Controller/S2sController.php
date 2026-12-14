<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Controller;

use OCA\MeshFederation\AppInfo\Application;
use OCA\MeshFederation\Db\Link;
use OCA\MeshFederation\Db\LinkMapper;
use OCA\MeshFederation\Db\Node;
use OCA\MeshFederation\Db\NodeMapper;
use OCA\MeshFederation\Db\Resource;
use OCA\MeshFederation\Db\ResourceMapper;
use OCA\MeshFederation\Db\Share;
use OCA\MeshFederation\Service\CryptoService;
use OCA\MeshFederation\Service\FailoverService;
use OCA\MeshFederation\Service\OnlyofficeService;
use OCA\MeshFederation\Service\ReplicationService;
use OCA\MeshFederation\Service\StorageService;
use OCA\MeshFederation\Service\TopologyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;

class S2sController extends Controller {
    public function __construct(
        IRequest $request,
        private CryptoService $crypto,
        private TopologyService $topology,
        private ReplicationService $replication,
        private OnlyofficeService $onlyoffice,
        private FailoverService $failover,
        private StorageService $storage,
        private NodeMapper $nodeMapper,
        private LinkMapper $linkMapper,
        private ResourceMapper $resourceMapper,
        private IUserManager $userManager,
        private IGroupManager $groupManager,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function handshake(): DataResponse {
        $raw = file_get_contents('php://input') ?: '{}';
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            return new DataResponse(['error' => 'Invalid JSON'], Http::STATUS_BAD_REQUEST);
        }

        $expectedToken = $this->crypto->getOrCreateBootstrapToken();
        $providedToken = (string)($payload['bootstrap_token'] ?? '');
        if ($expectedToken === '' || !hash_equals($expectedToken, $providedToken)) {
            return new DataResponse(['error' => 'Invalid bootstrap token'], Http::STATUS_FORBIDDEN);
        }

        if (empty($payload['node_uid']) || empty($payload['public_key']) || empty($payload['base_url'])) {
            return new DataResponse(['error' => 'Missing peer identity fields'], Http::STATUS_BAD_REQUEST);
        }

        $peerNode = $this->topology->upsertRemoteNode($payload);
        $mode = (string)($payload['connection_mode'] ?? Link::MODE_PROXY);
        $this->topology->upsertLink($peerNode->getNodeUid(), $mode, true, [], 'connected');

        $local = $this->topology->getLocalNode();
        return new DataResponse([
            'accepted' => true,
            'node' => $local->toPublicArray(),
        ]);
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function health(): DataResponse {
        $sender = $this->verifySignedCaller('');
        if ($sender === null) {
            return new DataResponse(['error' => 'Invalid S2S signature'], Http::STATUS_FORBIDDEN);
        }
        $local = $this->topology->getLocalNode();
        return new DataResponse([
            'status' => 'ok',
            'node_uid' => $local->getNodeUid(),
            'display_name' => $local->getDisplayName(),
            'time' => time(),
        ]);
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function requestSession(string $resourceUid): DataResponse {
        $raw = file_get_contents('php://input') ?: '{}';
        $sender = $this->verifySignedCaller($raw);
        if ($sender === null) {
            return new DataResponse(['error' => 'Invalid S2S signature'], Http::STATUS_FORBIDDEN);
        }

        $payload = json_decode($raw, true) ?: [];
        $resource = $this->resourceMapper->findByUid($resourceUid);
        if ($resource === null) {
            return new DataResponse(['error' => 'Resource not found'], Http::STATUS_NOT_FOUND);
        }

        $local = $this->topology->getLocalNode();
        if ($resource->getActiveMasterUid() !== $local->getNodeUid()) {
            return new DataResponse([
                'error' => 'This node is not the active master',
                'active_master_uid' => $resource->getActiveMasterUid(),
                'epoch' => $resource->getEpoch(),
            ], Http::STATUS_CONFLICT);
        }

        // Enforce permissions authoritatively on the Master node using mf_shares
        $rawUserId = (string)($payload['viewer_raw_user_id'] ?? '');
        $groups = is_array($payload['viewer_groups'] ?? null) ? $payload['viewer_groups'] : [];
        $perms = $this->onlyoffice->resolveUserPermissions($resource, $sender->getNodeUid(), $rawUserId, $groups);
        if (($perms & Share::PERM_READ) === 0) {
            return new DataResponse(['error' => 'Permission denied on master node'], Http::STATUS_FORBIDDEN);
        }

        $canWrite = ($perms & Share::PERM_WRITE) === Share::PERM_WRITE;
        $displayName = (string)($payload['viewer_display_name'] ?? $rawUserId);

        $session = $this->onlyoffice->buildMasterEditorConfig(
            $resource,
            $rawUserId,
            $displayName,
            $sender->getNodeUid(),
            $canWrite
        );
        return new DataResponse($session);
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function requestForceSave(string $resourceUid): DataResponse {
        $raw = file_get_contents('php://input') ?: '{}';
        $sender = $this->verifySignedCaller($raw);
        if ($sender === null) {
            return new DataResponse(['error' => 'Invalid S2S signature'], Http::STATUS_FORBIDDEN);
        }

        try {
            return new DataResponse($this->onlyoffice->triggerForceSave($resourceUid));
        } catch (\Throwable $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_GATEWAY);
        }
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function receiveShareInvite(string $resourceUid): DataResponse {
        $raw = file_get_contents('php://input') ?: '{}';
        $sender = $this->verifySignedCaller($raw);
        if ($sender === null) {
            return new DataResponse(['error' => 'Invalid S2S signature'], Http::STATUS_FORBIDDEN);
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            return new DataResponse(['error' => 'Invalid JSON'], Http::STATUS_BAD_REQUEST);
        }

        $res = $this->replication->acceptShareInvite($sender->getNodeUid(), $payload);
        $isPullQueued = $res->getState() === Resource::STATE_SYNCING;
        if ($isPullQueued) {
            $this->scheduleBackgroundQueueDrain();
        }
        return new DataResponse([
            'accepted' => true,
            'status' => $isPullQueued ? 'pull_queued' : 'applied',
            'resource' => $res->toArray(),
        ]);
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function receiveUnshare(string $resourceUid): DataResponse {
        $raw = file_get_contents('php://input') ?: '{}';
        $sender = $this->verifySignedCaller($raw);
        if ($sender === null) {
            return new DataResponse(['error' => 'Invalid S2S signature'], Http::STATUS_FORBIDDEN);
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            return new DataResponse(['error' => 'Invalid JSON'], Http::STATUS_BAD_REQUEST);
        }

        $targetNodeUid = trim((string)($payload['target_node_uid'] ?? ''));
        $principalType = (string)($payload['principal_type'] ?? 'user');
        $principalId = trim((string)($payload['principal_id'] ?? ''));
        $actorUser = (string)($payload['actor_user'] ?? 's2s');
        if ($targetNodeUid === '' || $principalId === '') {
            return new DataResponse(['error' => 'target_node_uid and principal_id are required'], Http::STATUS_BAD_REQUEST);
        }

        $resp = $this->replication->unshareResource($resourceUid, $actorUser, $targetNodeUid, $principalType, $principalId, false);
        return new DataResponse($resp);
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function receiveDeleteResource(string $resourceUid): DataResponse {
        $raw = file_get_contents('php://input') ?: '{}';
        $sender = $this->verifySignedCaller($raw);
        if ($sender === null) {
            return new DataResponse(['error' => 'Invalid S2S signature'], Http::STATUS_FORBIDDEN);
        }

        $payload = json_decode($raw, true);
        $actorUser = is_array($payload) ? (string)($payload['actor_user'] ?? 's2s') : 's2s';
        $resp = $this->replication->deleteResource($resourceUid, $actorUser, false);
        return new DataResponse($resp);
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function receiveReplication(string $resourceUid): DataResponse {
        $raw = file_get_contents('php://input') ?: '{}';
        $sender = $this->verifySignedCaller($raw);
        if ($sender === null) {
            return new DataResponse(['error' => 'Invalid S2S signature'], Http::STATUS_FORBIDDEN);
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            return new DataResponse(['error' => 'Invalid JSON'], Http::STATUS_BAD_REQUEST);
        }

        $result = $this->replication->applyIncomingReplication($sender->getNodeUid(), $resourceUid, $payload);
        if (($result['status'] ?? '') === 'pull_queued') {
            $this->scheduleBackgroundQueueDrain();
        }
        return new DataResponse($result);
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function receiveReplicationAck(string $resourceUid): DataResponse {
        $raw = file_get_contents('php://input') ?: '{}';
        $sender = $this->verifySignedCaller($raw);
        if ($sender === null) {
            return new DataResponse(['error' => 'Invalid S2S signature'], Http::STATUS_FORBIDDEN);
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            return new DataResponse(['error' => 'Invalid JSON'], Http::STATUS_BAD_REQUEST);
        }

        return new DataResponse($this->replication->recordPeerPullAck($sender->getNodeUid(), $resourceUid, $payload));
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function pullReplication(string $resourceUid): StreamResponse|DataDownloadResponse|DataResponse {
        $sender = $this->verifySignedCaller('');
        if ($sender === null) {
            return new DataResponse(['error' => 'Invalid S2S signature'], Http::STATUS_FORBIDDEN);
        }
        $resource = $this->resourceMapper->findByUid($resourceUid);
        if ($resource === null) {
            return new DataResponse(['error' => 'Resource not found'], Http::STATUS_NOT_FOUND);
        }
        @set_time_limit(0);
        return $this->storage->buildDownloadResponse($resource->getOwnerUser(), $resource->getLocalPath(), $resource->getLocalFileId());
    }

    private function scheduleBackgroundQueueDrain(): void {
        $replication = $this->replication;
        register_shutdown_function(static function () use ($replication): void {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            @ignore_user_abort(true);
            @set_time_limit(0);
            try {
                $replication->processReplicationQueue(5);
            } catch (\Throwable) {
                // Retry continues via SyncQueueJob
            }
        });
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function failoverVote(string $resourceUid): DataResponse {
        $raw = file_get_contents('php://input') ?: '{}';
        $sender = $this->verifySignedCaller($raw);
        if ($sender === null) {
            return new DataResponse(['error' => 'Invalid S2S signature'], Http::STATUS_FORBIDDEN);
        }
        $payload = json_decode($raw, true) ?: [];
        return new DataResponse($this->failover->handleFailoverVote($sender->getNodeUid(), $resourceUid, $payload));
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function notifyMasterChange(string $resourceUid): DataResponse {
        $raw = file_get_contents('php://input') ?: '{}';
        $sender = $this->verifySignedCaller($raw);
        if ($sender === null) {
            return new DataResponse(['error' => 'Invalid S2S signature'], Http::STATUS_FORBIDDEN);
        }
        $payload = json_decode($raw, true) ?: [];

        if (!empty($payload['request_takeover'])) {
            $resource = $this->resourceMapper->findByUid($resourceUid);
            if ($resource === null) {
                return new DataResponse(['error' => 'Resource not found'], Http::STATUS_NOT_FOUND);
            }
            $res = $this->failover->promoteLocalToMaster($resource, (int)($payload['proposed_epoch'] ?? ($resource->getEpoch() + 1)), 's2s-election');
            return new DataResponse($res);
        }

        $newMasterUid = (string)($payload['active_master_uid'] ?? $sender->getNodeUid());
        $newEpoch = (int)($payload['epoch'] ?? 0);
        return new DataResponse($this->failover->applyMasterAnnouncement($resourceUid, $newMasterUid, $newEpoch, 's2s-announce'));
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function discoverPrincipals(): DataResponse {
        $sender = $this->verifySignedCaller('');
        if ($sender === null) {
            return new DataResponse(['error' => 'Invalid S2S signature'], Http::STATUS_FORBIDDEN);
        }

        $link = $this->linkMapper->findByPeerUid($sender->getNodeUid());
        if ($link === null || !$link->getAllowDiscovery()) {
            return new DataResponse([
                'users' => [],
                'groups' => [],
                'scoped' => true,
                'discovery_enabled' => false,
            ]);
        }

        // Granular discovery: if allowed_groups is non-empty, return ONLY users & groups in those groups
        $allowedGroups = $link->getAllowedGroupsList();
        $usersOut = [];
        $groupsOut = [];

        if (!empty($allowedGroups)) {
            foreach ($allowedGroups as $gid) {
                $group = $this->topology->resolveGroup((string)$gid);
                if ($group === null) {
                    continue;
                }
                $canonicalGid = $group->getGID();
                $disp = trim((string)$group->getDisplayName());
                $groupsOut[$canonicalGid] = [
                    'id' => $canonicalGid,
                    'display_name' => $disp !== '' ? $disp : $canonicalGid,
                ];
                foreach ($group->getUsers() as $u) {
                    $uid = $u->getUID();
                    $uDisp = trim((string)$u->getDisplayName());
                    $usersOut[$uid] = [
                        'id' => $uid,
                        'display_name' => $uDisp !== '' ? $uDisp : $uid,
                    ];
                }
            }
            $usersOut = array_values($usersOut);
            $groupsOut = array_values($groupsOut);
        } else {
            $local = $this->topology->listLocalPrincipals(500);
            $usersOut = $local['users'];
            $groupsOut = $local['groups'];
        }

        return new DataResponse([
            'users' => $usersOut,
            'groups' => $groupsOut,
            'scoped' => !empty($allowedGroups),
            'discovery_enabled' => true,
        ]);
    }

    private function verifySignedCaller(string $body): ?Node {
        $nodeUid = (string)$this->request->getHeader('X-MF-Node-Id');
        $timestamp = (string)$this->request->getHeader('X-MF-Timestamp');
        $nonce = (string)$this->request->getHeader('X-MF-Nonce');
        $signature = (string)$this->request->getHeader('X-MF-Signature');

        if ($nodeUid === '') {
            return null;
        }
        $node = $this->nodeMapper->findByUid($nodeUid);
        if ($node === null || $node->getIsLocal()) {
            return null;
        }

        $requestUri = parse_url($this->request->getRequestUri(), PHP_URL_PATH) ?: '';
        $method = $this->request->getMethod();

        $ok = $this->crypto->verifyS2sSignature(
            $nodeUid,
            $node->getPublicKey(),
            $method,
            $requestUri,
            $timestamp,
            $nonce,
            $body,
            $signature
        );

        if (!$ok) {
            return null;
        }

        $node->setStatus('online');
        $node->setLastSeenAt(time());
        $this->nodeMapper->update($node);
        return $node;
    }
}
