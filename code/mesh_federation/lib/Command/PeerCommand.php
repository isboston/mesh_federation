<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Command;

use OCA\MeshFederation\Db\Link;
use OCA\MeshFederation\Service\TopologyService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class PeerCommand extends Command {
    public function __construct(
        private TopologyService $topology,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('mesh:peer:add')
            ->setDescription('Connect this node to a remote Mesh Federation peer via bootstrap handshake')
            ->addOption('url', null, InputOption::VALUE_REQUIRED, 'Base URL of the remote Nextcloud peer')
            ->addOption('token', null, InputOption::VALUE_REQUIRED, 'Bootstrap token of the remote peer')
            ->addOption('mode', null, InputOption::VALUE_OPTIONAL, 'Connection mode: proxy or direct', Link::MODE_PROXY)
            ->addOption('groups', null, InputOption::VALUE_OPTIONAL, 'Comma-separated allowed groups for discovery', '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $url = (string)$input->getOption('url');
        $token = (string)$input->getOption('token');
        $mode = (string)$input->getOption('mode');
        $groupsRaw = (string)$input->getOption('groups');
        $groups = $groupsRaw !== '' ? array_values(array_filter(array_map('trim', explode(',', $groupsRaw)))) : [];

        if ($url === '' || $token === '') {
            $output->writeln('<error>--url and --token are required.</error>');
            return Command::FAILURE;
        }

        $res = $this->topology->addPeerByHandshake($url, $token, $mode, true, $groups);
        $output->writeln(json_encode([
            'node' => $res['node']->toPublicArray(),
            'link' => $res['link']->toArray(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }
}
