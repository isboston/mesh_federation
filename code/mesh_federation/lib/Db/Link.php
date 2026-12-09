<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getPeerNodeUid()
 * @method void setPeerNodeUid(string $peerNodeUid)
 * @method string getConnectionMode()
 * @method void setConnectionMode(string $connectionMode)
 * @method string getProxyPathPrefix()
 * @method void setProxyPathPrefix(string $proxyPathPrefix)
 * @method bool getAllowDiscovery()
 * @method void setAllowDiscovery(bool $allowDiscovery)
 * @method string getAllowedGroups()
 * @method void setAllowedGroups(string $allowedGroups)
 * @method int getLatencyMs()
 * @method void setLatencyMs(int $latencyMs)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class Link extends Entity {
    public const MODE_PROXY = 'proxy';
    public const MODE_DIRECT = 'direct';

    protected ?string $peerNodeUid = null;
    protected ?string $connectionMode = null;
    protected ?string $proxyPathPrefix = null;
    protected ?bool $allowDiscovery = null;
    protected ?string $allowedGroups = null;
    protected ?int $latencyMs = null;
    protected ?string $status = null;
    protected ?int $updatedAt = null;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('allowDiscovery', 'boolean');
        $this->addType('latencyMs', 'integer');
        $this->addType('updatedAt', 'integer');
    }

    public function getAllowedGroupsList(): array {
        $decoded = json_decode($this->getAllowedGroups() ?? '[]', true);
        return is_array($decoded) ? $decoded : [];
    }

    public function toArray(): array {
        return [
            'peer_node_uid' => $this->getPeerNodeUid(),
            'connection_mode' => $this->getConnectionMode(),
            'proxy_path_prefix' => $this->getProxyPathPrefix(),
            'allow_discovery' => (bool)$this->getAllowDiscovery(),
            'allowed_groups' => $this->getAllowedGroupsList(),
            'latency_ms' => $this->getLatencyMs(),
            'status' => $this->getStatus(),
            'updated_at' => $this->getUpdatedAt(),
        ];
    }
}
