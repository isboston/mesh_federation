<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Controller;

use OCA\MeshFederation\AppInfo\Application;
use OCA\MeshFederation\Service\TopologyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IUserSession;

class PageController extends Controller {
    public function __construct(
        IRequest $request,
        private IUserSession $userSession,
        private TopologyService $topology,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    #[NoCSRFRequired]
    public function index(): TemplateResponse {
        $user = $this->userSession->getUser();
        $response = new TemplateResponse(Application::APP_ID, 'main', [
            'userId' => $user?->getUID() ?? '',
            'isAdmin' => $user !== null && \OC::$server->getGroupManager()->isAdmin($user->getUID()),
        ]);
        return $response;
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function editor(string $resourceUid): TemplateResponse {
        $user = $this->userSession->getUser();
        $isAdmin = $user !== null && \OC::$server->getGroupManager()->isAdmin($user->getUID());
        $response = new TemplateResponse(Application::APP_ID, 'editor', [
            'resourceUid' => $resourceUid,
            'isAdmin' => $isAdmin,
        ]);

        // Allow loading OnlyOffice DocumentServer JS API & iframe from local proxy or peer DS URLs
        $csp = new ContentSecurityPolicy();
        $csp->addAllowedScriptDomain('*');
        $csp->addAllowedFrameDomain('*');
        $csp->addAllowedConnectDomain('*');
        $csp->addAllowedStyleDomain('*');
        $response->setContentSecurityPolicy($csp);

        return $response;
    }
}
