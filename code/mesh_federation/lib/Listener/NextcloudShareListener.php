<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Listener;

use OCA\MeshFederation\Db\ResourceMapper;
use OCA\MeshFederation\Db\Share;
use OCA\MeshFederation\Service\ReplicationService;
use OCA\MeshFederation\Service\TopologyService;
use OCP\Constants;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Share\Events\ShareCreatedEvent;
use OCP\Share\Events\ShareDeletedEvent;
use OCP\Share\IShare;

/**
 * Syncs standard Nextcloud local user/group shares on federated files into mf_shares and peers.
 *
 * @implements IEventListener<Event>
 */
class NextcloudShareListener implements IEventListener {
    public function __construct(
        private ResourceMapper $resourceMapper,
        private TopologyService $topology,
        private ReplicationService $replication,
    ) {}

    public function handle(Event $event): void {
        if (ReplicationService::isSyncingLocalShares()) {
            return;
        }
        if (!($event instanceof ShareCreatedEvent) && !($event instanceof ShareDeletedEvent)) {
            return;
        }

        $share = $event->getShare();
        $shareType = $share->getShareType();
        if ($shareType !== IShare::TYPE_USER && $shareType !== IShare::TYPE_GROUP) {
            return;
        }

        $principalId = (string)$share->getSharedWith();
        if ($principalId === '') {
            return;
        }
        $principalType = $shareType === IShare::TYPE_GROUP ? 'group' : 'user';

        $fileId = 0;
        try {
            $node = $share->getNode();
            $fileId = (int)$node->getId();
        } catch (\Throwable) {
            return;
        }
        if ($fileId <= 0) {
            return;
        }

        $resource = $this->resourceMapper->findByLocalFileId($fileId);
        if ($resource === null) {
            return;
        }

        try {
            $localNode = $this->topology->getLocalNode();
            $actor = (string)($share->getSharedBy() ?: $resource->getOwnerUser());

            if ($event instanceof ShareCreatedEvent) {
                $ncPerms = $share->getPermissions();
                $meshPerms = Share::PERM_READ;
                if (($ncPerms & Constants::PERMISSION_UPDATE) !== 0) {
                    $meshPerms |= Share::PERM_WRITE;
                }
                $this->replication->shareWithPeer(
                    $resource->getResourceUid(),
                    $actor,
                    $localNode->getNodeUid(),
                    $principalType,
                    $principalId,
                    $meshPerms
                );
            } elseif ($event instanceof ShareDeletedEvent) {
                $this->replication->unshareResource(
                    $resource->getResourceUid(),
                    $actor,
                    $localNode->getNodeUid(),
                    $principalType,
                    $principalId,
                    true
                );
            }
        } catch (\Throwable) {
            // Never break standard Nextcloud share operations if S2S peer propagation fails
        }
    }
}
