<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Command;

use OCA\MeshFederation\Service\ReplicationService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class SyncCommand extends Command {
    public function __construct(
        private ReplicationService $replication,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('mesh:sync')
            ->setDescription('Process pending Mesh Federation replication queue immediately');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $stats = $this->replication->processReplicationQueue(100);
        $this->replication->syncLocalSharesForAllResources();
        $output->writeln((string)json_encode($stats, JSON_PRETTY_PRINT));
        return Command::SUCCESS;
    }
}
