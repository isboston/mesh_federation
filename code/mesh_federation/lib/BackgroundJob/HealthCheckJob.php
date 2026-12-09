<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\BackgroundJob;

use OCA\MeshFederation\Db\NodeMapper;
use OCA\MeshFederation\Service\TopologyService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

class HealthCheckJob extends TimedJob {
    public function __construct(
        ITimeFactory $time,
        private NodeMapper $nodeMapper,
        private TopologyService $topology,
    ) {
        parent::__construct($time);
        $this->setInterval(120);
    }

    protected function run(mixed $argument): void {
        if ($this->nodeMapper->findLocal() === null) {
            return;
        }
        foreach ($this->nodeMapper->findPeers() as $peer) {
            $this->topology->probePeer($peer->getNodeUid());
        }
    }
}
