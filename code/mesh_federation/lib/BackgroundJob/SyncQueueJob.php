<?php

declare(strict_types=1);

namespace OCA\MeshFederation\BackgroundJob;

use OCA\MeshFederation\Service\ReplicationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

class SyncQueueJob extends TimedJob {
    public function __construct(
        ITimeFactory $time,
        private ReplicationService $replication,
    ) {
        parent::__construct($time);
        $this->setInterval(60);
    }

    protected function run(mixed $argument): void {
        $this->replication->processReplicationQueue(100);
    }
}
