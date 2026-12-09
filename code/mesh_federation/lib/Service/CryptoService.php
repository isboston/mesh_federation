<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Service;

use OCA\MeshFederation\AppInfo\Application;
use OCP\IConfig;
use OCP\IDBConnection;
use RuntimeException;

class CryptoService {
    private const CONFIG_PRIVATE_KEY = 'local_private_key';
    private const CONFIG_DOWNLOAD_SECRET = 'download_hmac_secret';
    private const CONFIG_JOIN_TOKEN = 'bootstrap_join_token';
    private const CONFIG_DS_JWT_SECRET = 'ds_jwt_secret';
    private const CONFIG_DS_JWT_ENABLED = 'ds_jwt_enabled';
    private const CONFIG_ALLOW_INSECURE_TLS = 'allow_insecure_tls';

    public function __construct(
        private IConfig $config,
        private IDBConnection $db,
    ) {}

    public function generateUuidV4(): string {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * Ensure local Ed25519 keypair exists and return base64 public key.
     */
    public function ensureLocalKeypair(): string {
        $existingPriv = $this->config->getAppValue(Application::APP_ID, self::CONFIG_PRIVATE_KEY, '');
        if ($existingPriv !== '') {
            $rawSecret = base64_decode($existingPriv, true);
            if ($rawSecret !== false && strlen($rawSecret) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
                return base64_encode(sodium_crypto_sign_publickey_from_secretkey($rawSecret));
            }
        }

        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $this->config->setAppValue(Application::APP_ID, self::CONFIG_PRIVATE_KEY, base64_encode($secretKey));
        return base64_encode($publicKey);
    }

    public function getLocalPrivateKey(): string {
        $b64 = $this->config->getAppValue(Application::APP_ID, self::CONFIG_PRIVATE_KEY, '');
        if ($b64 === '') {
            throw new RuntimeException('Local node keypair is not initialized.');
        }
        $raw = base64_decode($b64, true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('Corrupted local Ed25519 secret key.');
        }
        return $raw;
    }

    public function getOrCreateBootstrapToken(): string {
        $token = $this->config->getAppValue(Application::APP_ID, self::CONFIG_JOIN_TOKEN, '');
        if ($token === '') {
            $token = bin2hex(random_bytes(24));
            $this->config->setAppValue(Application::APP_ID, self::CONFIG_JOIN_TOKEN, $token);
        }
        return $token;
    }

    public function setBootstrapToken(string $token): void {
        $this->config->setAppValue(Application::APP_ID, self::CONFIG_JOIN_TOKEN, $token);
    }

    public function isDsJwtEnabled(): bool {
        $flag = $this->config->getAppValue(Application::APP_ID, self::CONFIG_DS_JWT_ENABLED, '');
        if ($flag !== '') {
            return $flag === '1' || $flag === 'true';
        }
        return $this->getRawStoredDsJwtSecret() !== '';
    }

    public function setDsJwtEnabled(bool $enabled): void {
        $this->config->setAppValue(Application::APP_ID, self::CONFIG_DS_JWT_ENABLED, $enabled ? '1' : '0');
    }

    public function getRawStoredDsJwtSecret(): string {
        $secret = $this->config->getAppValue(Application::APP_ID, self::CONFIG_DS_JWT_SECRET, '');
        if ($secret !== '') {
            return $secret;
        }
        return $this->config->getAppValue('onlyoffice', 'jwt_secret', '');
    }

    public function getDsJwtSecret(): string {
        if (!$this->isDsJwtEnabled()) {
            return '';
        }
        return $this->getRawStoredDsJwtSecret();
    }

    public function setDsJwtSecret(string $secret): void {
        $this->config->setAppValue(Application::APP_ID, self::CONFIG_DS_JWT_SECRET, $secret);
    }

    public function isAllowInsecureTls(): bool {
        $flag = $this->config->getAppValue(Application::APP_ID, self::CONFIG_ALLOW_INSECURE_TLS, '0');
        return $flag === '1' || $flag === 'true';
    }

    public function setAllowInsecureTls(bool $allow): void {
        $this->config->setAppValue(Application::APP_ID, self::CONFIG_ALLOW_INSECURE_TLS, $allow ? '1' : '0');
    }

    public function signS2sRequest(string $nodeUid, string $method, string $path, string $body): array {
        $timestamp = (string)time();
        $nonce = bin2hex(random_bytes(16));
        $canonical = $this->buildCanonicalString($method, $path, $timestamp, $nonce, $body);
        $signature = sodium_crypto_sign_detached($canonical, $this->getLocalPrivateKey());

        return [
            'X-MF-Node-Id' => $nodeUid,
            'X-MF-Timestamp' => $timestamp,
            'X-MF-Nonce' => $nonce,
            'X-MF-Signature' => base64_encode($signature),
        ];
    }

    public function verifyS2sSignature(
        string $nodeUid,
        string $publicKeyB64,
        string $method,
        string $path,
        string $timestamp,
        string $nonce,
        string $body,
        string $signatureB64,
    ): bool {
        if ($nodeUid === '' || $publicKeyB64 === '' || $timestamp === '' || $nonce === '' || $signatureB64 === '') {
            return false;
        }
        if (!ctype_digit($timestamp) || abs(time() - (int)$timestamp) > 120) {
            return false;
        }

        $publicKey = base64_decode($publicKeyB64, true);
        $signature = base64_decode($signatureB64, true);
        if ($publicKey === false || $signature === false) {
            return false;
        }
        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        $canonical = $this->buildCanonicalString($method, $path, $timestamp, $nonce, $body);
        if (!sodium_crypto_sign_verify_detached($signature, $canonical, $publicKey)) {
            return false;
        }

        return $this->consumeNonce($nodeUid, $nonce);
    }

    private function buildCanonicalString(string $method, string $path, string $timestamp, string $nonce, string $body): string {
        $normalizedPath = preg_replace('#^/index\.php#', '', $path) ?? $path;
        return strtoupper($method) . "\n" . $normalizedPath . "\n" . $timestamp . "\n" . $nonce . "\n" . hash('sha256', $body);
    }

    private function consumeNonce(string $nodeUid, string $nonce): bool {
        $now = time();
        // Probabilistic cleanup (~2% of requests) avoids DELETE contention under heavy concurrent S2S bursts
        if (random_int(1, 50) === 1) {
            $del = $this->db->getQueryBuilder();
            $del->delete('mf_nonces')
                ->where($del->expr()->lt('expires_at', $del->createNamedParameter($now, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
            $del->executeStatement();
        }

        try {
            $ins = $this->db->getQueryBuilder();
            $ins->insert('mf_nonces')
                ->values([
                    'node_uid' => $ins->createNamedParameter($nodeUid),
                    'nonce' => $ins->createNamedParameter($nonce),
                    'expires_at' => $ins->createNamedParameter($now + 180, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
                ]);
            $ins->executeStatement();
            return true;
        } catch (\Throwable) {
            // Unique index violation => replay attempt
            return false;
        }
    }

    public function encodeJwt(array $payload, string $secret): string {
        $header = $this->base64UrlEncode((string)json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = $this->base64UrlEncode((string)json_encode($payload, JSON_UNESCAPED_SLASHES));
        $sig = hash_hmac('sha256', $header . '.' . $body, $secret, true);
        return $header . '.' . $body . '.' . $this->base64UrlEncode($sig);
    }

    public function decodeJwt(string $jwt, string $secret): ?array {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        [$headerB64, $payloadB64, $sigB64] = $parts;
        $expectedSig = $this->base64UrlEncode(hash_hmac('sha256', $headerB64 . '.' . $payloadB64, $secret, true));
        if (!hash_equals($expectedSig, $sigB64)) {
            return null;
        }
        $payload = json_decode($this->base64UrlDecode($payloadB64), true);
        if (!is_array($payload)) {
            return null;
        }
        if (isset($payload['exp']) && is_numeric($payload['exp']) && (int)$payload['exp'] < time()) {
            return null;
        }
        return $payload;
    }

    public function createDownloadToken(string $resourceUid, int $ttlSeconds = 3600): string {
        $secret = $this->getDownloadSecret();
        $payload = [
            'res' => $resourceUid,
            'exp' => time() + $ttlSeconds,
            'rnd' => bin2hex(random_bytes(8)),
        ];
        return $this->encodeJwt($payload, $secret);
    }

    public function verifyDownloadToken(string $token, string $resourceUid): bool {
        $payload = $this->decodeJwt($token, $this->getDownloadSecret());
        return $payload !== null && ($payload['res'] ?? '') === $resourceUid;
    }

    private function getDownloadSecret(): string {
        $secret = $this->config->getAppValue(Application::APP_ID, self::CONFIG_DOWNLOAD_SECRET, '');
        if ($secret === '') {
            $secret = bin2hex(random_bytes(32));
            $this->config->setAppValue(Application::APP_ID, self::CONFIG_DOWNLOAD_SECRET, $secret);
        }
        return $secret;
    }

    private function base64UrlEncode(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }
        return (string)base64_decode(strtr($data, '-_', '+/'), true);
    }
}
