<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Controller;

use OCA\MeshFederation\AppInfo\Application;
use OCA\MeshFederation\Db\Link;
use OCA\MeshFederation\Db\LinkMapper;
use OCA\MeshFederation\Db\NodeMapper;
use OCA\MeshFederation\Service\NginxApplyService;
use OCA\MeshFederation\Service\NginxConfigService;
use OCA\MeshFederation\Service\TopologyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;

class AdminApiController extends Controller {
    public function __construct(
        IRequest $request,
        private TopologyService $topology,
        private NginxConfigService $nginxConfig,
        private NginxApplyService $nginxApply,
        private NodeMapper $nodeMapper,
        private LinkMapper $linkMapper,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    public function getTopology(): DataResponse {
        return new DataResponse($this->topology->getTopologySnapshot());
    }

    public function checkSystemConfig(): DataResponse {
        $data = $this->request->getParams();
        $offlineMode = array_key_exists('offline_mode', $data) && $data['offline_mode'] !== null
            ? (bool)$data['offline_mode']
            : null;
        $report = $this->topology->ensureSystemConfig($offlineMode);
        return new DataResponse([
            'report' => $report,
            'system_config' => $this->topology->getSystemConfigStatus(),
        ]);
    }

    public function initLocalNode(): DataResponse {
        $data = $this->request->getParams();
        $displayName = trim((string)($data['display_name'] ?? ''));
        $baseUrl = trim((string)($data['base_url'] ?? ''));
        $dsPublicUrl = trim((string)($data['ds_public_url'] ?? ''));
        $dsInternalUrl = trim((string)($data['ds_internal_url'] ?? ''));
        $dsJwtSecret = (string)($data['ds_jwt_secret'] ?? '');
        $dsJwtEnabled = array_key_exists('ds_jwt_enabled', $data) ? (bool)$data['ds_jwt_enabled'] : null;
        $allowInsecureTls = array_key_exists('allow_insecure_tls', $data) ? (bool)$data['allow_insecure_tls'] : null;

        if ($displayName === '' || $baseUrl === '' || $dsPublicUrl === '') {
            return new DataResponse(['error' => 'display_name, base_url, and ds_public_url are required'], Http::STATUS_BAD_REQUEST);
        }

        $node = $this->topology->initLocalNode(
            $displayName,
            $baseUrl,
            $dsPublicUrl,
            $dsInternalUrl,
            $dsJwtSecret,
            $dsJwtEnabled,
            $allowInsecureTls
        );
        $snapshot = $this->topology->getTopologySnapshot();
        $snapshot['nginx_apply'] = $this->nginxApply->applyIfAvailable();
        return new DataResponse($snapshot);
    }

    public function addPeer(): DataResponse {
        $data = $this->request->getParams();
        $baseUrl = trim((string)($data['base_url'] ?? ''));
        $token = trim((string)($data['bootstrap_token'] ?? ''));
        $mode = (string)($data['connection_mode'] ?? Link::MODE_PROXY);
        $allowDiscovery = (bool)($data['allow_discovery'] ?? true);
        $allowedGroups = is_array($data['allowed_groups'] ?? null) ? $data['allowed_groups'] : [];

        if ($baseUrl === '' || $token === '') {
            return new DataResponse(['error' => 'base_url and bootstrap_token are required'], Http::STATUS_BAD_REQUEST);
        }

        try {
            $res = $this->topology->addPeerByHandshake($baseUrl, $token, $mode, $allowDiscovery, $allowedGroups);
            return new DataResponse([
                'node' => $res['node']->toPublicArray(),
                'link' => $res['link']->toArray(),
                'nginx_apply' => $this->nginxApply->applyIfAvailable(),
            ]);
        } catch (\Throwable $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_GATEWAY);
        }
    }

    public function updatePeer(string $nodeUid): DataResponse {
        $data = $this->request->getParams();
        $link = $this->linkMapper->findByPeerUid($nodeUid);
        if ($link === null) {
            return new DataResponse(['error' => 'Peer link not found'], Http::STATUS_NOT_FOUND);
        }

        $mode = (string)($data['connection_mode'] ?? $link->getConnectionMode());
        $allowDiscovery = array_key_exists('allow_discovery', $data) ? (bool)$data['allow_discovery'] : $link->getAllowDiscovery();
        $allowedGroups = is_array($data['allowed_groups'] ?? null) ? $data['allowed_groups'] : $link->getAllowedGroupsList();

        $updated = $this->topology->upsertLink($nodeUid, $mode, $allowDiscovery, $allowedGroups, $link->getStatus());
        return new DataResponse(['link' => $updated->toArray(), 'nginx_apply' => $this->nginxApply->applyIfAvailable()]);
    }

    public function deletePeer(string $nodeUid): DataResponse {
        $node = $this->nodeMapper->findByUid($nodeUid);
        if ($node === null || $node->getIsLocal()) {
            return new DataResponse(['error' => 'Peer not found'], Http::STATUS_NOT_FOUND);
        }
        $link = $this->linkMapper->findByPeerUid($nodeUid);
        if ($link !== null) {
            $this->linkMapper->delete($link);
        }
        $this->nodeMapper->delete($node);
        return new DataResponse(['deleted' => $nodeUid, 'nginx_apply' => $this->nginxApply->applyIfAvailable()]);
    }

