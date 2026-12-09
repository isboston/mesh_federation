<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Command;

use OCA\MeshFederation\Service\TopologyService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ConfigCheckCommand extends Command {
    public function __construct(
        private TopologyService $topology,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('mesh:config:check')
            ->setDescription('Verify and update required Nextcloud config.php settings for Mesh Federation')
            ->addOption('offline', null, InputOption::VALUE_NONE, 'Set has_internet_connection=false for air-gapped networks')
            ->addOption('online', null, InputOption::VALUE_NONE, 'Set has_internet_connection=true');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $offlineMode = null;
        if ($input->getOption('offline')) {
            $offlineMode = true;
        } elseif ($input->getOption('online')) {
            $offlineMode = false;
        }

        $result = $this->topology->ensureSystemConfig($offlineMode);
        $output->writeln((string)json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return Command::SUCCESS;
    }
}
