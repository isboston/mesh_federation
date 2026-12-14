<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Controller;

use OCA\MeshFederation\AppInfo\Application;
use OCA\MeshFederation\Db\AuditEntry;
use OCA\MeshFederation\Db\AuditLogMapper;
use OCA\MeshFederation\Db\Resource;
use OCA\MeshFederation\Db\ResourceMapper;
use OCA\MeshFederation\Db\ResourcePeer;
use OCA\MeshFederation\Db\ResourcePeerMapper;
use OCA\MeshFederation\Db\Share;
use OCA\MeshFederation\Db\ShareMapper;
use OCA\MeshFederation\Service\FailoverService;
use OCA\MeshFederation\Service\OnlyofficeService;
use OCA\MeshFederation\Service\ReplicationService;
use OCA\MeshFederation\Service\StorageService;
use OCA\MeshFederation\Service\TopologyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;

class ResourceApiController extends Controller {
    public function __construct(
        IRequest $request,
        private IUserSession $userSession,
        private IGroupManager $groupManager,
        private TopologyService $topology,
        private StorageService $storage,
        private ReplicationService $replication,
        private OnlyofficeService $onlyoffice,
        private FailoverService $failover,
        private ResourceMapper $resourceMapper,
        private ResourcePeerMapper $peerMapper,
        private ShareMapper $shareMapper,
        private AuditLogMapper $auditLog,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    public function listResources(): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
        }
        $userId = $user->getUID();
        $groupIds = $this->groupManager->getUserGroupIds($user);
        $localNode = $this->topology->getLocalNode();

        $out = [];
        foreach ($this->resourceMapper->findAll() as $res) {
            $perms = $this->onlyoffice->resolveUserPermissions($res, $localNode->getNodeUid(), $userId, $groupIds);
            if ($perms === 0) {
                continue;
            }
            $row = $res->toArray();
            $row['onlyoffice_supported'] = OnlyofficeService::isOnlyofficeSupported($res->getFileName());
            $row['permissions'] = $perms;
            $row['peers'] = array_map(static fn (ResourcePeer $p) => $p->toArray(), $this->peerMapper->findByResource($res->getResourceUid()));
            $row['shares'] = array_map(static fn (Share $s) => $s->toArray(), $this->shareMapper->findByResource($res->getResourceUid()));
            $out[] = $row;
        }

