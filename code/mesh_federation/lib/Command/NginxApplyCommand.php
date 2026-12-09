<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Command;

use OCA\MeshFederation\Service\NginxApplyService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class NginxApplyCommand extends Command {
    public function __construct(
        private NginxApplyService $nginxApply,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('mesh:nginx:apply')
            ->setDescription('Stage and apply the Nginx proxy config via the privileged helper (sudo)')
            ->addOption('status', null, InputOption::VALUE_NONE, 'Show helper availability and last apply result instead of applying');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        if ($input->getOption('status')) {
            $output->writeln((string)json_encode($this->nginxApply->status(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return Command::SUCCESS;
        }
        $result = $this->nginxApply->apply();
        $output->writeln((string)json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return !empty($result['ok']) ? Command::SUCCESS : Command::FAILURE;
    }
}