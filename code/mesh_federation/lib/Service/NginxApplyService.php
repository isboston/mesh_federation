<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Service;

use OCA\MeshFederation\Db\NodeMapper;
use OCP\IConfig;

class NginxApplyService {
    private const HELPER_PATH = '/usr/local/sbin/mf-nginx-apply';
    private const HELPER_CONF = '/etc/mf-nginx-apply.conf';

    public function __construct(
        private NginxConfigService $nginxConfig,
        private NodeMapper $nodeMapper,
        private IConfig $config,
    ) {}

    public function stagingDir(): string {
        $dataDir = (string)$this->config->getSystemValue('datadirectory', \OC::$SERVERROOT . '/data');
        return rtrim($dataDir, '/') . '/mf-nginx-staging';
    }

    public function isHelperInstalled(): bool {
        return is_executable(self::HELPER_PATH) && is_readable(self::HELPER_CONF);
    }

    public function hasLocalNginx(): bool {
        if (is_executable('/usr/sbin/nginx') || is_executable('/usr/local/sbin/nginx')) {
            return true;
        }
        return $this->findExecutable('nginx') !== '';
    }

    public function canElevate(): bool {
        return $this->hasLocalNginx()
            && function_exists('proc_open')
            && $this->findExecutable('su') !== ''
            && $this->findExecutable('python3') !== '';
    }

    public function status(): array {
        $last = $this->config->getAppValue('mesh_federation', 'nginx_last_apply', '');
        $installerPath = dirname(__DIR__, 2) . '/bin/install-nginx-helper.sh';
        return [
            'helper_installed' => $this->isHelperInstalled(),
            'has_local_nginx' => $this->hasLocalNginx(),
            'can_elevate' => $this->canElevate(),
            'installer_command' => 'sudo bash ' . $installerPath,
            'helper_path' => self::HELPER_PATH,
            'staging_dir' => $this->stagingDir(),
            'last_apply' => $last !== '' ? json_decode($last, true) : null,
        ];
    }

    /**
     * Stage the generated snippet and apply it via the privileged helper (sudo -n, fixed command).
     */
    public function apply(): array {
        if (!$this->isHelperInstalled()) {
            return [
                'ok' => false,
                'error' => 'helper_not_installed',
                'needs_elevation' => $this->canElevate(),
                'has_local_nginx' => $this->hasLocalNginx(),
                'message' => $this->hasLocalNginx()
                    ? 'Nginx helper is not installed. Enter OS admin credentials for one-time setup or run the installer manually.'
                    : 'Local Nginx binary not found on this node (likely running in a separate Docker container). Use bootstrap_cluster.py.',
            ];
        }

        $stageErr = $this->stageConfigFiles();
        if ($stageErr !== null) {
            return $stageErr;
        }

        if (!function_exists('exec')) {
            $result = [
                'ok' => false,
                'error' => 'exec_disabled',
                'message' => 'PHP exec() function is disabled in php.ini (disable_functions).',
                'applied_at' => time(),
            ];
            $this->config->setAppValue('mesh_federation', 'nginx_last_apply', (string)json_encode($result));
            return $result;
        }

        $output = [];
        $exitCode = 0;
        exec('sudo -n ' . self::HELPER_PATH . ' 2>&1', $output, $exitCode);
        return $this->finalizeApplyResult($output, $exitCode);
    }

    /**
     * One-time privileged install + apply using ephemeral OS admin credentials (never stored or logged).
     */
    public function installAndApplyWithCredentials(string $osUser, string $osPassword): array {
        $osUser = trim($osUser);
        if (!preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $osUser) || $osPassword === '') {
            return [
                'ok' => false,
                'error' => 'invalid_credentials_input',
                'message' => 'Provide a valid Linux username and non-empty password.',
            ];
        }

        if (!$this->canElevate()) {
            return [
                'ok' => false,
                'error' => 'elevation_unavailable',
                'message' => $this->hasLocalNginx()
                    ? 'Interactive privilege elevation requires su, python3, and proc_open.'
                    : 'Local Nginx binary not found on this node (likely a separate Docker container).',
            ];
        }

        $stageErr = $this->stageConfigFiles();
        if ($stageErr !== null) {
            return $stageErr;
        }