        return new DataResponse(['resources' => $out]);
    }

    public function listLocalFiles(): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
        }
        $path = (string)$this->request->getParam('path', '');
        $recursive = in_array(strtolower((string)$this->request->getParam('recursive', '0')), ['1', 'true', 'yes'], true);
        return new DataResponse(['files' => $this->storage->listUserSpreadsheetAndDocFiles($user->getUID(), $path, $recursive)]);
    }

    public function publishFile(): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
        }
        $fileId = (int)$this->request->getParam('file_id', 0);
        $failoverMode = (string)$this->request->getParam('failover_mode', Resource::FAILOVER_QUORUM);
        $priority = (int)$this->request->getParam('priority', 10);

        if ($fileId <= 0) {
            return new DataResponse(['error' => 'file_id is required'], Http::STATUS_BAD_REQUEST);
        }

        try {
            $res = $this->replication->publishLocalFile($user->getUID(), $fileId, $failoverMode, $priority);
            return new DataResponse(['resource' => $res->toArray()]);
        } catch (\Throwable $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
    }

    public function shareResource(string $resourceUid): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
        }
        $targetNodeUid = trim((string)$this->request->getParam('target_node_uid', ''));
        $principalType = (string)$this->request->getParam('principal_type', 'user');
        $principalId = trim((string)$this->request->getParam('principal_id', ''));
        $permissions = (int)$this->request->getParam('permissions', Share::PERM_READ | Share::PERM_WRITE);
        $priority = (int)$this->request->getParam('priority', 100);

        if ($targetNodeUid === '' || $principalId === '') {
            return new DataResponse(['error' => 'target_node_uid and principal_id are required'], Http::STATUS_BAD_REQUEST);
        }

        try {
            $resp = $this->replication->shareWithPeer(
                $resourceUid,
                $user->getUID(),
                $targetNodeUid,
                $principalType,
                $principalId,
                $permissions,
                $priority
            );
            return new DataResponse(['shared' => true, 'remote' => $resp]);
        } catch (\Throwable $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_GATEWAY);
        }
    }

    public function unshareResource(string $resourceUid, int $shareId): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
        }
        try {
            $resp = $this->replication->unshareById($resourceUid, $shareId, $user->getUID());
            return new DataResponse($resp);
        } catch (\Throwable $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
    }

    public function deleteResource(string $resourceUid): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
        }
        try {
            $resp = $this->replication->deleteResource($resourceUid, $user->getUID(), true);
            return new DataResponse($resp);
        } catch (\Throwable $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
    }

    #[NoAdminRequired]
    public function getEditorSession(string $resourceUid): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
        }
        $groupIds = $this->groupManager->getUserGroupIds($user);
        try {
            $session = $this->onlyoffice->resolveSessionForUser(
                $resourceUid,
                $user->getUID(),
                $user->getDisplayName(),
                $groupIds
            );
            return new DataResponse($session);
        } catch (\Throwable $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
        }
    }

    #[NoAdminRequired]
    public function downloadResource(string $resourceUid): StreamResponse|DataDownloadResponse|DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
        }
        $resource = $this->resourceMapper->findByUid($resourceUid);
        if ($resource === null) {
            return new DataResponse(['error' => 'Resource not found'], Http::STATUS_NOT_FOUND);
        }

        $localNode = $this->topology->getLocalNode();
        $groupIds = $this->groupManager->getUserGroupIds($user);
        $perms = $this->onlyoffice->resolveUserPermissions($resource, $localNode->getNodeUid(), $user->getUID(), $groupIds);
        if (($perms & Share::PERM_READ) === 0) {
            return new DataResponse(['error' => 'Permission denied'], Http::STATUS_FORBIDDEN);
        }
        if ($resource->getState() === Resource::STATE_SYNCING) {
            return new DataResponse(['error' => 'Replica transfer is still in progress'], Http::STATUS_CONFLICT);
        }

        @set_time_limit(0);
        return $this->storage->buildDownloadResponse($resource->getOwnerUser(), $resource->getLocalPath(), $resource->getLocalFileId());
    }

    #[NoAdminRequired]
    public function listFederatedFileMap(): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
        }
        $userId = $user->getUID();
        $groupIds = $this->groupManager->getUserGroupIds($user);
        $localNode = $this->topology->getLocalNode();

        $byFileId = [];
        $byPath = [];
        foreach ($this->resourceMapper->findAll() as $res) {
            if (!OnlyofficeService::isOnlyofficeSupported($res->getFileName())) {
                continue;
            }
            if ($this->onlyoffice->resolveUserPermissions($res, $localNode->getNodeUid(), $userId, $groupIds) === 0) {
                continue;
            }
            $uid = $res->getResourceUid();
            if ($res->getLocalFileId() > 0) {
                $byFileId[(string)$res->getLocalFileId()] = $uid;
            }
            $byPath['/Federation/' . basename($res->getFileName())] = $uid;
            if ($res->getOwnerUser() === $userId && $res->getLocalPath() !== '') {
                $byPath['/' . ltrim($res->getLocalPath(), '/')] = $uid;
            }
        }
        return new DataResponse(['by_file_id' => $byFileId, 'by_path' => $byPath]);
    }

    #[NoAdminRequired]
    public function resolveFile(): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
        }
        $userId = $user->getUID();
        $groupIds = $this->groupManager->getUserGroupIds($user);
        $localNode = $this->topology->getLocalNode();

        $fileId = (int)$this->request->getParam('file_id', 0);
        $path = '/' . ltrim((string)$this->request->getParam('path', ''), '/');

        if ($fileId > 0) {
            $res = $this->resourceMapper->findByLocalFileId($fileId);
            if (
                $res !== null
                && OnlyofficeService::isOnlyofficeSupported($res->getFileName())
                && $this->onlyoffice->resolveUserPermissions($res, $localNode->getNodeUid(), $userId, $groupIds) > 0
            ) {
                return new DataResponse(['federated' => true, 'resource_uid' => $res->getResourceUid()]);
            }
        }

        $base = basename($path);
        foreach ($this->resourceMapper->findAll() as $res) {
            if (!OnlyofficeService::isOnlyofficeSupported($res->getFileName())) {
                continue;
            }
            if ($this->onlyoffice->resolveUserPermissions($res, $localNode->getNodeUid(), $userId, $groupIds) === 0) {
                continue;
            }
            $resLocal = '/' . ltrim($res->getLocalPath(), '/');
            if (($res->getOwnerUser() === $userId && $resLocal === $path) ||
                ($base !== '' && basename($res->getFileName()) === $base && (str_starts_with($path, '/Federation/') || str_starts_with($path, '/MeshFederation/')))) {
                return new DataResponse(['federated' => true, 'resource_uid' => $res->getResourceUid()]);
            }
        }

        return new DataResponse(['federated' => false]);
    }

    public function triggerForceSave(string $resourceUid): DataResponse {
        try {
            return new DataResponse($this->onlyoffice->triggerForceSave($resourceUid));
        } catch (\Throwable $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_GATEWAY);
        }
    }

    public function triggerFailover(string $resourceUid): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
        }
        $resource = $this->resourceMapper->findByUid($resourceUid);
        if ($resource === null) {
            return new DataResponse(['error' => 'Resource not found'], Http::STATUS_NOT_FOUND);
        }
        $forceLocal = (bool)$this->request->getParam('force_local', false);
        try {
            return new DataResponse($this->failover->attemptFailover($resource, $user->getUID(), $forceLocal));
        } catch (\Throwable $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
    }

    public function createAutonomousBranch(string $resourceUid): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
        }
        try {
            $branch = $this->failover->createAutonomousBranch($resourceUid, $user->getUID());
            return new DataResponse(['branch' => $branch->toArray()]);
        } catch (\Throwable $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
    }

    public function getAuditLog(string $resourceUid): DataResponse {
        $entries = array_map(
            static fn (AuditEntry $e) => $e->toArray(),
            $this->auditLog->findByResource($resourceUid, 50)
        );
        return new DataResponse(['audit' => $entries]);
    }

    public function discoverPrincipals(): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
        }
        $nodeUid = trim((string)$this->request->getParam('node_uid', ''));
        try {
            return new DataResponse($this->topology->discoverPrincipalsForNode($nodeUid));
        } catch (\Throwable $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
    }
}
