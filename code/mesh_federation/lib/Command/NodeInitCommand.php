<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Command;

use OCA\MeshFederation\Service\CryptoService;
use OCA\MeshFederation\Service\TopologyService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class NodeInitCommand extends Command {
    public function __construct(
        private TopologyService $topology,
        private CryptoService $crypto,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('mesh:node:init')
            ->setDescription('Initialize local Mesh Federation node identity and OnlyOffice DS settings')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Display name of this node')
            ->addOption('base-url', null, InputOption::VALUE_REQUIRED, 'Public/reachable base URL of this Nextcloud')
            ->addOption('ds-public-url', null, InputOption::VALUE_REQUIRED, 'Public URL of this node OnlyOffice DocumentServer')
            ->addOption('ds-internal-url', null, InputOption::VALUE_OPTIONAL, 'Internal URL of this node OnlyOffice DocumentServer', '')
            ->addOption('ds-jwt-secret', null, InputOption::VALUE_OPTIONAL, 'OnlyOffice DocumentServer JWT secret', '')
            ->addOption('ds-jwt-enabled', null, InputOption::VALUE_OPTIONAL, 'Enable or disable OnlyOffice DS JWT (1/0/true/false)', '')
            ->addOption('allow-insecure-tls', null, InputOption::VALUE_OPTIONAL, 'Allow self-signed HTTPS certificates for S2S/DS (1/0/true/false)', '')
            ->addOption('bootstrap-token', null, InputOption::VALUE_OPTIONAL, 'Optional fixed bootstrap token for automation', '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $name = (string)$input->getOption('name');
        $baseUrl = (string)$input->getOption('base-url');
        $dsPublic = (string)$input->getOption('ds-public-url');
        $dsInternal = (string)$input->getOption('ds-internal-url');
        $jwtSecret = (string)$input->getOption('ds-jwt-secret');
        $jwtEnabledRaw = strtolower(trim((string)$input->getOption('ds-jwt-enabled')));
        $insecureTlsRaw = strtolower(trim((string)$input->getOption('allow-insecure-tls')));
        $bootstrapToken = (string)$input->getOption('bootstrap-token');

        if ($name === '' || $baseUrl === '' || $dsPublic === '') {
            $output->writeln('<error>--name, --base-url, and --ds-public-url are required.</error>');
            return Command::FAILURE;
        }

        $jwtEnabled = $jwtEnabledRaw !== '' ? in_array($jwtEnabledRaw, ['1', 'true', 'yes', 'on'], true) : null;
        $allowInsecureTls = $insecureTlsRaw !== '' ? in_array($insecureTlsRaw, ['1', 'true', 'yes', 'on'], true) : null;

        if ($bootstrapToken !== '') {
            $this->crypto->setBootstrapToken($bootstrapToken);
        }

        $node = $this->topology->initLocalNode($name, $baseUrl, $dsPublic, $dsInternal, $jwtSecret, $jwtEnabled, $allowInsecureTls);
        $token = $this->crypto->getOrCreateBootstrapToken();

        $output->writeln(json_encode([
            'node' => $node->toPublicArray(),
            'ds_jwt_enabled' => $this->crypto->isDsJwtEnabled(),
            'allow_insecure_tls' => $this->crypto->isAllowInsecureTls(),
            'bootstrap_token' => $token,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }
}
