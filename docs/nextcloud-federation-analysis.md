---
created: 2026-11-28
status: done
tags: [federation, nextcloud_app, architecture, ocm, ocs]
---

# Analysis of Nextcloud's Built-in `federation` App

## 1. Separation of Responsibilities in Nextcloud Core
In `nextcloud/server`, federation logic is split across several components:
1. **`apps/federation`** — manages **Trusted Servers**, the handshake, token/secret exchange, and periodic synchronization of system address books (user directories) between instances.
2. **`apps/federatedfilesharing`** — handles **federated file and folder sharing** (`OC\Share20` share providers, remote share creation, WebDAV access proxying).
3. **`ocm-provider` / OCM (Open Cloud Mesh)** — open protocol (`/ocm/notifications`, `/index.php/apps/ocm-provider/...`, `.well-known`) used for cross-server interactions (including sharing and federated Nextcloud Talk chats).

---

## 2. How `apps/federation` Works

### Key Components
- **`TrustedServers` (`apps/federation/lib/TrustedServers.php`)**:
  Manages the list of trusted servers (`oc_trusted_servers` DB table), storing remote instance URL, connection status, `shared_secret`, and `sync_token`.
- **Background job `SyncJob` (`OCA\Federation\SyncJob`)**:
  Executed via `cron.php` to periodically synchronize address books with trusted servers.
- **OCC command `SyncFederationAddressBooks` (`OCA\Federation\Command\SyncFederationAddressBooks`)**:
  `php occ federation:sync-addressbooks` for manual directory sync.
- **OCS API endpoints**:
  Used for server-to-server trust requests (e.g., `/ocs/v2.php/apps/federation/trusted-servers`).

### Trust Handshake Lifecycle
1. An admin on Server A adds Server B's domain under *Admin Settings -> Sharing -> Trusted Servers*.
2. Server A calls Server B to obtain a token and establish a `shared_secret`.
3. Once secrets are exchanged, servers periodically pull each other's system address book so `user@remote-domain.com` autocompletes in the Share dialog.

### UI Connection Statuses
- **Green:** Trust established, secret exchanged, address book syncing.
- **Yellow (orange):** Server reachable, but user directory exchange is stalled (most commonly due to missing `shared_secret` or broken system `cron.php`).
- **Red:** Server unreachable (DNS, TLS/SSL, firewall, reverse-proxy block).

---

## 3. Main Problems and Limitations of Built-in Federation

Based on `apps/federation`'s design and real-world operational failure modes:

1. **Fragile handshake & "permanent yellow status":**
   - `shared_secret` in `oc_trusted_servers` frequently stays `NULL` after adding a server, blocking synchronization.
   - Tightly coupled to healthy system `cron.php` on *both* servers; AJAX cron breaks sync.
2. **Full user-directory exposure (no granularity):**
   - Address-book sync exports the *entire* user list of an instance without flexible per-group or per-role scoping at the protocol level.
3. **Gap between federation address book and real contacts/entities:**
   - Designed strictly for share autocompletion; does not synchronize arbitrary CardDAV contacts, groups, or custom metadata.
4. **Sensitivity to Nextcloud versions and Nginx/WAF rules:**
   - Upgrading one server can break OCS response parsing.
   - Misconfigured Nginx `rewrite` rules or WAFs (e.g., Cloudflare) often block `/ocs/`, `/ocm/`, or `/.well-known/`, returning `403`/`404`/`400`.
5. **No local fallback and asymmetric dependency:**
   - Federated shares physically reside on Server A. If Server A goes offline or changes domain, access on Server B breaks immediately.
6. **Limited extensibility for custom topologies:**
   - Building custom trust, selective resource/user exposure, session routing, or revision-aware replication is impractical inside the rigid `oc_trusted_servers` / address-book model.

---

## 4. Next Steps Used to Design the Custom App
1. Define the scope of the custom federation app:
   - Replace built-in trust/address-book + WebDAV reshare chains with a dedicated peer graph, scoped discovery, signed S2S API (Ed25519), and revision-aware replication.
2. Provision a multi-node Nextcloud + PostgreSQL + Nginx testbed per [nextcloud-ubuntu-22.04-setup.md](nextcloud-ubuntu-22.04-setup.md) and `code/dev-cluster`.
3. Implement the Nextcloud app in `/code/mesh_federation` (`appinfo/info.xml`, `lib/AppInfo/Application.php`, DB migrations, controllers, background jobs, and `occ` commands).
