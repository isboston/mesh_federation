<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Service;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\StreamResponse;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Lock\ILockingProvider;
use RuntimeException;

class StorageService {
    public function __construct(
        private IRootFolder $rootFolder,
        private ILockingProvider $lockingProvider,
    ) {}

    public function getRelativePathForUser(string $userId, File $file): string {
        $userFolder = $this->rootFolder->getUserFolder($userId);
        $rel = $userFolder->getRelativePath($file->getPath());
        return '/' . ltrim($rel ?? $file->getName(), '/');
    }

    public function getFileByIdForUser(string $userId, int $fileId): File {
        $userFolder = $this->rootFolder->getUserFolder($userId);
        $nodes = $userFolder->getById($fileId);
        if (empty($nodes)) {
            throw new RuntimeException('File not found in user folder: ' . $fileId);
        }
        $node = $nodes[0];
        if (!$node instanceof File) {
            throw new RuntimeException('Target node is not a file: ' . $fileId);
        }
        return $node;
    }

    public function getFileByPathForUser(string $userId, string $relativePath): File {
        $userFolder = $this->rootFolder->getUserFolder($userId);
        $clean = ltrim($relativePath, '/');
        try {
            $node = $userFolder->get($clean);
        } catch (NotFoundException $e) {
            throw new RuntimeException('File not found at path: ' . $relativePath, 0, $e);
        }
        if (!$node instanceof File) {
            throw new RuntimeException('Path is not a file: ' . $relativePath);
        }
        return $node;
    }

    public function readContent(string $userId, string $relativePath, int $fileId = 0): string {
        return $this->resolveExistingFileForUser($userId, $relativePath, $fileId)->getContent();
    }

    public function resolveExistingFileForUser(string $userId, string $relativePath, int $fileId = 0): File {
        if ($relativePath !== '' && $this->fileExistsForUser($userId, $relativePath)) {
            return $this->getFileByPathForUser($userId, $relativePath);
        }
        if ($fileId > 0) {
            $file = $this->getFileByIdForUser($userId, $fileId);
            if (!str_contains($file->getPath(), '/files_trashbin/')) {
                return $file;
            }
        }
        return $this->getFileByPathForUser($userId, $relativePath);
    }

    public function getFileMetaForUser(string $userId, string $relativePath, int $fileId = 0): array {
        $file = $this->resolveExistingFileForUser($userId, $relativePath, $fileId);
        return [
            'file_id' => (int)$file->getId(),
            'name' => $file->getName(),
            'path' => $this->getRelativePathForUser($userId, $file),
            'size' => (int)$file->getSize(),
            'sha256' => (string)$file->hash('sha256'),
            'mime_type' => $file->getMimeType(),
        ];
    }

    public function openReadStreamForUser(string $userId, string $relativePath, int $fileId = 0): array {
        $file = $this->resolveExistingFileForUser($userId, $relativePath, $fileId);
        $stream = $file->fopen('rb');
        if (!is_resource($stream)) {
            throw new RuntimeException('Failed to open file read stream: ' . $file->getName());
        }
        return [
            'stream' => $stream,
            'file_name' => $file->getName(),
            'mime_type' => $file->getMimeType(),
            'size' => (int)$file->getSize(),
        ];
    }

