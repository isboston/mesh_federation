<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getNodeUid()
 * @method void setNodeUid(string $nodeUid)
 * @method string getDisplayName()
 * @method void setDisplayName(string $displayName)
 * @method string getBaseUrl()
 * @method void setBaseUrl(string $baseUrl)
 * @method string getDsPublicUrl()
 * @method void setDsPublicUrl(string $dsPublicUrl)
 * @method string getDsInternalUrl()
 * @method void setDsInternalUrl(string $dsInternalUrl)
 * @method string getPublicKey()
 * @method void setPublicKey(string $publicKey)
 * @method bool getIsLocal()
 * @method void setIsLocal(bool $isLocal)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method int getLastSeenAt()
 * @method void setLastSeenAt(int $lastSeenAt)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Node extends Entity {
    protected ?string $nodeUid = null;
    protected ?string $displayName = null;
    protected ?string $baseUrl = null;
    protected ?string $dsPublicUrl = null;
    protected ?string $dsInternalUrl = null;
    protected ?string $publicKey = null;
    protected ?bool $isLocal = null;
    protected ?string $status = null;
    protected ?int $lastSeenAt = null;
    protected ?int $createdAt = null;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('isLocal', 'boolean');
        $this->addType('lastSeenAt', 'integer');
        $this->addType('createdAt', 'integer');
    }

    public function toPublicArray(): array {
        return [
            'node_uid' => $this->getNodeUid(),
            'display_name' => $this->getDisplayName(),
            'base_url' => $this->getBaseUrl(),
            'ds_public_url' => $this->getDsPublicUrl(),
            'ds_internal_url' => $this->getDsInternalUrl(),
            'public_key' => $this->getPublicKey() ?? '',
            'is_local' => (bool)$this->getIsLocal(),
            'status' => $this->getStatus(),
            'last_seen_at' => $this->getLastSeenAt(),
        ];
    }
}
