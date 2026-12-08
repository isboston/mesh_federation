---
created: 2026-11-28
status: done
tags: [federation, nextcloud_app, architecture, specification, onlyoffice, mesh]
---

# Architecture Specification: `mesh_federation` (Flexible Federation for $N$ Nextcloud + OnlyOffice Nodes)

## 1. System Goals
Build a native Nextcloud application providing:
1. **Arbitrary scalable topology of $N$ independent `(Nextcloud + PostgreSQL + Redis + OnlyOffice DocumentServer)` nodes** ($N \ge 2$, arbitrary links between pairs or groups of servers: star, full mesh, or partial mesh).
2. **Reliable Real-Time Co-editing** without lost edits or version rollbacks.
3. **High Availability (Failover)** on failure of any node (including the origin node) via revision-aware replication and safe `Master` coordinator promotion.
4. **Granular access and visibility control** without the pitfalls of built-in `apps/federation` (no blind export of the full address book, no fragile `oc_trusted_servers` with `shared_secret = NULL`, and no double WebDAV reshare chains).

### 1.1. Target Production Deployment
Each federation site in production consists of **two separate virtual machines**:
- **Nextcloud VM:** Ubuntu running a native stack of **Nextcloud 31**, **PHP 8.2/8.3 (PHP-FPM)**, **PostgreSQL 14+**, and **Nginx** (no Docker; the `mf-nginx-apply` helper runs directly here).
- **OnlyOffice DS VM:** A separate **Ubuntu 22.04** VM with **Docker** running the **OnlyOffice DocumentServer** container.
- Consequently, `ds_internal_url` points to the DS VM network address (for example `http://ds1-vm.corp.local:8080`), never `127.0.0.1`, while `code/dev-cluster` emulates this split using separate `nc{i}-*` and `ds{i}` services on `mesh_net`.

---

## 2. Core Architectural Principles

### 2.1. Per-Resource Authority (Document-Level Coordinator)
In an arbitrary server graph, a single global "primary server" is not required. Each shared document/folder (`resource_uid`) tracks:
- `origin_node_id` — the node that originally published the resource;
- `active_master_node_id` — the node whose `DocumentServer` **currently** hosts the live real-time editing session for that document;
- `epoch` — monotonically increasing ownership counter incremented on `Master` changes;
- `revision` — monotonically increasing version counter within the current `epoch`;
- `content_hash` — `SHA-256` digest of the file.

### 2.2. Single Source of Truth During Editing (Single Active DS Session)
When a user on any node `Node X` opens a shared document:
1. If `active_master_node_id == Node X`: the session opens directly on local `DS_X`.
2. If `active_master_node_id == Node Y` (`Node Y` reachable):
   - `Node X` requests session parameters from `Node Y` over the signed S2S channel.
   - `Node Y` returns a unified `document.key` (deterministically derived from `(resource_uid, epoch, session_nonce)`, rotated only after session close `status = 2` or on `epoch` change, never on intermediate `ForceSave`), a download URL on `Node Y`, the URL of `DS_Y`, a JWT signed with `DS_Y`'s secret, and a `callbackUrl` pointing directly to `Node Y`. When handling callbacks, the file download URL from DS is automatically rewritten to Master's `ds_internal_url`, and `ForceSave` triggers from peer nodes are delegated to Master over S2S.
   - If browsers on site `X` cannot reach `DS_Y` directly (air-gapped segment / NAT), `Node X`'s Nginx transparently proxies static assets and WebSockets to `DS_Y` (`proxy` mode is configured per link).
   - **Result:** All users across all connected servers collaborate inside **one** session on `DS_Y`.

### 2.3. Saving & Revision-Aware Replication (`Epoch` and `Rev`)
The `(epoch, revision)` pair forms a monotonically increasing version vector: **`epoch`** tracks ownership (`Active Master`) changes, and **`revision`** (`Rev`) tracks saved file versions within the current epoch.