    public function probePeer(string $nodeUid): DataResponse {
        try {
            return new DataResponse($this->topology->probePeer($nodeUid));
        } catch (\Throwable $e) {
            return new DataResponse(['online' => false, 'error' => $e->getMessage()], Http::STATUS_BAD_GATEWAY);
        }
    }

    public function getNginxSnippet(): DataResponse {
        return new DataResponse([
            'nginx_config' => $this->nginxConfig->generateProxySnippet(),
            'apply_status' => $this->nginxApply->status(),
        ]);
    }

    public function applyNginxConfig(): DataResponse {
        $data = $this->request->getParams();
        $osUser = trim((string)($data['os_user'] ?? ''));
        $osPassword = (string)($data['os_password'] ?? '');

        if ($osUser !== '' || $osPassword !== '') {
            $result = $this->nginxApply->installAndApplyWithCredentials($osUser, $osPassword);
        } else {
            $result = $this->nginxApply->apply();
        }
        return new DataResponse($result, !empty($result['ok']) ? Http::STATUS_OK : Http::STATUS_BAD_GATEWAY);
    }

    public function listDocs(): DataResponse {
        $lang = strtolower(trim((string)$this->request->getParam('lang', 'en')));
        $baseDir = dirname(__DIR__, 2) . '/docs';
        $docsDir = ($lang === 'ru' && is_dir($baseDir . '/ru')) ? ($baseDir . '/ru') : $baseDir;
        if (!is_dir($docsDir)) {
            return new DataResponse(['docs' => []]);
        }
        $priorityOrder = [
            'user-guide.md' => 1,
            'infrastructure-checklist.md' => 2,
            'deployment-and-testing.md' => 3,
            'nextcloud-ubuntu-22.04-setup.md' => 4,
            'architecture-spec.md' => 5,
            'ha-federation-architecture.md' => 6,
            'onlyoffice-federation-problem-analysis.md' => 7,
        ];
        $docs = [];
        foreach (glob($docsDir . '/*.md') ?: [] as $filePath) {
            $name = basename($filePath);
            $raw = (string)file_get_contents($filePath);
            $title = $name;
            if (preg_match('/^#\s+(.+)$/m', $raw, $m)) {
                $title = trim($m[1]);
            }
            $docs[] = [
                'name' => $name,
                'title' => $title,
                'size' => filesize($filePath) ?: 0,
                'order' => $priorityOrder[$name] ?? 99,
            ];
        }
        usort($docs, static fn (array $a, array $b) => $a['order'] <=> $b['order']);
        return new DataResponse(['docs' => $docs, 'lang' => $lang]);
    }

    #[NoCSRFRequired]
    public function getDoc(string $name): Response {
        if (!preg_match('/^[a-zA-Z0-9._-]+\.md$/', $name)) {
            return new DataResponse(['error' => 'Invalid document name'], Http::STATUS_BAD_REQUEST);
        }
        $lang = strtolower(trim((string)$this->request->getParam('lang', 'en')));
        $baseDir = dirname(__DIR__, 2) . '/docs';
        $filePath = ($lang === 'ru' && is_file($baseDir . '/ru/' . $name))
            ? ($baseDir . '/ru/' . $name)
            : ($baseDir . '/' . $name);
        if (!is_file($filePath)) {
            return new DataResponse(['error' => 'Document not found'], Http::STATUS_NOT_FOUND);
        }
        $raw = (string)file_get_contents($filePath);
        if ((int)$this->request->getParam('download', 0) === 1) {
            return new DataDownloadResponse($raw, $name, 'text/markdown; charset=utf-8');
        }
        $clean = preg_replace('/\A---\r?\n.*?\r?\n---\r?\n*/s', '', $raw) ?? $raw;
        $title = $name;
        if (preg_match('/^#\s+(.+)$/m', $clean, $m)) {
            $title = trim($m[1]);
        }
        return new DataResponse([
            'name' => $name,
            'title' => $title,
            'content' => $clean,
            'lang' => $lang,
        ]);
    }

    #[NoCSRFRequired]
    public function getDocAsset(string $file): Response {
        if (!preg_match('/^[a-zA-Z0-9._-]+\.(png|jpg|jpeg|webp|svg)$/i', $file)) {
            return new DataResponse(['error' => 'Invalid asset name'], Http::STATUS_BAD_REQUEST);
        }
        $filePath = dirname(__DIR__, 2) . '/docs/assets/' . $file;
        if (!is_file($filePath)) {
            return new DataResponse(['error' => 'Asset not found'], Http::STATUS_NOT_FOUND);
        }
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            default => 'application/octet-stream',
        };
        $resp = new DataDownloadResponse((string)file_get_contents($filePath), $file, $mime);
        $resp->addHeader('Content-Disposition', 'inline; filename="' . $file . '"');
        return $resp;
    }
}
