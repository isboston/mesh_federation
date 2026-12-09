<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Command;

use OCA\MeshFederation\Service\NginxConfigService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class NginxConfigCommand extends Command {
    public function __construct(
        private NginxConfigService $nginxConfig,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('mesh:nginx:config')
            ->setDescription('Print Nginx reverse-proxy configuration snippet for peer DocumentServers')
            ->addOption('maps', null, InputOption::VALUE_NONE, 'Print only http{}-level map and upstream blocks (mf-maps.conf)')
            ->addOption('locations', null, InputOption::VALUE_NONE, 'Print only server{}-level location blocks (mf-locations.inc)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        if ($input->getOption('maps')) {
            $output->write($this->nginxConfig->generateMapsContent());
            return Command::SUCCESS;
        }
        if ($input->getOption('locations')) {
            $output->write($this->nginxConfig->generateLocationsContent());
            return Command::SUCCESS;
        }
        $output->write($this->nginxConfig->generateProxySnippet());
        return Command::SUCCESS;
    }
}
