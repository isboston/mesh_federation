<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Service;

use OCA\MeshFederation\Db\Node;
use OCA\MeshFederation\Db\NodeMapper;
use OCP\Http\Client\IClientService;
use RuntimeException;

class S2sClient {
    public function __construct(
        private IClientService $clientService,
        private CryptoService $crypto,
        private NodeMapper $nodeMapper,
    ) {}

    /**
     * Perform a signed JSON S2S request to a peer node.
     */
    public function requestJson(
        Node $targetNode,
        string $method,
        string $relativePath,
        array $payload = [],
        int $timeout = 8,
    ): array {
        $localNode = $this->nodeMapper->findLocal();
        if ($localNode === null) {
            throw new RuntimeException('Local node is not initialized.');
        }

        $baseUrl = rtrim($targetNode->getBaseUrl(), '/');
        $fullPath = '/index.php/apps/mesh_federation' . $relativePath;
        $url = $baseUrl . $fullPath;

        $body = '';
        if ($method !== 'GET' && !empty($payload)) {
            $body = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } elseif ($method !== 'GET') {
            $body = '{}';
        }

        $signHeaders = $this->crypto->signS2sRequest($localNode->getNodeUid(), $method, $fullPath, $body);
        $headers = array_merge($signHeaders, [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ]);

        $client = $this->clientService->newClient();
        $options = [
            'headers' => $headers,
            'timeout' => $timeout,
            'connect_timeout' => min(4, $timeout),
            'verify' => !$this->crypto->isAllowInsecureTls(),
        ];
        if ($method !== 'GET') {
            $options['body'] = $body;
        }

        $response = match (strtoupper($method)) {
            'GET' => $client->get($url, $options),
            'POST' => $client->post($url, $options),
            'PUT' => $client->put($url, $options),
            default => throw new RuntimeException('Unsupported HTTP method: ' . $method),
        };

        $status = $response->getStatusCode();
        $rawBody = $response->getBody();
        $decoded = json_decode($rawBody, true);

        if ($status >= 400) {
            $errMsg = is_array($decoded) ? ($decoded['error'] ?? $rawBody) : $rawBody;
            throw new RuntimeException(sprintf('S2S %s %s failed (%d): %s', $method, $url, $status, $errMsg));
        }

        return is_array($decoded) ? $decoded : ['raw' => $rawBody];
    }

    /**
     * Download binary content from a peer via signed GET S2S endpoint.
     */
    public function downloadBinary(Node $targetNode, string $relativePath, int $timeout = 20): string {
        $localNode = $this->nodeMapper->findLocal();
        if ($localNode === null) {
            throw new RuntimeException('Local node is not initialized.');
        }

        $baseUrl = rtrim($targetNode->getBaseUrl(), '/');
        $fullPath = '/index.php/apps/mesh_federation' . $relativePath;
        $url = $baseUrl . $fullPath;

        $signHeaders = $this->crypto->signS2sRequest($localNode->getNodeUid(), 'GET', $fullPath, '');
        $client = $this->clientService->newClient();
        $response = $client->get($url, [
            'headers' => $signHeaders,
            'timeout' => $timeout,
            'connect_timeout' => 5,
            'verify' => !$this->crypto->isAllowInsecureTls(),
        ]);

        if ($response->getStatusCode() >= 400) {
            throw new RuntimeException('Failed to pull binary from peer: HTTP ' . $response->getStatusCode());
        }

        return $response->getBody();
    }

    /**
     * Stream a remote file from a peer directly to a temporary file on disk without loading it into PHP memory.
     */
    public function downloadToTempFile(Node $targetNode, string $relativePath, int $timeout = 3600): string {
        $localNode = $this->nodeMapper->findLocal();
        if ($localNode === null) {
            throw new RuntimeException('Local node is not initialized.');
        }

        $baseUrl = rtrim($targetNode->getBaseUrl(), '/');
        $fullPath = '/index.php/apps/mesh_federation' . $relativePath;
        $url = $baseUrl . $fullPath;

        $tmpPath = tempnam(sys_get_temp_dir(), 'mf_pull_');
        if ($tmpPath === false) {
            throw new RuntimeException('Failed to allocate temporary file for streaming transfer.');
        }

        $signHeaders = $this->crypto->signS2sRequest($localNode->getNodeUid(), 'GET', $fullPath, '');
        $client = $this->clientService->newClient();
        try {
            $response = $client->get($url, [
                'headers' => $signHeaders,
                'sink' => $tmpPath,
                'timeout' => $timeout,
                'connect_timeout' => 10,
                'verify' => !$this->crypto->isAllowInsecureTls(),
            ]);
            if ($response->getStatusCode() >= 400) {
                throw new RuntimeException('Failed to stream binary from peer: HTTP ' . $response->getStatusCode());
            }
            return $tmpPath;
        } catch (\Throwable $e) {
            @unlink($tmpPath);
            throw $e;
        }
    }

    /**
     * Unsigned bootstrap handshake (protected by target bootstrap token).
     */
    public function sendHandshake(string $targetBaseUrl, array $payload, int $timeout = 8): array {
        $baseUrl = rtrim($targetBaseUrl, '/');
        $url = $baseUrl . '/index.php/apps/mesh_federation/s2s/v1/handshake';
        $client = $this->clientService->newClient();
        $response = $client->post($url, [
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'body' => (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'timeout' => $timeout,
            'connect_timeout' => 4,
            'verify' => !$this->crypto->isAllowInsecureTls(),
        ]);

        $decoded = json_decode($response->getBody(), true);
        if ($response->getStatusCode() >= 400) {
            $err = is_array($decoded) ? ($decoded['error'] ?? $response->getBody()) : $response->getBody();
            throw new RuntimeException('Handshake failed: ' . $err);
        }

        return is_array($decoded) ? $decoded : [];
    }
}
