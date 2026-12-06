<?php

declare(strict_types=1);

namespace OCA\MeshFederation\Listener;

use OCA\MeshFederation\Db\ResourceMapper;
use OCA\MeshFederation\Service\ReplicationService;
use OCA\MeshFederation\Service\TopologyService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\File;

/**
 * Cleans up federated resources from mf_resources (and peers) when the source file is deleted in Nextcloud Files.
 *
 * @implements IEventListener<BeforeNodeDeletedEvent>
 */
class NextcloudFileListener implements IEventListener {
    public function __construct(
        private ResourceMapper $resourceMapper,
        private TopologyService $topology,
        private ReplicationService $replication,
    ) {}

    public function handle(Event $event): void {
        if (!($event instanceof BeforeNodeDeletedEvent)) {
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
            $localNode = $this->topology->getLocalNode();
            if ($resource->getOriginNodeUid() === $localNode->getNodeUid()) {
                $this->replication->deleteResource($resource->getResourceUid(), $resource->getOwnerUser(), true);
            }
        } catch (\Throwable) {
            // Never block standard file deletion
        }
    }
}
