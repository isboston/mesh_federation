<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Command;

use OCA\MeshFederation\Db\ResourceMapper;
use OCA\MeshFederation\Service\FailoverService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class FailoverCommand extends Command {
    public function __construct(
        private ResourceMapper $resourceMapper,
        private FailoverService $failover,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('mesh:failover')
            ->setDescription('Attempt or force Master failover for a federated resource')
            ->addArgument('resourceUid', InputArgument::REQUIRED, 'Resource UID')
            ->addOption('force-local', null, InputOption::VALUE_NONE, 'Force local node promotion to Master');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $uid = (string)$input->getArgument('resourceUid');
        $forceLocal = (bool)$input->getOption('force-local');

        $resource = $this->resourceMapper->findByUid($uid);
        if ($resource === null) {
            $output->writeln('<error>Resource not found: ' . $uid . '</error>');
            return Command::FAILURE;
        }

        $res = $this->failover->attemptFailover($resource, 'occ-admin', $forceLocal);
        $output->writeln((string)json_encode($res, JSON_PRETTY_PRINT));
        return Command::SUCCESS;
    }
}
