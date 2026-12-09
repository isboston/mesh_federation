<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version0001Date20261128000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if (!$schema->hasTable('mf_nodes')) {
            $table = $schema->createTable('mf_nodes');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('node_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('display_name', Types::STRING, ['notnull' => true, 'length' => 255]);
            $table->addColumn('base_url', Types::STRING, ['notnull' => true, 'length' => 512]);
            $table->addColumn('ds_public_url', Types::STRING, ['notnull' => true, 'length' => 512, 'default' => '']);
            $table->addColumn('ds_internal_url', Types::STRING, ['notnull' => true, 'length' => 512, 'default' => '']);
            $table->addColumn('public_key', Types::TEXT, ['notnull' => true]);
            $table->addColumn('is_local', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
            $table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'unknown']);
            $table->addColumn('last_seen_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['node_uid'], 'mf_nodes_uid_idx');
        }

        if (!$schema->hasTable('mf_links')) {
            $table = $schema->createTable('mf_links');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('peer_node_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('connection_mode', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'proxy']);
            $table->addColumn('proxy_path_prefix', Types::STRING, ['notnull' => true, 'length' => 128, 'default' => '']);
            $table->addColumn('allow_discovery', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
            $table->addColumn('allowed_groups', Types::TEXT, ['notnull' => false]);
            $table->addColumn('latency_ms', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'pending']);
            $table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['peer_node_uid'], 'mf_links_peer_idx');
        }

        if (!$schema->hasTable('mf_resources')) {
            $table = $schema->createTable('mf_resources');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('resource_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('owner_user', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('local_file_id', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $table->addColumn('local_path', Types::STRING, ['notnull' => true, 'length' => 1024]);
            $table->addColumn('file_name', Types::STRING, ['notnull' => true, 'length' => 255]);
            $table->addColumn('mime_type', Types::STRING, ['notnull' => true, 'length' => 128, 'default' => 'application/octet-stream']);
            $table->addColumn('origin_node_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('active_master_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('epoch', Types::BIGINT, ['notnull' => true, 'default' => 1]);
            $table->addColumn('revision', Types::BIGINT, ['notnull' => true, 'default' => 1]);
            $table->addColumn('session_nonce', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
            $table->addColumn('content_hash', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
            $table->addColumn('failover_mode', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'priority_quorum']);
            $table->addColumn('state', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'synced']);
            $table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['resource_uid'], 'mf_res_uid_idx');
            $table->addIndex(['local_file_id'], 'mf_res_file_idx');
        }

        if (!$schema->hasTable('mf_res_peers')) {
            $table = $schema->createTable('mf_res_peers');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('resource_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('node_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('priority', Types::INTEGER, ['notnull' => true, 'default' => 100]);
            $table->addColumn('synced_epoch', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $table->addColumn('synced_revision', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $table->addColumn('synced_hash', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
            $table->addColumn('last_sync_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['resource_uid', 'node_uid'], 'mf_rp_res_node_idx');
        }

        if (!$schema->hasTable('mf_shares')) {
            $table = $schema->createTable('mf_shares');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('resource_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('target_node_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('principal_type', Types::STRING, ['notnull' => true, 'length' => 16]);
            $table->addColumn('principal_id', Types::STRING, ['notnull' => true, 'length' => 128]);
            $table->addColumn('permissions', Types::INTEGER, ['notnull' => true, 'default' => 15]);
            $table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['resource_uid', 'target_node_uid', 'principal_type', 'principal_id'], 'mf_shares_uniq_idx');
        }

        if (!$schema->hasTable('mf_sync_queue')) {
            $table = $schema->createTable('mf_sync_queue');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('resource_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('target_node_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('epoch', Types::BIGINT, ['notnull' => true]);
            $table->addColumn('revision', Types::BIGINT, ['notnull' => true]);
            $table->addColumn('attempts', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $table->addColumn('next_retry_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $table->addColumn('last_error', Types::TEXT, ['notnull' => false]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['resource_uid', 'target_node_uid'], 'mf_sq_res_target_idx');
            $table->addIndex(['next_retry_at'], 'mf_sq_retry_idx');
        }

        if (!$schema->hasTable('mf_audit_log')) {
            $table = $schema->createTable('mf_audit_log');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('resource_uid', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
            $table->addColumn('event_type', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('actor_node_uid', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
            $table->addColumn('actor_user', Types::STRING, ['notnull' => true, 'length' => 128, 'default' => '']);
            $table->addColumn('details_json', Types::TEXT, ['notnull' => false]);
            $table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $table->setPrimaryKey(['id']);
            $table->addIndex(['resource_uid', 'created_at'], 'mf_audit_res_idx');
        }

        if (!$schema->hasTable('mf_nonces')) {
            $table = $schema->createTable('mf_nonces');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('node_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('nonce', Types::STRING, ['notnull' => true, 'length' => 128]);
            $table->addColumn('expires_at', Types::BIGINT, ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['node_uid', 'nonce'], 'mf_nonce_uniq_idx');
            $table->addIndex(['expires_at'], 'mf_nonce_exp_idx');
        }

        return $schema;
    }
}
