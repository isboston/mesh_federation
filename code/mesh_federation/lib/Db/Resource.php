<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getResourceUid()
 * @method void setResourceUid(string $resourceUid)
 * @method string getOwnerUser()
 * @method void setOwnerUser(string $ownerUser)
 * @method int getLocalFileId()
 * @method void setLocalFileId(int $localFileId)
 * @method string getLocalPath()
 * @method void setLocalPath(string $localPath)
 * @method string getFileName()
 * @method void setFileName(string $fileName)
 * @method string getMimeType()
 * @method void setMimeType(string $mimeType)
 * @method string getOriginNodeUid()
 * @method void setOriginNodeUid(string $originNodeUid)
 * @method string getActiveMasterUid()
 * @method void setActiveMasterUid(string $activeMasterUid)
 * @method int getEpoch()
 * @method void setEpoch(int $epoch)
 * @method int getRevision()
 * @method void setRevision(int $revision)
 * @method string getSessionNonce()
 * @method void setSessionNonce(string $sessionNonce)
 * @method string getContentHash()
 * @method void setContentHash(string $contentHash)
 * @method string getFailoverMode()
 * @method void setFailoverMode(string $failoverMode)
 * @method string getState()
 * @method void setState(string $state)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class Resource extends Entity {
    public const FAILOVER_QUORUM = 'priority_quorum';
    public const FAILOVER_AUTO = 'priority_auto';
    public const FAILOVER_MANUAL = 'manual_branch';

    public const STATE_SYNCED = 'synced';
    public const STATE_SYNCING = 'syncing';
    public const STATE_EDITING = 'editing';
    public const STATE_READONLY = 'readonly';
    public const STATE_CONFLICT = 'conflict';
    public const STATE_AUTONOMOUS = 'autonomous';

    protected ?string $resourceUid = null;
    protected ?string $ownerUser = null;
    protected ?int $localFileId = null;
    protected ?string $localPath = null;
    protected ?string $fileName = null;
    protected ?string $mimeType = null;
    protected ?string $originNodeUid = null;
    protected ?string $activeMasterUid = null;
    protected ?int $epoch = null;
    protected ?int $revision = null;
    protected ?string $sessionNonce = null;
    protected ?string $contentHash = null;
    protected ?string $failoverMode = null;
    protected ?string $state = null;
    protected ?int $updatedAt = null;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('localFileId', 'integer');
        $this->addType('epoch', 'integer');
        $this->addType('revision', 'integer');
        $this->addType('updatedAt', 'integer');
    }

    public function buildDocumentKey(): string {
        $nonce = ($this->getSessionNonce() ?? '') !== '' ? $this->getSessionNonce() : 'init';
        $epoch = (int)($this->getEpoch() ?? 1);
        $raw = sprintf('%s_e%d_%s', (string)$this->getResourceUid(), $epoch, $nonce);
        return substr(hash('sha256', $raw), 0, 20) . '_e' . $epoch;
    }

    public function toArray(): array {
        return [
            'resource_uid' => $this->getResourceUid(),
            'owner_user' => $this->getOwnerUser(),
            'local_file_id' => $this->getLocalFileId(),
            'local_path' => $this->getLocalPath(),
            'file_name' => $this->getFileName(),
            'mime_type' => $this->getMimeType(),
            'origin_node_uid' => $this->getOriginNodeUid(),
            'active_master_uid' => $this->getActiveMasterUid(),
            'epoch' => $this->getEpoch(),
            'revision' => $this->getRevision(),
            'content_hash' => $this->getContentHash(),
            'failover_mode' => $this->getFailoverMode(),
            'state' => $this->getState(),
            'updated_at' => $this->getUpdatedAt(),
        ];
    }
}