1. **Initial state (publish):** `epoch = 1`, `revision = 1`, random `session_nonce`.
2. **Incrementing `Rev` (`revision`) on save:**
   - Enable `autoAssembly` (`status = 6`) in `DS` and periodic/on-demand `forcesave` via Command Service (`POST /command`).
   - The callback handler on `active_master` (`Node Y`, `OnlyofficeService::handleCallback`) verifies the JWT from `DS_Y` and accepts saves only if this node is still `active_master`.
   - On `status = 6` (`ForceSave` — `autoAssembly`, `AutoForceSaveJob`, or editor button) and `status = 2` (`MustSave` — last editor closing the tab), the file is downloaded from DS and hashed with `SHA-256`; if content changed (`!hash_equals`), the file is atomically updated in Nextcloud Storage and **`revision` increments by `+1`**.
   - On `status = 6`, `session_nonce` stays unchanged (live co-editing continues uninterrupted); on `status = 2`, **`session_nonce` rotates** so the next session receives a fresh `document.key`.
   - After updating, replication jobs are queued in `mf_sync_queue` for all participant nodes of that `resource_uid`.
3. **Incrementing `Epoch` (`epoch`) on Master change:**
   - On `Active Master` failover or manual promotion (`FailoverService::promoteLocalToMaster`), the new leader sets **`epoch = old_epoch + 1`** (preserving current `revision`), **rotates `session_nonce`** (issuing a new `document.key` to isolate old sessions), and broadcasts `master-announce` plus the latest replica to peers.
4. **Anti-rollback and split-brain protection on peer nodes (`Node X`):**
   - A replica is accepted **only if** `(incoming.epoch > local.epoch)` or `(incoming.epoch == local.epoch && incoming.revision > local.revision)`. Older payloads are rejected (`rejected_stale`).
   - If `(incoming.epoch == local.epoch && incoming.revision == local.revision)` while `SHA-256` differs, `STATE_CONFLICT` is recorded and a conflict copy is written without overwriting.
5. External `rclone` jobs may still run alongside as cold backups into an isolated backup directory without touching active Nextcloud files.

### 2.4. Flexible Failover, Read-Only Fallback & Split-Brain Protection
Each resource specifies a `failover_policy`:
1. **`priority_quorum` (Recommended for 3+ connected nodes):**
   - Participant nodes have numeric priorities (lower number = higher priority). When `Master` stops responding (heartbeat / probe timeout), live nodes verify quorum ($\lfloor K/2 \rfloor + 1$ out of $K$ resource participants).
   - The highest-priority reachable node with quorum promotes `epoch = old_epoch + 1`, becomes the new `active_master`, and opens the document on its local `DS` from its latest replica.
   - An isolated minority cannot become master and enters `Read-Only Fallback`.
2. **`priority_auto` (Maximum availability on 2-node or chained links):**
   - The highest-priority reachable node takes over `epoch + 1` without waiting for strict quorum once `Master` is unreachable past threshold $T_{failover}$. When the old `Master` returns and divergent edits are detected, overwrite protection creates a conflict copy.
3. **`manual_branch` (Manual autonomous branch):**
   - Automatic `Master` takeover is disabled. When `Master` goes offline, peer nodes enter `Read-Only Fallback` until a user or admin explicitly creates an autonomous local branch (a separate fork edited on local `DS` that never overwrites the main file upon reconnection).
4. **`Read-Only Fallback` mechanism (`OnlyofficeService::resolveSessionForUser`):**
   - If `Master` is unreachable and no takeover happens (`manual_branch_required` or `no_quorum`) while a local replica exists, a `status = "readonly_fallback"` session is issued (`connection_mode = "local_readonly"`, `editorConfig.mode = "view"`, `document.permissions.edit = false`), opening the local copy on the local `DocumentServer`.
   - When `Master` recovers, resource state automatically returns from `readonly` to `synced`, and editing resumes on `Active Master`.

### 2.5. Local Resharing, Unsharing & Resource Deletion Sync
- Once a peer (`Node-1` -> `Node-2`) receives a resource, `Node-2`'s admin can share it with local users/groups either through `Mesh Federation` or via standard Nextcloud Files (OCS Share API).
- `NextcloudShareListener` (`ShareCreatedEvent` / `ShareDeletedEvent`) automatically syncs local Nextcloud shares on federated files with `mf_shares` and notifies `Active Master` and peers so `Active Master` authorizes OnlyOffice sessions for those users.
- Revoking individual shares works via the `Mesh Federation` UI ("Access (Shares)" column, `DELETE /api/v1/resources/{uid}/shares/{shareId}`), S2S `/s2s/v1/resources/{uid}/unshare`, or standard Nextcloud share revocation, removing the file from recipients' `/Federation/` folder (if no shares remain on a recipient node, that node's local replica and resource row are deleted too).
- Full unpublishing is supported via the **Delete** button in the UI (`DELETE /api/v1/resources/{uid}` + S2S `/s2s/v1/resources/{uid}/delete`), and automatically when deleting the source file in Nextcloud Files (`NextcloudFileListener` on `BeforeNodeDeletedEvent`). `StorageService::readContent` ignores `/files_trashbin/` paths so deleted documents cannot be opened.

