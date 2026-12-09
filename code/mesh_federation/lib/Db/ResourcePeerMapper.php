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
 * @extends QBMapper<ResourcePeer>
 */
class ResourcePeerMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'mf_res_peers', ResourcePeer::class);
    }

    /**
     * @return ResourcePeer[]
     */
    public function findByResource(string $resourceUid): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('resource_uid', $qb->createNamedParameter($resourceUid)))
            ->orderBy('priority', 'ASC')
            ->addOrderBy('node_uid', 'ASC');
        return $this->findEntities($qb);
    }

    public function findOne(string $resourceUid, string $nodeUid): ?ResourcePeer {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('resource_uid', $qb->createNamedParameter($resourceUid)))
            ->andWhere($qb->expr()->eq('node_uid', $qb->createNamedParameter($nodeUid)))
            ->setMaxResults(1);
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }
}
