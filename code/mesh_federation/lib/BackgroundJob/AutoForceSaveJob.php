<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\BackgroundJob;

use OCA\MeshFederation\Db\NodeMapper;
use OCA\MeshFederation\Db\Resource;
use OCA\MeshFederation\Db\ResourceMapper;
use OCA\MeshFederation\Service\OnlyofficeService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

class AutoForceSaveJob extends TimedJob {
    public function __construct(
        ITimeFactory $time,
        private NodeMapper $nodeMapper,
        private ResourceMapper $resourceMapper,
        private OnlyofficeService $onlyoffice,
    ) {
        parent::__construct($time);
        $this->setInterval(180);
    }

    protected function run(mixed $argument): void {
        $local = $this->nodeMapper->findLocal();
        if ($local === null) {
            return;
        }

        foreach ($this->resourceMapper->findAll() as $res) {
            if ($res->getActiveMasterUid() !== $local->getNodeUid()) {
                continue;
            }
            if ($res->getState() !== Resource::STATE_EDITING) {
                continue;
            }
            if (!OnlyofficeService::isOnlyofficeSupported($res->getFileName())) {
                continue;
            }
            try {
                $this->onlyoffice->triggerForceSave($res->getResourceUid());
            } catch (\Throwable) {
                // Ignore if session already closed
            }
        }
    }
}
