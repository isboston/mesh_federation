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
 * @method string getPrincipalType()
 * @method void setPrincipalType(string $principalType)
 * @method string getPrincipalId()
 * @method void setPrincipalId(string $principalId)
 * @method int getPermissions()
 * @method void setPermissions(int $permissions)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Share extends Entity {
    public const PERM_READ = 1;
    public const PERM_WRITE = 2;
    public const PERM_RESHARE = 4;
    public const PERM_ADMIN = 8;
    public const PERM_ALL = 15;

    protected ?string $resourceUid = null;
    protected ?string $targetNodeUid = null;
    protected ?string $principalType = null;
    protected ?string $principalId = null;
    protected ?int $permissions = null;
    protected ?int $createdAt = null;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('permissions', 'integer');
        $this->addType('createdAt', 'integer');
    }

    public function canRead(): bool {
        $perms = (int)($this->getPermissions() ?? 0);
        return ($perms & self::PERM_READ) === self::PERM_READ;
    }

    public function canWrite(): bool {
        $perms = (int)($this->getPermissions() ?? 0);
        return ($perms & self::PERM_WRITE) === self::PERM_WRITE;
    }

    public function toArray(): array {
        return [
            'id' => $this->getId(),
            'resource_uid' => $this->getResourceUid(),
            'target_node_uid' => $this->getTargetNodeUid(),
            'principal_type' => $this->getPrincipalType(),
            'principal_id' => $this->getPrincipalId(),
            'permissions' => $this->getPermissions(),
            'created_at' => $this->getCreatedAt(),
        ];
    }
}
