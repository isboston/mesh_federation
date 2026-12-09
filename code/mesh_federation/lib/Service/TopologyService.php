<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Service;

use OCA\MeshFederation\Db\AuditLogMapper;
use OCA\MeshFederation\Db\Link;
use OCA\MeshFederation\Db\LinkMapper;
use OCA\MeshFederation\Db\Node;
use OCA\MeshFederation\Db\NodeMapper;
use OCP\IConfig;
use RuntimeException;

class TopologyService {
    public function __construct(
        private NodeMapper $nodeMapper,
        private LinkMapper $linkMapper,
        private CryptoService $crypto,
        private S2sClient $s2sClient,
        private AuditLogMapper $auditLog,
        private IConfig $config,
    ) {}

    public function initLocalNode(
        string $displayName,
        string $baseUrl,
        string $dsPublicUrl,
        string $dsInternalUrl = '',
        string $dsJwtSecret = '',
        ?bool $dsJwtEnabled = null,
        ?bool $allowInsecureTls = null,
    ): Node {
        $publicKey = $this->crypto->ensureLocalKeypair();
        $this->crypto->getOrCreateBootstrapToken();
        $this->ensureSystemConfig();

        if ($dsJwtSecret !== '') {
            $this->crypto->setDsJwtSecret($dsJwtSecret);
            if ($dsJwtEnabled === null) {
                $dsJwtEnabled = true;
            }
        }
        if ($dsJwtEnabled !== null) {
            $this->crypto->setDsJwtEnabled($dsJwtEnabled);
        }
        if ($allowInsecureTls !== null) {
            $this->crypto->setAllowInsecureTls($allowInsecureTls);
        }

        $now = time();
        $node = $this->nodeMapper->findLocal();
        $isNew = $node === null;
        if ($isNew) {
            $node = new Node();
            $node->setNodeUid($this->crypto->generateUuidV4());
            $node->setCreatedAt($now);
        }

        $node->setDisplayName($displayName);
        $node->setBaseUrl(rtrim($baseUrl, '/'));
        $node->setDsPublicUrl(rtrim($dsPublicUrl, '/'));
        $node->setDsInternalUrl(rtrim($dsInternalUrl !== '' ? $dsInternalUrl : $dsPublicUrl, '/'));
        $node->setPublicKey($publicKey);
        $node->setIsLocal(true);
        $node->setStatus('online');
        $node->setLastSeenAt($now);

        if ($isNew) {
            $this->nodeMapper->insert($node);
        } else {
            $this->nodeMapper->update($node);
        }

        return $node;
    }

    public function getLocalNode(): Node {
        $local = $this->nodeMapper->findLocal();
        if ($local === null) {
            throw new RuntimeException('Local Mesh Federation node is not initialized.');
        }
        return $local;
    }

    /**
     * Connect to a remote peer via bootstrap token handshake and create/update Link.
     */
    public function addPeerByHandshake(
        string $targetBaseUrl,
        string $bootstrapToken,
        string $connectionMode = Link::MODE_PROXY,
        bool $allowDiscovery = true,
        array $allowedGroups = [],
    ): array {
        $local = $this->getLocalNode();

        $resp = $this->s2sClient->sendHandshake($targetBaseUrl, [
            'bootstrap_token' => $bootstrapToken,
            'node_uid' => $local->getNodeUid(),
            'display_name' => $local->getDisplayName(),
            'base_url' => $local->getBaseUrl(),
            'ds_public_url' => $local->getDsPublicUrl(),
            'ds_internal_url' => $local->getDsInternalUrl(),
            'public_key' => $local->getPublicKey(),
            'connection_mode' => $connectionMode,
        ]);

        $peerData = $resp['node'] ?? null;
        if (!is_array($peerData) || empty($peerData['node_uid']) || empty($peerData['public_key'])) {
            throw new RuntimeException('Invalid handshake response from remote peer.');
        }

        $peerNode = $this->upsertRemoteNode($peerData);
        $link = $this->upsertLink($peerNode->getNodeUid(), $connectionMode, $allowDiscovery, $allowedGroups, 'connected');

        $this->auditLog->append('', 'peer_connected', $local->getNodeUid(), 'admin', [
            'peer_uid' => $peerNode->getNodeUid(),
            'peer_url' => $peerNode->getBaseUrl(),
            'mode' => $connectionMode,
        ]);

        return ['node' => $peerNode, 'link' => $link];
    }

    public function upsertRemoteNode(array $data): Node {
        $now = time();
        $uid = (string)$data['node_uid'];
        $existing = $this->nodeMapper->findByUid($uid);
        if ($existing !== null && $existing->getIsLocal()) {
            throw new RuntimeException('Cannot overwrite local node with remote handshake data.');
        }

        $isNew = $existing === null;
        $node = $existing ?? new Node();
        if ($isNew) {
            $node->setNodeUid($uid);
            $node->setCreatedAt($now);
        }

        $node->setDisplayName((string)($data['display_name'] ?? $uid));
        $node->setBaseUrl(rtrim((string)$data['base_url'], '/'));
        $node->setDsPublicUrl(rtrim((string)($data['ds_public_url'] ?? ''), '/'));
        $node->setDsInternalUrl(rtrim((string)($data['ds_internal_url'] ?? ($data['ds_public_url'] ?? '')), '/'));
        $node->setPublicKey((string)$data['public_key']);
        $node->setIsLocal(false);
        $node->setStatus('online');
        $node->setLastSeenAt($now);

        if ($isNew) {
            $this->nodeMapper->insert($node);
        } else {
            $this->nodeMapper->update($node);
        }
        return $node;
    }

