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
 * @method string getTargetNodeUid()
 * @method void setTargetNodeUid(string $targetNodeUid)
 * @method int getEpoch()
 * @method void setEpoch(int $epoch)
 * @method int getRevision()
 * @method void setRevision(int $revision)
 * @method int getAttempts()
 * @method void setAttempts(int $attempts)
 * @method int getNextRetryAt()
 * @method void setNextRetryAt(int $nextRetryAt)
 * @method string getLastError()
 * @method void setLastError(string $lastError)
 */
class SyncQueueItem extends Entity {
    protected ?string $resourceUid = null;
    protected ?string $targetNodeUid = null;
    protected ?int $epoch = null;
    protected ?int $revision = null;
    protected ?int $attempts = null;
    protected ?int $nextRetryAt = null;
    protected ?string $lastError = null;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('epoch', 'integer');
        $this->addType('revision', 'integer');
        $this->addType('attempts', 'integer');
        $this->addType('nextRetryAt', 'integer');
    }
}
