<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Controller;

use OCA\MeshFederation\AppInfo\Application;
use OCA\MeshFederation\Db\ResourceMapper;
use OCA\MeshFederation\Service\CryptoService;
use OCA\MeshFederation\Service\OnlyofficeService;
use OCA\MeshFederation\Service\StorageService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IRequest;

class OnlyofficeController extends Controller {
    public function __construct(
        IRequest $request,
        private CryptoService $crypto,
        private StorageService $storage,
        private OnlyofficeService $onlyoffice,
        private ResourceMapper $resourceMapper,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function download(string $resourceUid): StreamResponse|DataDownloadResponse|DataResponse {
        $token = (string)$this->request->getParam('token', '');
        if (!$this->crypto->verifyDownloadToken($token, $resourceUid)) {
            return new DataResponse(['error' => 'Invalid download token'], Http::STATUS_FORBIDDEN);
        }

        $resource = $this->resourceMapper->findByUid($resourceUid);
        if ($resource === null) {
            return new DataResponse(['error' => 'Resource not found'], Http::STATUS_NOT_FOUND);
        }

        return $this->storage->buildDownloadResponse($resource->getOwnerUser(), $resource->getLocalPath(), $resource->getLocalFileId());
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function callback(string $resourceUid): DataResponse {
        $raw = file_get_contents('php://input');
        $payload = json_decode($raw ?: '{}', true);
        if (!is_array($payload)) {
            $payload = $this->request->getParams();
        }
        $authHeader = (string)$this->request->getHeader('Authorization');
        if ($authHeader === '') {
            $authHeader = (string)$this->request->getHeader('AuthorizationJwt');
        }

        try {
            $result = $this->onlyoffice->handleCallback($resourceUid, $payload, $authHeader);
            return new DataResponse($result);
        } catch (\Throwable $e) {
            return new DataResponse(['error' => 1, 'message' => $e->getMessage()], Http::STATUS_OK);
        }
    }
}
