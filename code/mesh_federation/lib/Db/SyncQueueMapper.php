<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/**
 * @extends QBMapper<SyncQueueItem>
 */
class SyncQueueMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'mf_sync_queue', SyncQueueItem::class);
    }

    public function findByTarget(string $resourceUid, string $targetNodeUid): ?SyncQueueItem {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('resource_uid', $qb->createNamedParameter($resourceUid)))
            ->andWhere($qb->expr()->eq('target_node_uid', $qb->createNamedParameter($targetNodeUid)))
            ->setMaxResults(1);
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    /**
     * @return SyncQueueItem[]
     */
    public function findDue(int $now, int $limit = 50): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->lte('next_retry_at', $qb->createNamedParameter($now, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->orderBy('next_retry_at', 'ASC')
            ->setMaxResults($limit);
        return $this->findEntities($qb);
    }
}