    public function upsertLink(
        string $peerUid,
        string $connectionMode = Link::MODE_PROXY,
        bool $allowDiscovery = true,
        array $allowedGroups = [],
        string $status = 'connected',
    ): Link {
        $existing = $this->linkMapper->findByPeerUid($peerUid);
        $isNew = $existing === null;
        $link = $existing ?? new Link();
        if ($isNew) {
            $link->setPeerNodeUid($peerUid);
        }

        $mode = in_array($connectionMode, [Link::MODE_PROXY, Link::MODE_DIRECT], true)
            ? $connectionMode
            : Link::MODE_PROXY;

        $link->setConnectionMode($mode);
        $link->setProxyPathPrefix('/mf-ds-proxy/' . $this->sanitizeSlug($peerUid));
        $link->setAllowDiscovery($allowDiscovery);
        $link->setAllowedGroups((string)json_encode(array_values($allowedGroups)));
        $link->setStatus($status);
        $link->setUpdatedAt(time());

        if ($isNew) {
            $this->linkMapper->insert($link);
        } else {
            $this->linkMapper->update($link);
        }
        return $link;
    }

    public function probePeer(string $peerUid): array {
        $peer = $this->nodeMapper->findByUid($peerUid);
        if ($peer === null || $peer->getIsLocal()) {
            throw new RuntimeException('Peer node not found: ' . $peerUid);
        }

        $start = microtime(true);
        try {
            $res = $this->s2sClient->requestJson($peer, 'GET', '/s2s/v1/health', [], 4);
            $latencyMs = (int)round((microtime(true) - $start) * 1000);
            $peer->setStatus('online');
            $peer->setLastSeenAt(time());
            $this->nodeMapper->update($peer);

            $link = $this->linkMapper->findByPeerUid($peerUid);
            if ($link !== null) {
                $link->setLatencyMs($latencyMs);
                $link->setStatus('connected');
                $link->setUpdatedAt(time());
                $this->linkMapper->update($link);
            }

            return ['online' => true, 'latency_ms' => $latencyMs, 'remote' => $res];
        } catch (\Throwable $e) {
            $peer->setStatus('offline');
            $this->nodeMapper->update($peer);

            $link = $this->linkMapper->findByPeerUid($peerUid);
            if ($link !== null) {
                $link->setStatus('unreachable');
                $link->setUpdatedAt(time());
                $this->linkMapper->update($link);
            }

            return ['online' => false, 'error' => $e->getMessage()];
        }
    }

    public function isPeerOnline(Node $peer): bool {
        if ($peer->getIsLocal()) {
            return true;
        }
        $res = $this->probePeer($peer->getNodeUid());
        return (bool)($res['online'] ?? false);
    }

    public function getTopologySnapshot(): array {
        $local = $this->nodeMapper->findLocal();
        $nodes = array_map(static fn (Node $n) => $n->toPublicArray(), $this->nodeMapper->findAll());
        $links = array_map(static fn (Link $l) => $l->toArray(), $this->linkMapper->findAll());

        return [
            'local_node' => $local?->toPublicArray(),
            'bootstrap_token' => $this->crypto->getOrCreateBootstrapToken(),
            'ds_jwt_enabled' => $this->crypto->isDsJwtEnabled(),
            'has_ds_jwt_secret' => $this->crypto->getRawStoredDsJwtSecret() !== '',
            'allow_insecure_tls' => $this->crypto->isAllowInsecureTls(),
            'system_config' => $this->getSystemConfigStatus(),
            'nodes' => $nodes,
            'links' => $links,
        ];
    }

    public function getSystemConfigStatus(): array {
        $allowLocal = $this->config->getSystemValue('allow_local_remote_servers', null);
        $hasInternet = $this->config->getSystemValue('has_internet_connection', null);
        return [
            'allow_local_remote_servers' => $allowLocal === true,
            'allow_local_remote_servers_raw' => $allowLocal,
            'has_internet_connection' => $hasInternet,
            'is_offline' => $hasInternet === false,
        ];
    }

    /**
     * Verify and update required Nextcloud config.php system values.
     */
    public function ensureSystemConfig(?bool $offlineMode = null): array {
        $beforeAllow = $this->config->getSystemValue('allow_local_remote_servers', null);
        $allowChanged = false;
        if ($beforeAllow !== true) {
            $this->config->setSystemValue('allow_local_remote_servers', true);
            $allowChanged = true;
        }

        $beforeInternet = $this->config->getSystemValue('has_internet_connection', null);
        $internetChanged = false;
        if ($offlineMode !== null) {
            $expectedInternet = !$offlineMode;
            if ($beforeInternet !== $expectedInternet) {
                $this->config->setSystemValue('has_internet_connection', $expectedInternet);
                $internetChanged = true;
            }
        }

        return [
            'allow_local_remote_servers' => [
                'value' => true,
                'changed' => $allowChanged,
            ],
            'has_internet_connection' => [
                'value' => $this->config->getSystemValue('has_internet_connection', null),
                'changed' => $internetChanged,
            ],
        ];
    }

    public function sanitizeSlug(string $uid): string {
        return preg_replace('/[^a-zA-Z0-9_-]/', '', $uid) ?: 'peer';
    }
}