    /**
     * Build a zero-RAM HTTP streaming download response (with 0-byte fallback for Nextcloud StreamResponse).
     */
    public function buildDownloadResponse(string $userId, string $relativePath, int $fileId = 0): StreamResponse|DataDownloadResponse {
        $info = $this->openReadStreamForUser($userId, $relativePath, $fileId);
        $fileName = (string)$info['file_name'];
        $mimeType = (string)$info['mime_type'];
        $size = (int)$info['size'];

        if ($size === 0) {
            if (is_resource($info['stream'])) {
                @fclose($info['stream']);
            }
            return new DataDownloadResponse('', $fileName, $mimeType);
        }

        $safeName = str_replace(["\r", "\n", '"'], '', $fileName);
        return new StreamResponse($info['stream'], Http::STATUS_OK, [
            'Content-Type' => $mimeType !== '' ? $mimeType : 'application/octet-stream',
            'Content-Length' => (string)$size,
            'Content-Disposition' => 'attachment; filename="' . $safeName . '"',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Write file content, creating parent folders if needed, and return [file_id, sha256, path, mime_type].
     */
    public function writeOrCreateFile(string $userId, string $relativePath, string $content): array {
        return $this->writeDataToPath($userId, $relativePath, $content, hash('sha256', $content));
    }

    /**
     * Stream file contents from a local temporary file path into Nextcloud storage without loading into RAM.
     */
    public function writeFromLocalPath(string $userId, string $relativePath, string $localTmpPath): array {
        $sha256 = hash_file('sha256', $localTmpPath);
        if ($sha256 === false) {
            throw new RuntimeException('Failed to compute SHA-256 of streamed temporary file.');
        }
        $fh = fopen($localTmpPath, 'rb');
        if ($fh === false) {
            throw new RuntimeException('Failed to open temporary file for reading.');
        }
        try {
            return $this->writeDataToPath($userId, $relativePath, $fh, $sha256);
        } finally {
            if (is_resource($fh)) {
                @fclose($fh);
            }
        }
    }

    /**
     * @param string|resource $data
     */
    private function writeDataToPath(string $userId, string $relativePath, mixed $data, string $sha256): array {
        $userFolder = $this->rootFolder->getUserFolder($userId);
        $clean = ltrim($relativePath, '/');
        $dirPath = dirname($clean);
        $fileName = basename($clean);

        $folder = $userFolder;
        if ($dirPath !== '.' && $dirPath !== '') {
            $folder = $this->ensureFolderPath($userFolder, $dirPath);
        }

        if ($folder->nodeExists($fileName)) {
            $existing = $folder->get($fileName);
            if (!$existing instanceof File) {
                throw new RuntimeException('Destination exists and is not a file: ' . $clean);
            }
            $existing->putContent($data);
            $file = $existing;
        } else {
            $file = $folder->newFile($fileName, $data);
        }

        return [
            'file_id' => (int)$file->getId(),
            'sha256' => $sha256,
            'path' => '/' . $clean,
            'mime_type' => $file->getMimeType(),
        ];
    }

    public function createReplica(string $userId, string $fileName, string $originSlug, string $content): array {
        return $this->createReplicaWithSource($userId, $fileName, $originSlug, $content, hash('sha256', $content));
    }

    public function createReplicaFromLocalPath(string $userId, string $fileName, string $originSlug, string $localTmpPath): array {
        $sha256 = hash_file('sha256', $localTmpPath);
        if ($sha256 === false) {
            throw new RuntimeException('Failed to hash temporary replica file.');
        }
        $fh = fopen($localTmpPath, 'rb');
        if ($fh === false) {
            throw new RuntimeException('Failed to open temporary replica file.');
        }
        try {
            return $this->createReplicaWithSource($userId, $fileName, $originSlug, $fh, $sha256);
        } finally {
            if (is_resource($fh)) {
                @fclose($fh);
            }
        }
    }

    /**
     * Copy an existing Nextcloud file into another user's /Federation folder via stream (zero RAM overhead).
     */
    public function copyReplicaToUser(
        string $sourceUserId,
        string $sourceRelativePath,
        int $sourceFileId,
        string $targetUserId,
        string $fileName,
        string $originSlug,
    ): array {
        $meta = $this->getFileMetaForUser($sourceUserId, $sourceRelativePath, $sourceFileId);
        $streamInfo = $this->openReadStreamForUser($sourceUserId, $sourceRelativePath, $sourceFileId);
        $stream = $streamInfo['stream'];
        try {
            return $this->createReplicaWithSource($targetUserId, $fileName, $originSlug, $stream, $meta['sha256']);
        } finally {
            if (is_resource($stream)) {
                @fclose($stream);
            }
        }
    }

    /**
     * @param string|resource $data
     */
    private function createReplicaWithSource(string $userId, string $fileName, string $originSlug, mixed $data, string $sha256): array {
        // Serialize replica allocations for this user's Federation directory.
        $lock = 'mesh_federation/replicas/' . hash('sha256', $userId);
        $this->lockingProvider->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
        try {
            $folder = $this->ensureUserFolder($userId, 'Federation');
            $name = basename($fileName);
            if ($folder->nodeExists($name)) {
                $name = $folder->getNonExistingName($originSlug . '-' . $name);
            }
            $file = $folder->newFile($name, $data);
            return [
                'file_id' => (int)$file->getId(),
                'sha256' => $sha256,
                'path' => '/Federation/' . $name,
                'mime_type' => $file->getMimeType(),
            ];
        } finally {
            $this->lockingProvider->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
        }
    }

    public function createConflictCopy(string $userId, string $originalPath, string $actorNodeUid, string $content): string {
        $conflictPath = $this->buildConflictPath($originalPath, $actorNodeUid);
        $this->writeOrCreateFile($userId, $conflictPath, $content);
        return '/' . $conflictPath;
    }

    public function createConflictCopyFromLocalPath(string $userId, string $originalPath, string $actorNodeUid, string $localTmpPath): string {
        $conflictPath = $this->buildConflictPath($originalPath, $actorNodeUid);
        $this->writeFromLocalPath($userId, $conflictPath, $localTmpPath);
        return '/' . $conflictPath;
    }

    private function buildConflictPath(string $originalPath, string $actorNodeUid): string {
        $clean = ltrim($originalPath, '/');
        $info = pathinfo($clean);
        $dir = ($info['dirname'] ?? '.') !== '.' ? $info['dirname'] . '/' : '';
        $ext = isset($info['extension']) && $info['extension'] !== '' ? '.' . $info['extension'] : '';
        $stamp = gmdate('Ymd_His');
        $shortNode = substr(preg_replace('/[^a-zA-Z0-9]/', '', $actorNodeUid) ?: 'node', 0, 8);
        return sprintf('%s%s (conflict %s %s)%s', $dir, $info['filename'], $shortNode, $stamp, $ext);
    }

    public function listUserSpreadsheetAndDocFiles(string $userId, string $subPath = '', bool $recursive = false): array {
        $userFolder = $this->rootFolder->getUserFolder($userId);
        try {
            $target = $subPath === '' ? $userFolder : $userFolder->get(ltrim($subPath, '/'));
        } catch (NotFoundException) {
            return [];
        }
        if (!$target instanceof Folder) {
            return [];
        }

        if (!$recursive) {
            $result = [];
            foreach ($target->getDirectoryListing() as $node) {
                $entry = $this->serializeListingNode($userFolder, $node, true);
                if ($entry !== null) {
                    $result[] = $entry;
                }
            }
            return $result;
        }

        $maxDepth = 12;
        $maxEntries = 2000;
        $result = [];
        $queue = [[$target, 0]];
        $skipRootDirs = $subPath === '' ? ['Federation', 'MeshFederation'] : [];

        while (!empty($queue) && count($result) < $maxEntries) {
            [$folder, $depth] = array_shift($queue);
            foreach ($folder->getDirectoryListing() as $node) {
                /** @var Node $node */
                $name = $node->getName();
                if (str_starts_with($name, '.')) {
                    continue;
                }
                if ($node instanceof File) {
                    $entry = $this->serializeListingNode($userFolder, $node, false);
                    if ($entry !== null) {
                        $result[] = $entry;
                    }
                    if (count($result) >= $maxEntries) {
                        break;
                    }
                } elseif ($node instanceof Folder && $depth < $maxDepth) {
                    if ($depth === 0 && in_array($name, $skipRootDirs, true)) {
                        continue;
                    }
                    $queue[] = [$node, $depth + 1];
                }
            }
        }

        usort($result, static fn (array $a, array $b): int => strnatcasecmp((string)$a['path'], (string)$b['path']));
        return $result;
    }

    private function serializeListingNode(Folder $userFolder, Node $node, bool $includeFolders): ?array {
        if ($node instanceof File) {
            return [
                'id' => (int)$node->getId(),
                'name' => $node->getName(),
                'path' => $userFolder->getRelativePath($node->getPath()),
                'size' => $node->getSize(),
                'mtime' => $node->getMTime(),
                'mime_type' => $node->getMimeType(),
            ];
        }
        if ($includeFolders && $node instanceof Folder && !str_starts_with($node->getName(), '.')) {
            return [
                'id' => (int)$node->getId(),
                'name' => $node->getName(),
                'path' => $userFolder->getRelativePath($node->getPath()),
                'is_folder' => true,
                'mtime' => $node->getMTime(),
            ];
        }
        return null;
    }

    public function ensureUserFolder(string $userId, string $relativeDir): Folder {
        $userFolder = $this->rootFolder->getUserFolder($userId);
        return $this->ensureFolderPath($userFolder, $relativeDir);
    }

    public function fileExistsForUser(string $userId, string $relativePath): bool {
        $userFolder = $this->rootFolder->getUserFolder($userId);
        return $userFolder->nodeExists(ltrim($relativePath, '/'));
    }

    public function deleteFileForUser(string $userId, string $relativePath, int $fileId = 0): void {
        if ($fileId > 0) {
            try {
                $this->getFileByIdForUser($userId, $fileId)->delete();
                return;
            } catch (\Throwable) {
                // Fall back to path lookup
            }
        }
        try {
            $this->getFileByPathForUser($userId, $relativePath)->delete();
        } catch (\Throwable) {
            // File already missing
        }
    }

    private function ensureFolderPath(Folder $root, string $relativeDir): Folder {
        $parts = array_filter(explode('/', trim($relativeDir, '/')), static fn ($p) => $p !== '');
        $current = $root;
        foreach ($parts as $segment) {
            if ($current->nodeExists($segment)) {
                $next = $current->get($segment);
                if (!$next instanceof Folder) {
                    throw new RuntimeException('Path component is not a folder: ' . $segment);
                }
                $current = $next;
            } else {
                $current = $current->newFolder($segment);
            }
        }
        return $current;
    }
}