        $appDir = dirname(__DIR__, 2);
        $elevatePy = $appDir . '/bin/mf-elevate.py';
        $installerSh = $appDir . '/bin/install-nginx-helper.sh';
        $stagingDir = $this->stagingDir();

        $localNode = $this->nodeMapper->findLocal();
        $domain = '';
        if ($localNode !== null && $localNode->getBaseUrl() !== '') {
            $domain = (string)(parse_url($localNode->getBaseUrl(), PHP_URL_HOST) ?? '');
        }

        $rootCmd = sprintf(
            'sh %s %s %s && %s',
            escapeshellarg($installerSh),
            escapeshellarg($stagingDir),
            escapeshellarg($domain),
            escapeshellarg(self::HELPER_PATH)
        );
        $cmdLine = sprintf(
            '%s %s %s %s',
            escapeshellarg($this->findExecutable('python3')),
            escapeshellarg($elevatePy),
            escapeshellarg($osUser),
            escapeshellarg($rootCmd)
        );

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = @proc_open($cmdLine, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return [
                'ok' => false,
                'error' => 'proc_open_failed',
                'message' => 'Failed to start privilege elevation process.',
            ];
        }

        fwrite($pipes[0], str_replace(["\r", "\n"], '', $osPassword) . "\n");
        fclose($pipes[0]);

        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        $combined = trim($stdout . "\n" . $stderr);
        $lines = preg_split('/\r?\n/', $combined) ?: [];
        $decoded = $this->decodeHelperOutput($lines);
        if (is_array($decoded)) {
            $decoded['exit_code'] = $exitCode;
            $decoded['applied_at'] = time();
            $this->config->setAppValue('mesh_federation', 'nginx_last_apply', (string)json_encode($decoded));
            return $decoded;
        }

        $low = strtolower($combined);
        if (str_contains($low, 'authentication failure') || str_contains($low, 'incorrect password') || str_contains($low, 'not in the sudoers')) {
            $result = [
                'ok' => false,
                'error' => 'auth_failed',
                'message' => 'OS authentication failed: verify username, password, or sudo privileges for ' . $osUser . '.',
                'exit_code' => $exitCode,
                'applied_at' => time(),
            ];
            $this->config->setAppValue('mesh_federation', 'nginx_last_apply', (string)json_encode($result));
            return $result;
        }

        return $this->finalizeApplyResult($lines, $exitCode);
    }

    /**
     * Auto-apply after topology changes; never throws, returns null when helper is absent.
     */
    public function applyIfAvailable(): ?array {
        if (!$this->isHelperInstalled()) {
            return null;
        }
        try {
            return $this->apply();
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'apply_exception', 'message' => $e->getMessage()];
        }
    }

    private function stageConfigFiles(): ?array {
        $dir = $this->stagingDir();
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => 'staging_mkdir_failed', 'message' => 'Failed to create staging directory: ' . $dir];
        }
        $maps = $this->nginxConfig->generateMapsContent();
        $locations = $this->nginxConfig->generateLocationsContent();
        if (@file_put_contents($dir . '/mf-maps.conf', $maps) === false
            || @file_put_contents($dir . '/mf-locations.inc', $locations) === false) {
            return ['ok' => false, 'error' => 'staging_write_failed', 'message' => 'Failed to write snippet files into ' . $dir];
        }
        return null;
    }

    private function finalizeApplyResult(array $outputLines, int $exitCode): array {
        $json = $this->decodeHelperOutput($outputLines);
        $result = is_array($json) ? $json : [
            'ok' => false,
            'error' => 'helper_bad_output',
            'message' => trim(implode("\n", $outputLines)),
        ];
        $result['exit_code'] = $exitCode;
        $result['applied_at'] = time();
        $this->config->setAppValue('mesh_federation', 'nginx_last_apply', (string)json_encode($result));
        return $result;
    }

    private function findExecutable(string $bin): string {
        foreach (['/usr/local/sbin', '/usr/local/bin', '/usr/sbin', '/usr/bin', '/sbin', '/bin'] as $dir) {
            $path = $dir . '/' . $bin;
            if (is_executable($path)) {
                return $path;
            }
        }
        return '';
    }

    private function decodeHelperOutput(array $lines): ?array {
        $joined = trim(implode("\n", $lines));
        if ($joined !== '') {
            $decoded = json_decode($joined, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $line = trim((string)$lines[$i]);
            if ($line === '') {
                continue;
            }
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return null;
    }
}
