---
created: 2026-11-29
status: done
tags: [federation, nextcloud_app, user_guide, onlyoffice, documentation]
---

# `Mesh Federation` User & Admin Guide

> [!NOTE] Documentation Currency
> This guide covers `mesh_federation` **`0.6.3`** on **Nextcloud 31**, **PHP 8.2/8.3**, **PostgreSQL 14+**, **Nginx**, and **OnlyOffice DocumentServer** (including `onlyoffice-documentserver-unlimited`). Keep this guide updated in lockstep with changes in `/code`.
> Both the Nextcloud web UI and the built-in Documentation tab support instant **RU / EN** language switching in the top-right header.

---

## 1. Purpose & Core Principle

Standard Nextcloud federation paired with multiple independent OnlyOffice DocumentServer instances suffers from lost edits and version rollbacks, because each DocumentServer runs an isolated in-memory session and overwrites the upstream file when the last local user closes their tab.

**`Mesh Federation`** solves this by separating **backup replica storage** from **active editing session coordination**:

```mermaid
flowchart LR
    U1["User on Node-1"] -->|Local DS| DS1["OnlyOffice DS-1 (Active Master)"]
    U2["User on Node-2"] -->|"Nginx /mf-ds-proxy/ (proxy)"| DS1
    U3["User on Node-3"] -->|"Nginx /mf-ds-proxy/ (proxy)"| DS1
    DS1 -->|"Callback status 2 / 6"| NC1["Nextcloud Node-1 (Epoch 1, Rev N)"]
    NC1 -->|"S2S Replication (epoch, rev, sha256)"| NC2["Nextcloud Node-2 (Replica)"]
    NC1 -->|"S2S Replication (epoch, rev, sha256)"| NC3["Nextcloud Node-3 (Replica)"]
```

- **Normal Operation:** Every shared document has one `Active Master` (initially the node where it was published). Users from all sites connect to **one shared session** on that Master's DocumentServer (either directly or via their local Nginx reverse proxy), seeing cursors and changes in real time.
- **Saving / `autoAssembly` (`status = 6` and `status = 2`):** The Master node saves the file to disk, increments `revision`, and pushes replicas to all participating nodes. Any stale packet with a lower `(epoch, revision)` is rejected, preventing rollbacks.
- **Master Failure:** Surviving nodes run a quorum- or priority-based failover to a healthy peer, increment `epoch`, and continue editing from the latest local replica on their own local DocumentServer.

---

## 2. Node Network Setup (Administrators Only)

> [!IMPORTANT] Access Control
> The **Mesh Federation** dashboard (top navigation graph icon and `/apps/mesh_federation/`) is visible and accessible **exclusively to members of the `admin` group**. Regular users work solely through the standard Nextcloud **Files** app.

Open **Mesh Federation** in the Nextcloud top navigation bar and switch to **Nodes & Links**.

![Nodes & Links Tab](assets/02-nodes-topology.png)

