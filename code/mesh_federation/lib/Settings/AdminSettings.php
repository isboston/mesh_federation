<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Settings;

use OCA\MeshFederation\AppInfo\Application;
use OCA\MeshFederation\Service\NginxConfigService;
use OCA\MeshFederation\Service\TopologyService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Settings\ISettings;

class AdminSettings implements ISettings {
    public function __construct(
        private TopologyService $topology,
        private NginxConfigService $nginxConfig,
    ) {}

    public function getForm(): TemplateResponse {
        return new TemplateResponse(Application::APP_ID, 'admin', [
            'snapshot' => $this->topology->getTopologySnapshot(),
            'nginxSnippet' => $this->nginxConfig->generateProxySnippet(),
        ]);
    }

    public function getSection(): string {
        return 'sharing';
    }

    public function getPriority(): int {
        return 60;
    }
}
