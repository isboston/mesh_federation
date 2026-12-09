<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Listener;

use OCA\MeshFederation\Db\ResourceMapper;
use OCA\MeshFederation\Service\ReplicationService;
use OCA\MeshFederation\Service\TopologyService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;

/**
 * Syncs source file deletions and direct local file updates in Nextcloud Files with Mesh Federation.
 *
 * @implements IEventListener<BeforeNodeDeletedEvent|NodeWrittenEvent>
 */
class NextcloudFileListener implements IEventListener {
    public function __construct(
        private ResourceMapper $resourceMapper,
        private TopologyService $topology,
        private ReplicationService $replication,
    ) {}

    public function handle(Event $event): void {
        if ($event instanceof NodeWrittenEvent && ReplicationService::isSuppressingFileWriteEvents()) {
            return;
        }
        if (!($event instanceof BeforeNodeDeletedEvent) && !($event instanceof NodeWrittenEvent)) {
            return;
        }

        $node = $event->getNode();
        if (!($node instanceof File)) {
            return;
        }
        $path = $node->getPath();
        if (str_contains($path, '/files_trashbin/') || str_contains($path, '/files_versions/')) {
            return;
        }

        $fileId = (int)$node->getId();
        if ($fileId <= 0) {
            return;
        }

        $resource = $this->resourceMapper->findByLocalFileId($fileId);
        if ($resource === null) {
            return;
        }

        try {
            if ($event instanceof BeforeNodeDeletedEvent) {
                $localNode = $this->topology->getLocalNode();
                if ($resource->getOriginNodeUid() === $localNode->getNodeUid()) {
                    $this->replication->deleteResource($resource->getResourceUid(), $resource->getOwnerUser(), true);
                }
            } else {
                $this->replication->handleLocalFileUpdated($resource, $node);
            }
        } catch (\Throwable) {
            // Never block standard Nextcloud file operations
        }
    }
}