---

## 3. Server-to-Server (S2S) Security
- Each node generates an asymmetric **Ed25519** keypair on initialization (`sodium_crypto_sign_keypair`, built into PHP 7.2+/8.x).
- When linking two nodes, admins exchange `node_id`, URL, and public keys (via a one-time/admin `bootstrap_token`).
- Every S2S request is signed with:
  - Headers `X-MF-Node-Id`, `X-MF-Timestamp`, `X-MF-Nonce`, `X-MF-Signature` (Ed25519 signature over `METHOD + PATH + TIMESTAMP + NONCE + SHA256(BODY)`);
  - Replay protection via a ±60s timestamp window and nonce tracking in Redis/DB.

---

## 4. Database Schema (PostgreSQL / Nextcloud Migrations)
Table prefix: `oc_mf_*`:
1. `mf_nodes`: `id`, `node_uid` (UUID), `display_name`, `base_url`, `ds_public_url`, `ds_internal_url`, `public_key`, `is_local`, `status`, `last_seen_at`, plus JWT/TLS settings.
2. `mf_links`: `id`, `peer_node_uid`, `connection_mode` (`direct` | `proxy`), `allow_user_discovery` (bool), `allowed_groups_json`, `status`, `latency_ms`.
3. `mf_resources`: `id`, `resource_uid` (UUID), `local_file_id`, `local_path`, `origin_node_uid`, `active_master_node_uid`, `epoch` (bigint), `revision` (bigint), `content_hash`, `failover_mode`, `state` (`synced` | `editing` | `readonly` | `conflict` | `autonomous`), `updated_at`.
4. `mf_resource_participants`: `id`, `resource_uid`, `node_uid`, `priority` (int), `last_synced_epoch`, `last_synced_revision`, `last_synced_hash`, `last_sync_at`.
5. `mf_shares`: `id`, `resource_uid`, `target_node_uid`, `principal_type` (`user` | `group`), `principal_id`, `permissions` (read/write/reshare/admin).
6. `mf_sync_queue`: `id`, `resource_uid`, `target_node_uid`, `epoch`, `revision`, `attempts`, `next_retry_at`, `last_error`.
7. `mf_audit_log`: `id`, `resource_uid`, `event_type`, `actor_node_uid`, `actor_user`, `details_json`, `created_at`.

---

## 5. Implemented Stages in `/code` (Current as of `0.6.1`)
- **Stage 1:** Nextcloud app skeleton (`code/mesh_federation`) + local multi-node Docker testbed (`code/dev-cluster`: $N$ nodes of Nextcloud + PostgreSQL + Redis + OnlyOffice DS + Nginx) and VirtualBox provisioning script (`code/dev-cluster/vm/provision_vm.py`).
- **Stage 2:** S2S cryptography (Ed25519), node and arbitrary link graph registry (`mf_nodes`, `mf_links`), CLI (`occ mesh:*`), Admin UI, and Nginx automation (`mf-nginx-apply`, `install-nginx-helper.sh`, `mf-elevate.py`, `occ mesh:nginx:apply`).
- **Stage 3:** Federated resource registry (`mf_resources`), granular sharing with Nextcloud share sync (`NextcloudShareListener`), unshare & deletion sync (`BeforeNodeDeletedEvent`), and anti-rollback replication (`epoch`/`revision`/`sha256`).
- **Stage 4:** OnlyOffice integration (`document.key`, delegated opening on `Master DS`, `proxy`/`direct` modes, callbacks `status 2/6`, Command Service `forcesave`, editor status bar for admins and users, bilingual `RU | EN` UI & docs).
- **Stage 5:** Failover engine (healthcheck, quorum/priority, `readonly_fallback`, `epoch` rotation, autonomous branches, and conflict resolution) + automated integration and scenario test suites (`test_mesh_federation.py`, `test_scenarios.py`).

---

## Related Notes
- [user-guide.md](user-guide.md)
- [deployment-and-testing.md](deployment-and-testing.md)
- [nextcloud-ubuntu-22.04-setup.md](nextcloud-ubuntu-22.04-setup.md)
- [nextcloud-federation-analysis.md](nextcloud-federation-analysis.md)
- [onlyoffice-federation-problem-analysis.md](onlyoffice-federation-problem-analysis.md)
