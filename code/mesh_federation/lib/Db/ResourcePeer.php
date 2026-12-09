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
 * @method string getNodeUid()
 * @method void setNodeUid(string $nodeUid)
 * @method int getPriority()
 * @method void setPriority(int $priority)
 * @method int getSyncedEpoch()
 * @method void setSyncedEpoch(int $syncedEpoch)
 * @method int getSyncedRevision()
 * @method void setSyncedRevision(int $syncedRevision)
 * @method string getSyncedHash()
 * @method void setSyncedHash(string $syncedHash)
 * @method int getLastSyncAt()
 * @method void setLastSyncAt(int $lastSyncAt)
 */
class ResourcePeer extends Entity {
    protected ?string $resourceUid = null;
    protected ?string $nodeUid = null;
    protected ?int $priority = null;
    protected ?int $syncedEpoch = null;
    protected ?int $syncedRevision = null;
    protected ?string $syncedHash = null;
    protected ?int $lastSyncAt = null;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('priority', 'integer');
        $this->addType('syncedEpoch', 'integer');
        $this->addType('syncedRevision', 'integer');
        $this->addType('lastSyncAt', 'integer');
    }

    public function toArray(): array {
        return [
            'node_uid' => $this->getNodeUid(),
            'priority' => $this->getPriority(),
            'synced_epoch' => $this->getSyncedEpoch(),
            'synced_revision' => $this->getSyncedRevision(),
            'synced_hash' => $this->getSyncedHash(),
            'last_sync_at' => $this->getLastSyncAt(),
        ];
    }
}
