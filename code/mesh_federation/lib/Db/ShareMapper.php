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
 * @extends QBMapper<Share>
 */
class ShareMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'mf_shares', Share::class);
    }

    /**
     * @return Share[]
     */
    public function findByResource(string $resourceUid): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('resource_uid', $qb->createNamedParameter($resourceUid)))
            ->orderBy('id', 'ASC');
        return $this->findEntities($qb);
    }

    /**
     * @return Share[]
     */
    public function findForPrincipal(string $resourceUid, string $nodeUid, string $userId, array $groupIds): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('resource_uid', $qb->createNamedParameter($resourceUid)))
            ->andWhere($qb->expr()->eq('target_node_uid', $qb->createNamedParameter($nodeUid)));

        $or = $qb->expr()->orX(
            $qb->expr()->andX(
                $qb->expr()->eq('principal_type', $qb->createNamedParameter('user')),
                $qb->expr()->eq('principal_id', $qb->createNamedParameter($userId))
            )
        );
        if (!empty($groupIds)) {
            $or->add(
                $qb->expr()->andX(
                    $qb->expr()->eq('principal_type', $qb->createNamedParameter('group')),
                    $qb->expr()->in('principal_id', $qb->createNamedParameter($groupIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY))
                )
            );
        }
        $qb->andWhere($or);
        return $this->findEntities($qb);
    }

    public function findById(int $id): ?Share {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    public function findExact(string $resourceUid, string $targetNodeUid, string $principalType, string $principalId): ?Share {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('resource_uid', $qb->createNamedParameter($resourceUid)))
            ->andWhere($qb->expr()->eq('target_node_uid', $qb->createNamedParameter($targetNodeUid)))
            ->andWhere($qb->expr()->eq('principal_type', $qb->createNamedParameter($principalType)))
            ->andWhere($qb->expr()->eq('principal_id', $qb->createNamedParameter($principalId)))
            ->setMaxResults(1);
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }
}
