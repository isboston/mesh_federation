<?php

declare(strict_types=1);

use OCA\MeshFederation\Db;
use OCA\MeshFederation\Service;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ReplicationQueueTest extends TestCase {
    public static function replies(): array {
        return [
            'applied' => ['applied', true, false],
            'duplicate' => ['already_up_to_date', true, false],
            'stale' => ['rejected_stale', false, false],
            'conflict' => ['conflict_saved', false, false],
            'autonomous conflict' => ['conflict_with_autonomous', false, false],
            'missing acknowledgement' => [null, false, true],
        ];
    }

    #[DataProvider('replies')]
    public function testPeerAcknowledgement(?string $status, bool $accepted, bool $retry): void {
        $resource = Db\Resource::fromParams([
            'resourceUid' => 'report', 'ownerUser' => 'admin', 'localPath' => '/report.csv',
            'localFileId' => 42, 'activeMasterUid' => 'origin', 'epoch' => 1,
            'revision' => 2, 'contentHash' => hash('sha256', 'updated'), 'sessionNonce' => 'nonce',
        ]);
        $item = Db\SyncQueueItem::fromParams(['resourceUid' => 'report', 'targetNodeUid' => 'peer', 'attempts' => 0]);
        $peer = Db\ResourcePeer::fromParams(['syncedRevision' => 1, 'syncedHash' => hash('sha256', 'old')]);
        $queue = $this->createMock(Db\SyncQueueMapper::class);
        $queue->method('findDue')->willReturn([$item]);
        $queue->expects($retry ? $this->never() : $this->once())->method('delete')->with($item)->willReturn($item);
        $queue->expects($retry ? $this->once() : $this->never())->method('update')->with($item)->willReturn($item);
        $resources = $this->createStub(Db\ResourceMapper::class);
        $resources->method('findByUid')->willReturn($resource);
        $nodes = $this->createStub(Db\NodeMapper::class);
        $nodes->method('findByUid')->willReturn(Db\Node::fromParams(['nodeUid' => 'peer']));
        $peers = $this->createMock(Db\ResourcePeerMapper::class);
        $peers->method('findOne')->willReturn($peer);
        $peers->expects($accepted ? $this->once() : $this->never())->method('update')->with($peer)->willReturn($peer);
        $storage = $this->createStub(Service\StorageService::class);
        $storage->method('readContent')->willReturn('updated');
        $client = $this->createStub(Service\S2sClient::class);
        $client->method('requestJson')->willReturn($status === null ? [] : ['status' => $status]);
        $audit = $this->createMock(Db\AuditLogMapper::class);
        $audit->expects(!$accepted && !$retry ? $this->once() : $this->never())->method('append');
        $service = new Service\ReplicationService(
            $this->createStub(IDBConnection::class), $this->createStub(Service\TopologyService::class),
            $storage, $this->createStub(Service\CryptoService::class), $client, $nodes, $resources,
            $peers, $this->createStub(Db\ShareMapper::class), $queue, $audit,
            $this->createStub(IGroupManager::class), $this->createStub(IManager::class),
            $this->createStub(IUserManager::class), $this->createStub(LoggerInterface::class),
        );

        self::assertSame(['sent' => (int)$accepted, 'failed' => (int)!$accepted], $service->processReplicationQueue());
        self::assertSame($accepted ? 2 : 1, $peer->getSyncedRevision());
        self::assertSame(hash('sha256', $accepted ? 'updated' : 'old'), $peer->getSyncedHash());
    }
}
