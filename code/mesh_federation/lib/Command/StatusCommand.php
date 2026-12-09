<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Command;

use OCA\MeshFederation\Db\Resource;
use OCA\MeshFederation\Db\ResourceMapper;
use OCA\MeshFederation\Service\TopologyService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class StatusCommand extends Command {
    public function __construct(
        private TopologyService $topology,
        private ResourceMapper $resourceMapper,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('mesh:status')
            ->setDescription('Show Mesh Federation local node, peer links, and resources');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $snap = $this->topology->getTopologySnapshot();
        $snap['resources'] = array_map(
            static fn (Resource $r) => $r->toArray(),
            $this->resourceMapper->findAll()
        );
        $output->writeln((string)json_encode($snap, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return Command::SUCCESS;
    }
}
