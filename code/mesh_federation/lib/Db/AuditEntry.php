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
 * @method string getEventType()
 * @method void setEventType(string $eventType)
 * @method string getActorNodeUid()
 * @method void setActorNodeUid(string $actorNodeUid)
 * @method string getActorUser()
 * @method void setActorUser(string $actorUser)
 * @method string getDetailsJson()
 * @method void setDetailsJson(string $detailsJson)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class AuditEntry extends Entity {
    protected ?string $resourceUid = null;
    protected ?string $eventType = null;
    protected ?string $actorNodeUid = null;
    protected ?string $actorUser = null;
    protected ?string $detailsJson = null;
    protected ?int $createdAt = null;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('createdAt', 'integer');
    }

    public function toArray(): array {
        $details = json_decode($this->getDetailsJson() ?? '{}', true);
        return [
            'id' => $this->getId(),
            'resource_uid' => $this->getResourceUid(),
            'event_type' => $this->getEventType(),
            'actor_node_uid' => $this->getActorNodeUid(),
            'actor_user' => $this->getActorUser(),
            'details' => is_array($details) ? $details : [],
            'created_at' => $this->getCreatedAt(),
        ];
    }
}