### 2.1. Initialize Local Node
Fill in **Local Node Initialization / Settings** on each server:
- **Node Name** — human-readable site label (e.g., `Node-1` or `Office-HQ`).
- **Local Nextcloud Base URL** — URL used by peer Nextcloud servers and your local DocumentServer to reach this Nextcloud over S2S (e.g., `https://nc1.corp.local`).
- **Local OnlyOffice DS Public URL** — browser-facing URL for your DocumentServer (used locally and in `direct` mode).
- **Local DS Internal URL** — backend URL used for `forcesave` calls and Nginx proxy generation. When DS runs in Docker on a **separate VM** (standard production layout), enter that VM's address and published port (e.g., `http://ds1-vm.corp.local:8080`), never `127.0.0.1`.
- **Local DS JWT Secret** — JWT secret configured in this site's DocumentServer (leave empty when updating other fields to retain the stored secret).
- **Enable JWT signing for OnlyOffice DocumentServer** — toggles JWT signing. If JWT is disabled in your DS container, uncheck this option (or pass `--ds-jwt-enabled=0`), and `mesh_federation` will omit JWT signatures from editor config, `ForceSave`, and callback validation.
- **Allow self-signed HTTPS certificates (S2S / DS)** — relaxes TLS verification (`verify => false`) for **server-side** PHP requests (S2S, DS file fetch, and `ForceSave`). Does not affect end-user browsers: for HTTPS `direct` mode with an internal CA, install `ca.crt` on workstations/browsers and run `occ security:certificates:import` on the Nextcloud VM (see [deployment-and-testing.md](deployment-and-testing.md#5-air-gapped-deployment-no-internet-access)).
- **Node Bootstrap Token** — administrative token shared with peers during linking.

Click **Save Local Node**. The header badge updates with `JWT: ON/OFF` and `TLS: strict/relaxed`.

> [!TIP] Initializing & Toggling JWT/TLS via CLI (`occ`)
> ```bash
> # With JWT enabled and strict HTTPS:
> php occ mesh:node:init \
>   --name="Node-1" \
>   --base-url="https://nc1.corp.local" \
>   --ds-public-url="https://ds1.corp.local" \
>   --ds-internal-url="http://ds1-vm.corp.local:8080" \
>   --ds-jwt-secret="YOUR_SECRET" \
>   --ds-jwt-enabled=1 \
>   --allow-insecure-tls=0
>
> # Disable JWT on this node:
> php occ mesh:node:init \
>   --name="Node-1" \
>   --base-url="http://nc1.corp.local" \
>   --ds-public-url="http://ds1.corp.local" \
>   --ds-jwt-enabled=0
> ```

### 2.2. Connecting Peers (Arbitrary Link Graph)
Under **Connect Peer (Arbitrary Graph Link)** you can link any pair of servers without forcing a full mesh or star:
1. Enter **Remote Nextcloud Base URL** and its **Bootstrap Token**.
2. Choose **Peer DocumentServer Access Mode**:
   - **`proxy` (recommended for isolated/VPN sites):** user browsers talk exclusively to their local Nextcloud (`/mf-ds-proxy/<peer_uid>/...`), while local Nginx proxies HTTP and WebSocket frames to the remote DS.
   - **`direct`:** user browsers connect straight to the remote node's `Public URL`.
3. Optionally restrict **Allowed Groups** (comma-separated) so remote discovery exposes only users in those groups instead of the full directory.
4. Click **Perform Handshake & Connect** — both nodes exchange **Ed25519** public keys.

In **Connected Nodes**, you can anytime:
- toggle `proxy` / `direct` mode for any link;
- click **Probe** to test signed S2S reachability and measure round-trip latency (ms);
- click **Delete** to remove a link.

### 2.3. HTTP/HTTPS Mixing & Manual Nginx Snippet Setup
Both **HTTP** and **HTTPS** are supported across any mix of Nextcloud and DS servers:
- If Nextcloud is loaded over `https://` while the local DS `Public URL` uses `http://`, the editor frontend automatically routes the local DS through `/mf-ds-proxy/<local_uid>/` to prevent Mixed Content browser errors.
- If a target DocumentServer uses `https://`, `NginxConfigService.php` automatically adds `proxy_ssl_server_name on;` and `proxy_ssl_verify off;` for TLS/SNI proxying.

You can copy the generated config from the **Nginx Proxy** tab or deploy it via commands on **each Nextcloud VM using `proxy` links**:

```bash
# 1. Generate snippet to file
sudo -u www-data php /var/www/nextcloud/occ mesh:nginx:config > /tmp/mf-snippet.txt

# 2. Split into two files:
#    part before "# 2)" (map + upstream) -> mf-maps.conf (http{} context)
sed -n '1,/^# 2)/p' /tmp/mf-snippet.txt | sed '$d' | sudo tee /etc/nginx/conf.d/mf-maps.conf > /dev/null
#    part from "# 2)" onward (location blocks) -> mf-locations.inc
sed -n '/^# 2)/,$p' /tmp/mf-snippet.txt | sudo tee /etc/nginx/conf.d/mf-locations.inc > /dev/null

# 3. ONE-TIME: locate your Nextcloud vhost file
sudo grep -rl 'nc1.example.com' /etc/nginx/sites-enabled/ /etc/nginx/conf.d/

# 4. ONE-TIME: include mf-locations.inc inside its server{} block
sudo grep -q 'mf-locations.inc' /etc/nginx/sites-enabled/nextcloud || \
  sudo sed -i '/server_name .*nc1\.example\.com/a\    include /etc/nginx/conf.d/mf-locations.inc;' /etc/nginx/sites-enabled/nextcloud

# 5. Test and reload Nginx
sudo nginx -t && sudo systemctl reload nginx
```

> [!IMPORTANT] `.inc` Extension & `^~` Modifier
> Keeping `.inc` prevents `include /etc/nginx/conf.d/*.conf;` at `http{}` level from loading `location` blocks. The `^~` modifier ensures `.js` / `.css` requests for OnlyOffice are never captured by Nextcloud's static-asset regex rules.

### Automatic Nginx Config Application (UI Button & Auto-Apply)

The app can apply generated proxy rules directly to the local server's Nginx via the **Apply to Nginx** button in **Nginx Proxy**, `occ mesh:nginx:apply` (`--status` to inspect), and **auto-apply** whenever local settings, `direct` ↔ `proxy` link modes, or peer links change.

How it works: PHP (`www-data`) writes staged snippets and invokes `/usr/local/sbin/mf-nginx-apply` via `sudo -n`. The helper backs up existing configs to `/var/backups/mf-nginx/<timestamp>/`, installs updated files, validates `nginx -t`, and runs `nginx -s reload` — rolling back automatically on any syntax error.

**One-time setup on each Nextcloud VM (pick either option):**

- **Option A — Directly from the Web UI (with OS password prompt):**
  1. Open **Nginx Proxy** and click **Apply to Nginx**.
  2. If the helper is not yet installed, an authorization form asks once for an **OS administrator (sudo) username and password**.
  3. Using an isolated PTY (`bin/mf-elevate.py`), the app runs `bin/install-nginx-helper.sh`, installs `mf-nginx-apply`, wires `include mf-locations.inc;` into your Nextcloud vhost, and reloads Nginx.
  4. **Credentials are never stored or logged** — once installed, all future topology switches apply automatically with no password required.

- **Option B — One SSH command:**
  ```bash
  sudo bash /var/www/nextcloud/custom_apps/mesh_federation/bin/install-nginx-helper.sh
  ```

> [!NOTE] Security & Docker Dev Cluster
> - The `sudoers` rule permits only `/usr/local/sbin/mf-nginx-apply` with no arguments; paths are locked inside root-owned `/etc/mf-nginx-apply.conf`.
> - In `code/dev-cluster`, where `nc*-app` (PHP) and `nc*-web` (Nginx) live in separate containers, Nginx is applied by `bootstrap_cluster.py` rather than inside the PHP container.

---

## 3. Working with Shared Documents

Switch to **Documents & Sharing**.

![Documents & Sharing Tab](assets/01-resources-tab.png)

### 3.1. Publishing a File to Mesh Federation
1. Under **Publish Local File to Mesh Federation**, select any local file across your root folder or subfolders (use the filter box above the dropdown to narrow by folder path or filename). Both **OnlyOffice formats** (`.xlsx`, `.docx`, `.pptx`, `.csv`, `.ods`, `.odt`, `.odp`, etc.) and **arbitrary files** (`.zip`, `.pdf`, `.txt`, `.png`, `.tar.gz`, etc. up to 5 GB via streaming transfer) are supported.
2. Choose a **Failover Policy**:
   - **`priority_quorum` (recommended for 3+ nodes):** switches Master only with majority quorum among reachable participants, preventing split-brain.
   - **`priority_auto`:** highest-priority reachable node takes over Master without strict quorum (best for 2 nodes; divergence creates conflict copies without overwriting).
   - **`manual_branch`:** disables automatic failover; users on isolated nodes see `Read-Only Fallback` until manually creating an autonomous local branch.
3. Click **Publish to Mesh**.

### 3.2. Granting Access to Users & Groups (Local or Remote)
1. Click **Share** next to a document in **Available Federated Documents**.
2. Select:
   - **Target Node (Peer)** (`Node-2`, or `(This server — local sharing)`);
   - **Principal Type:** `User (user)` or `Group (group)`;
   - **Username or Group ID** — automatically populated as a searchable dropdown list of users or groups from the selected server (both for `(This server — local sharing)` and for connected peers with S2S discovery enabled; includes a refresh `↻` button and manual-entry fallback if a remote peer is offline or discovery is disabled);
   - **Node Failover Priority** (smaller integer = higher priority; origin defaults to `10`, peers commonly `20`, `30`, ...).
3. Click **Send Invitation & Replica**. The remote node receives a replica in `/Federation/`, and matching users see a **`Federation`** folder in Nextcloud **Files**.

### 3.3. Local Resharing, Updating Origin Files, Unsharing & Deletion
- **Automatic update sync from Origin (`NodeWrittenEvent`):** When you overwrite or update a published file on its `Origin` server in Nextcloud **Files** or via WebDAV (for example uploading a newer `archive.zip`, `manual.pdf`, or editing `notes.txt`), `mesh_federation` verifies SHA-256, bumps `revision + 1`, and automatically distributes the update to all peers (files > 4 MiB transfer via zero-RAM S2S streaming pull).
- **Local resharing on a peer node:** An admin on `Node-2` can share a received federated file with additional local users/groups either via **Share** in Mesh Federation or via Nextcloud's built-in **Files** Share dialog (`NextcloudShareListener` automatically syncs standard shares into `mf_shares` and pushes authorization to Active Master).
- **Revoking individual shares (`×`):** Click `×` next to any user/group in **Access (Shares)** (or remove a standard share in Files). Access is revoked cluster-wide and the file disappears from that recipient's `/Federation/`; if zero shares remain on a recipient node, its local replica and resource row are removed completely.
- **Removing a document from Mesh Federation:** Clicking **Delete** in Actions unpublishes the resource, revokes all shares, and removes peer replicas while preserving the original file on `Origin`. Deleting the original file inside **Files** on `Origin` automatically triggers `BeforeNodeDeletedEvent` to clean up all peer replicas.

---

## 4. Real-Time Co-Editing

- **Regular Users:** Open **Files -> `Federation`** and click any document to enter the live OnlyOffice co-editing session directly (header displays title, `Master / Epoch / Mode / State` badges, Refresh, and Back to Files).
- **Administrators:** Can open documents from `Federation` or click **Open in OnlyOffice** in Mesh Federation (additionally accessing `ForceSave Now`, `Check / Take Over Master`, and `Autonomous Branch`).

### How the App Chooses Which DocumentServer Opens a File

Short version: **standard personal files open on the site's local OnlyOffice; federated files always open on Active Master's OnlyOffice** (every site joins one shared DS session). A peer's local DS only serves federated files during read-only fallback or autonomous branching.

1. **Standard (non-federated) files** continue using Nextcloud's built-in `onlyoffice` app as usual.
2. **Federated files (`/Federation/`):**
   - **OnlyOffice-editable formats** (`.xlsx`, `.docx`, `.pptx`, `.csv`, `.odt`, etc., flagged with badge `OnlyOffice`) are intercepted in Files UI by `js/files-action.js`, redirecting to `/apps/mesh_federation/editor/{resourceUid}` backed by `OnlyofficeService::resolveSessionForUser`.
   - **Other formats (`File Sync` mode — `.pdf`, `.txt`, `.zip`, `.png`, etc.)** are **not intercepted**: clicking them in Nextcloud **Files -> `Federation`** opens Nextcloud's built-in PDF viewer, Text editor, image viewer, or file download directly. In the Mesh Federation dashboard, these rows provide **Download** (streamed zero-RAM `/api/v1/resources/{uid}/download`) and **Open in Files** actions.
3. **`resolveSessionForUser` flow:**
   - **User on Master:** builds local config (`connection_mode = local`) pointing directly to Master's DS.
   - **User on Peer:** queries Master over Ed25519 S2S (`POST /s2s/v1/resources/{uid}/session`) as `node_uid:user_id`. Master issues the shared `document.key`, Master download URL, Master `callbackUrl`, and Master DS JWT. Browser connects in `direct` or `proxy` mode.
4. **Saving:** Master DS posts `status = 2/6` callbacks to Master -> `handleCallback` verifies SHA-256, bumps `revision + 1` on change, and enqueues replication to peers. Clicking ForceSave on a peer proxies to Master over S2S.
5. **Read-Only Fallback (`manual_branch` / no quorum):** If Master is unreachable and automatic promotion does not apply, peers serve local replicas on their local DS in read-only mode (`mode: view`, `edit: false`, key suffix `_ro`). Editing resumes once Master returns or when an autonomous branch is explicitly created.

### `direct` vs `proxy` Traffic Modes (3-Node Example)

Example: **Server-1 = Master** (`nc1` + `ds1`), **Server-2** (`nc2` + `ds2`), **Server-3** (`nc3` + `ds3`).

> [!IMPORTANT] Key Takeaway
> In **both** modes, editing executes on **`ds1`**. Setting a link to `direct` vs `proxy` changes **only** the network path the browser uses to reach `ds1`. Local `ds2` and `ds3` do not participate during normal collaborative editing.

#### `direct` Mode — Browser Connects Straight to Master DS
Browser on Site 2 can resolve and reach `ds1` directly (HTTPS + WebSocket allowed):

```text
SITE 2                              SITE 1 (Master)
──────                              ───────────────
Admin-2 Browser
   │
   │ 1. Click file in Files
   ▼
NC-2 ──── 2. S2S session request ─────► NC-1
   ◄────── 3. Config: "connect to ds1" ─┘
   │
   │ 4. Browser loads editor & WebSocket directly:
   └──────────────────────────────────► DS-1
                                          │ 5. Fetches file from NC-1
                                          │ 6. Posts save callbacks to NC-1
                                          ▼
                                         NC-1 ── 7. Replicates file ──► NC-2, NC-3
```

#### `proxy` Mode — Local Nginx Proxies to Master DS
Browser on Site 2 can reach **only its own server (`nc2`)**, while `nc2` can reach `ds1` server-to-server:

```text
SITE 2                                     SITE 1 (Master)
──────                                     ───────────────
Admin-2 Browser
   │
   │ 1. https://nc2.corp.local/mf-ds-proxy/UID1/web-apps/...
   │ 2. wss://nc2.corp.local/mf-ds-proxy/UID1/doc/...  (WebSocket)
   ▼
Nginx on NC-2
   │  Strips /mf-ds-proxy/UID1/ prefix and proxies:
   └──── 3. http://ds1/web-apps/... ───────► DS-1
         http://ds1/doc/... (WebSocket)       │
                                              │ 4. Fetches file from NC-1
                                              │ 5. Posts callbacks to NC-1
                                              ▼
                                             NC-1 ── 6. Replicates file ──► NC-2, NC-3
```

#### Choosing Between Modes
- **`direct`:** Browsers across all sites can reach every DS (flat corporate network + internal root CA installed on endpoints). Less Nginx proxy load.
- **`proxy`:** Segmented networks / NAT / firewalls where workstations access only their local Nextcloud.

Modes are configured **per link** (`nc2 <-> nc1` can use `proxy` while `nc3 <-> nc1` uses `direct`).

### Master Node vs Peer Proxy Screenshots

On `Active Master` (`Node-1`), the session opens locally (`Mode: local`):

![OnlyOffice Editor on Node-1](assets/03-editor-node1.png)

On `Node-2` at the exact same moment, the **same session** on `DS-1` opens transparently through local Nginx (`Mode: proxy`):

![OnlyOffice Editor on Node-2 in proxy mode](assets/04-editor-node2-proxy.png)

### Editor Top Status Bar

| Element | Purpose |
| --- | --- |
| `Master: Node-X` | Displays which server currently hosts the live editing session |
| `Epoch: E / Rev: R` | Current ownership epoch and monotonic saved file revision |
| `Mode: local / proxy / direct` | Browser-to-DocumentServer connection mode |
| State (`synced` / `editing` / `readonly` / `conflict`) | Current resource state on this node |
| **ForceSave Now** | Flushes in-memory DS edits to Master disk (`status = 6`) and triggers immediate peer replication |
| **Check / Take Over Master** | Probes Master reachability and runs Failover if Master is down |
| **Autonomous Branch** | Forks an isolated local copy (`(autonomous YYYYMMDD_HHMMSS)`) on local DS when disconnected |
| **Back to Mesh** | Returns to the Mesh Federation dashboard |

---

## 5. Failure Handling, Conflicts & Node Recovery

```mermaid
stateDiagram-v2
    [*] --> Synced: Publish / Replication
    Synced --> Editing: Open Session on Master DS
    Editing --> Synced: Close (status 2) + Replicate Rev+1
    Synced --> FailoverCheck: Master Unreachable
    FailoverCheck --> NewMaster: Quorum Reached (Epoch+1)
    FailoverCheck --> ReadOnly: No Quorum (Minority)
    ReadOnly --> AutonomousBranch: Click "Autonomous Branch"
    NewMaster --> Conflict: Split-brain (Different SHA-256 in same Epoch)
```

- **Standard Master Failure (`priority_quorum`):** `Node-2` detects `Node-1` unreachable, polls live participants, achieves majority quorum ($\lfloor K/2 \rfloor + 1$), promotes `epoch` (`e1 -> e2`), becomes `Active Master`, and re-opens the latest replica on `DS-2`.
- **Isolated Minority:** Transitions safely to `readonly` (or user explicitly creates an **Autonomous Branch**).
- **Node Recovery:** Stale nodes cannot overwrite higher `(epoch, revision)`. If divergent content arrives at identical `(epoch, revision)` with different `SHA-256`, a conflict copy `<name> (conflict <node> <time>).<ext>` is saved side-by-side and the resource enters `conflict` state.

---

## 6. Local Editing via Built-in `onlyoffice`
When Nextcloud's standard **`onlyoffice`** connector is installed alongside `mesh_federation`, regular non-federated files open on each server's local DS as normal, while federated multi-site files route through `Mesh Federation`.

---

## 7. CLI (`occ`) & Background Jobs Reference

| Command / Job | Purpose |
| --- | --- |
| `php occ mesh:node:init` | Initialize or update node settings (`--ds-jwt-enabled`, `--allow-insecure-tls`, keys) |
| `php occ mesh:peer:add` | Connect a peer node by URL and bootstrap token |
| `php occ mesh:status` | Output JSON with local node status, links, and resources |
| `php occ mesh:sync` | Manually drain the `mf_sync_queue` replication queue |
| `php occ mesh:failover <resourceUid> [--force-local]` | Probe Master or force promotion of current node |
| `php occ mesh:nginx:config [--maps\|--locations]` | Print full Nginx snippet, `mf-maps.conf` (`--maps`), or `mf-locations.inc` (`--locations`) |
| `php occ mesh:nginx:apply [--status]` | Apply Nginx config via privileged helper (or check helper & last apply status) |
| `HealthCheckJob` (every 2 min) | Periodic peer reachability probe and latency measurement |
| `SyncQueueJob` (every 1 min) | Retry pending replica deliveries to peers that were temporarily offline |
| `AutoForceSaveJob` (every 3 min) | Safety-net `forcesave` for open active sessions on Master nodes |

> [!TIP] High-Load & Air-Gapped Deployments
> Use the `upstream keepalive` layout (`mf-maps.conf` in `http{}` + `mf-locations.inc` in `server{}`) tuned per [deployment-and-testing.md](deployment-and-testing.md#4-high-load-tuning-100-concurrent-editors-per-node), and follow [deployment-and-testing.md](deployment-and-testing.md#5-air-gapped-deployment-no-internet-access) for offline environments and internal `ca.crt` setup.

---

## Related Notes
- [architecture-spec.md](architecture-spec.md) — internal architecture, DB schema, and S2S protocol.
- [deployment-and-testing.md](deployment-and-testing.md) — Ubuntu deployment, Docker test cluster, tuning, and air-gapped CA guide.
- [onlyoffice-federation-problem-analysis.md](onlyoffice-federation-problem-analysis.md) — root-cause analysis of stock federation data loss.
- [nextcloud-ubuntu-22.04-setup.md](nextcloud-ubuntu-22.04-setup.md) — Nextcloud + Nginx + PHP-FPM + PostgreSQL setup.
