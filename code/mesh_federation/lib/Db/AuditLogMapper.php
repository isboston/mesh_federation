<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/**
 * @extends QBMapper<AuditEntry>
 */
class AuditLogMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'mf_audit_log', AuditEntry::class);
    }

    /**
     * @return AuditEntry[]
     */
    public function findByResource(string $resourceUid, int $limit = 100): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('resource_uid', $qb->createNamedParameter($resourceUid)))
            ->orderBy('created_at', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setMaxResults($limit);
        return $this->findEntities($qb);
    }

    public function append(string $resourceUid, string $eventType, string $actorNodeUid, string $actorUser, array $details = []): void {
        $entry = new AuditEntry();
        $entry->setResourceUid($resourceUid);
        $entry->setEventType($eventType);
        $entry->setActorNodeUid($actorNodeUid);
        $entry->setActorUser($actorUser);
        $entry->setDetailsJson((string)json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $entry->setCreatedAt(time());
        $this->insert($entry);
    }
}
