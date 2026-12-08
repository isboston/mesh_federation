---
created: 2026-11-28
status: done
tags: [federation, nextcloud_app, deployment, testing, docker, ubuntu]
---

# Deployment & Testing Guide for `mesh_federation`

## 1. Production Installation (Ubuntu 22.04.5 + PHP-FPM 8.2/8.3 + Nginx + PostgreSQL 14+)

1. Prepare the base stack following [nextcloud-ubuntu-22.04-setup.md](nextcloud-ubuntu-22.04-setup.md) on each of the $N$ servers (with OnlyOffice DocumentServer configured with JWT and `autoAssembly`).
2. Copy (or extract from the release archive) `code/mesh_federation` into `/var/www/nextcloud/custom_apps/mesh_federation` owned by `www-data:www-data`.
3. Enable the app and initialize the local node on each server:
   ```bash
   sudo -u www-data php /var/www/nextcloud/occ app:enable mesh_federation
   sudo -u www-data php /var/www/nextcloud/occ mesh:node:init \
     --name="Office-1" \
     --base-url="https://nc1.example.com" \
     --ds-public-url="https://ds1.example.com" \
     --ds-internal-url="http://ds1-vm.corp.local:8080" \
     --ds-jwt-secret="YOUR_DS_JWT_SECRET"
   ```
   This outputs `node_uid`, `public_key`, and `bootstrap_token`.

> [!IMPORTANT] Separate OnlyOffice DS VM with Docker
> In production, Nextcloud runs natively on its own Ubuntu VM, while **DocumentServer runs inside a Docker container on a separate Ubuntu 22.04 VM per site** ("Nextcloud VM + DS VM" pair):
> - `--ds-internal-url` must point to the **DS VM address** and published container port, e.g. `http://ds1-vm.corp.local:8080` (or `http://192.168.10.21:8080`). **Never** use `http://127.0.0.1:8080`, as that points to the Nextcloud VM itself where DS is not running.
> - `--ds-public-url` is the browser-facing DS URL (e.g., `https://ds1.example.com`), used in `direct` mode and as fallback.
> - In `proxy` mode, Nginx upstreams on Nextcloud VMs target `ds_internal_url` (the DS VM) — verify firewall rules allow Nextcloud VM -> DS VM over HTTP/HTTPS + WebSocket. Test from Nextcloud VM: `curl -s http://ds1-vm.corp.local:8080/healthcheck` -> must return `true`.
> - The DS container must be able to reach its local Nextcloud's `base_url` (to download files and post callbacks) — verify from DS VM: `curl -k https://nc1.example.com/index.php/apps/mesh_federation/s2s/v1/health`.
> - JWT secret and `autoAssembly` are configured inside `local-production-linux.json` mounted into the DS container on the DS VM (see Section 2).

4. Link any desired peers (the graph topology is arbitrary):
   ```bash
   sudo -u www-data php /var/www/nextcloud/occ mesh:peer:add \
     --url="https://nc2.example.com" \
     --token="<BOOTSTRAP_TOKEN_OF_NC2>" \
     --mode="proxy"
   ```
5. For private/VPN networks, allow Nextcloud outbound S2S calls to internal addresses:
   ```bash
   sudo -u www-data php /var/www/nextcloud/occ config:system:set allow_local_remote_servers --value=true --type=boolean
   ```
6. For `proxy` mode (proxying peer DS traffic through the local site Nginx), run the one-time helper setup:
   - **From the Web UI:** open **Nginx Proxy -> Apply to Nginx** (the first run prompts once for an OS sudo username/password, installs `mf-nginx-apply`, configures `sudoers`, and adds `include mf-locations.inc` to your Nextcloud vhost; subsequent applies run automatically with zero prompts).
   - **Or via SSH:**
     ```bash
     sudo bash /var/www/nextcloud/custom_apps/mesh_federation/bin/install-nginx-helper.sh
     ```
   - *(Manual alternative without helper:)*
     ```bash
     sudo -u www-data php /var/www/nextcloud/occ mesh:nginx:config --maps | sudo tee /etc/nginx/conf.d/mf-maps.conf > /dev/null
     sudo -u www-data php /var/www/nextcloud/occ mesh:nginx:config --locations | sudo tee /etc/nginx/conf.d/mf-locations.inc > /dev/null

     # ONE-TIME: locate Nextcloud vhost and include .inc inside server{}
     sudo grep -rl 'nc1.example.com' /etc/nginx/sites-enabled/ /etc/nginx/conf.d/
     sudo grep -q 'mf-locations.inc' /etc/nginx/sites-enabled/nextcloud || \
       sudo sed -i '/server_name .*nc1\.example\.com/a\    include /etc/nginx/conf.d/mf-locations.inc;' /etc/nginx/sites-enabled/nextcloud
     sudo nginx -t && sudo systemctl reload nginx
     ```
   The `.inc` extension is mandatory so `include /etc/nginx/conf.d/*.conf;` at `http{}` level does not try to load `location` directives.

### Upgrading the App on Live Production VMs (Without Docker)

> [!IMPORTANT] Scope
> Production nodes run a **native Nextcloud VM** (Ubuntu 22.04 + Nextcloud 31 + PHP-FPM 8.2/8.3 + PostgreSQL 14+ + Nginx, no containers) paired with a **separate Ubuntu 22.04 + Docker DS VM**. `generate_cluster.py` / `bootstrap_cluster.py` and the Docker re-bootstrap instructions below apply **strictly to the Docker dev cluster**, never to production VMs.

Upgrade steps on each production Nextcloud VM:

```bash
# 1. On your workstation, build the portable release tarball (also syncs docs)
python code/build_package.py        # -> code/dist/mesh_federation-<version>.tar.gz

# 2. Upload archive to the server
scp code/dist/mesh_federation-<version>.tar.gz user@nc1:/tmp/

# 3. On the server: replace the app folder (state lives in PostgreSQL, not on disk)
sudo rm -rf /var/www/nextcloud/custom_apps/mesh_federation
sudo tar -xzf /tmp/mesh_federation-<version>.tar.gz -C /var/www/nextcloud/custom_apps/
sudo chown -R www-data:www-data /var/www/nextcloud/custom_apps/mesh_federation

# 4. Enable/upgrade the app and run DB migrations (if any)
sudo -u www-data php /var/www/nextcloud/occ app:enable mesh_federation
sudo -u www-data php /var/www/nextcloud/occ upgrade

# 5. Flush OPcache so PHP-FPM loads updated PHP code
sudo systemctl reload php8.2-fpm    # or php8.3-fpm matching your server
```

Federation state (`mf_nodes`, `mf_resources`, `mf_shares`, Ed25519 keys, `node_uid`) is stored in PostgreSQL and survives directory replacement intact — no re-initialization needed.

**Upgrading DocumentServer itself (separate DS VM with Docker):**
```bash
# on the DS VM
docker pull onlyoffice/documentserver:<tag>     # or onlyoffice/documentserver-unlimited
docker compose up -d                            # recreate container with new image
```
Mounted `local-production-linux.json` (JWT, `autoAssembly`) and TLS certificates persist across container recreations. Afterwards verify `curl -k https://ds1.../healthcheck` -> `true` and reachability from the Nextcloud VM via `ds_internal_url`.

**Refresh the Nginx snippet on every node with `proxy` links after upgrading or changing topology:**
```bash
sudo -u www-data php /var/www/nextcloud/occ mesh:nginx:config > /tmp/mf-snippet.txt
sed -n '1,/^# 2)/p' /tmp/mf-snippet.txt | sed '$d' | sudo tee /etc/nginx/conf.d/mf-maps.conf > /dev/null
sed -n '/^# 2)/,$p' /tmp/mf-snippet.txt | sudo tee /etc/nginx/conf.d/mf-locations.inc > /dev/null
sudo nginx -t && sudo systemctl reload nginx
```

> [!TIP] One-Click UI Apply
> Once the `mf-nginx-apply` helper is installed (see [user-guide.md](user-guide.md#automatic-nginx-config-application-ui-button--auto-apply)), clicking **Apply to Nginx** or toggling `direct` / `proxy` links updates and reloads Nginx automatically without SSH access.

**Post-upgrade checks on each node:**
```bash
sudo -u www-data php /var/www/nextcloud/occ mesh:status          # peers online, versions/links current
curl -k https://nc2.corp.local/mf-ds-proxy/<UID1>/healthcheck    # expected: true (proxy to Master DS)
```

> [!TIP] Rolling Upgrade Order
> Upgrade nodes one by one (peers first then master, or vice versa — the S2S protocol remains compatible across minor releases). While a node upgrades, its users temporarily see `readonly_fallback` for documents hosted on another master; no edits are lost.

---

## 2. Enabling `autoAssembly` in OnlyOffice DocumentServer
On every node in `/etc/onlyoffice/documentserver/local.json` (or mounted `local-production-linux.json` in Docker), enable background `autoAssembly`:
```json
{
  "services": {
    "CoAuthoring": {
      "autoAssembly": {
        "enable": true,
        "interval": "2m",
        "step": "1m"
      }
    }
  }
}
```
This flushes intermediate edits (`status = 6`) to the Master node's disk every ~2 minutes and triggers immediate replication to backup servers even if users keep tabs open all day.

> [!NOTE] DS in Docker on a Separate VM
> Edit the **mounted** `local-production-linux.json` on the DS VM (bound to `/etc/onlyoffice/documentserver/local-production-linux.json` inside the container) and restart the container: `docker restart <ds_container>` (or `docker compose up -d`). Keep `services.CoAuthoring.secret` matching `--ds-jwt-secret` on the paired Nextcloud VM.

---

## 3. Running the Multi-Node Docker Test Cluster
`code/dev-cluster` generates a local testbed for any $N$ servers:

```bash
cd code/dev-cluster

# 1. Generate docker-compose for 5 independent nodes (or --nodes 3, 7, etc.)
python3 generate_cluster.py --nodes 5

# 2. Start containers (PostgreSQL 14 + Redis + Nextcloud 31 FPM + Nginx + Cron + OnlyOffice DS)
docker compose up -d

# 3. Initialize all nodes, link topology in proxy mode, and reload Nginx
python3 bootstrap_cluster.py --nodes 5 --topology partial --mode proxy

# 4. Run integration tests (unified document.key, sharing, and Node-1 failover)
python3 tests/test_mesh_federation.py --nodes 5

# 5. Run extended scenario tests (manual_branch readonly fallback, local resharing, unshare, OCS sync, Nginx apply, EN/RU docs)
python3 tests/test_scenarios.py
```

### Provisioning in VirtualBox (Windows)
To spin up the test cluster inside an isolated Ubuntu VM, use `code/dev-cluster/vm/provision_vm.py`:
```powershell
python code/dev-cluster/vm/provision_vm.py --base-dir "D:\VirtualBox_Vms" --base-port 9080
```
- `--base-port` (default `8080`) shifts host port forwards (`base+1..5` for Nextcloud and `base+101..105` for OnlyOffice DS) if `8081` is already in use.
- On an 8 GB RAM VM, start node groups sequentially (`docker compose up -d nc1-db nc1-redis nc1-app nc1-web nc1-cron ds1`, then `nc2`, `nc3`) to avoid memory spikes when multiple DocumentServer containers initialize together.
- Pass the same port offset to `bootstrap_cluster.py --base-port 9080` and test scripts `--base-port 9080`.

### Re-Bootstrapping a Live Docker Testbed (Code / Topology Updates)

> [!NOTE] VM Layout
> Inside the `mesh-docker` VM, cluster code lives in `/opt/mesh-federation/` (`mesh_federation/` + `dev-cluster/` with `docker-compose.yml` and `generated/`), owned by `ubuntu`, SSH `ubuntu@127.0.0.1:2222`, key `~/.ssh/mesh_docker_ed25519`. Bootstrap and tests invoke `docker compose exec`, so run them **inside the VM**, not directly on the Windows host.

Full update workflow from a Windows host (Git Bash):

```bash
cd /d/projects/federation

# 1. Sync updated app code and scripts to the VM
#    (scp -r overlays directories without disturbing docker-compose.yml or generated/)
scp -i ~/.ssh/mesh_docker_ed25519 -P 2222 -r \
  code/mesh_federation code/dev-cluster \
  ubuntu@127.0.0.1:/opt/mesh-federation/

# 2. SSH into the VM
ssh -i ~/.ssh/mesh_docker_ed25519 -p 2222 ubuntu@127.0.0.1

# 3. Inside the VM: re-run bootstrap matching YOUR cluster flags
cd /opt/mesh-federation/dev-cluster
python3 bootstrap_cluster.py --nodes 3 --topology partial --mode proxy --base-port 9080

# 4. Run full verification suites
python3 tests/test_mesh_federation.py --nodes 3 --base-port 9080
python3 tests/test_scenarios.py --base-port 9080
```

**What re-running `bootstrap_cluster.py` does:**
1. Copies updated app code into each container's `custom_apps/mesh_federation`, enables it, and runs `occ upgrade` (required whenever `<version>` changes in `info.xml`).
2. Re-runs `mesh:node:init` (idempotent: preserves `node_uid`, Ed25519 keys, existing resources, and shares).
3. Re-runs `mesh:peer:add` across topology edges (updates `proxy`/`direct` mode or adds new links).
4. Regenerates Nginx snippets (`mesh:nginx:config`), writes them to `generated/node{i}/nginx/`, and runs `nginx -s reload` inside each `nc{i}-web`.

---

## 4. High-Load Tuning (100+ Concurrent Editors per Node)

When ~100 users per site collaborate on a single spreadsheet (e.g., 300–500 total users simultaneously), all browsers connect to **one Active Master DocumentServer** (in `proxy` mode, through their local site Nginx instances using `upstream keepalive 64`).

### Built-in Optimizations in `mesh_federation`
- **Nginx Upstream Keepalive (`NginxConfigService`):** Generates `upstream mf_ds_<slug>` with `keepalive 64` and `proxy_set_header Connection $mf_proxy_connection` (empty string for HTTP, `upgrade` for WebSocket), eliminating redundant TCP/TLS handshakes on editor bursts.
- **Non-blocking Callback (`OnlyofficeService::handleCallback`):** Calls `fastcgi_finish_request()` when available to return `{"error":0}` to DocumentServer immediately after queuing `mf_sync_queue`, performing peer replication asynchronously after closing the HTTP connection.
- **Zero-RAM Streaming for Large Archives (up to 5 GB+):** Files larger than 4 MiB switch automatically to `transfer_mode: "pull"` (`S2sClient::downloadToTempFile` via `'sink'` + `StorageService::buildDownloadResponse` using `StreamResponse` and `X-Accel-Buffering: no`), verifying `SHA-256` with `hash_file()` without loading multi-GB files into PHP memory. For 5 GB archives in production, set Nginx `client_max_body_size 10G;` (for single WebDAV PUTs), PHP-FPM `request_terminate_timeout = 3600s`, and ensure `/tmp` (`sys_temp_dir`) has free disk space >= largest archive size on peer VMs.
- **Reduced DB Write Churn (`CryptoService::consumeNonce`):** Prunes expired nonces probabilistically (`1/50` requests) instead of executing deletes on every S2S call.

### Required Server Tuning
1. **Master OnlyOffice DocumentServer** (primary bottleneck — single Node.js `docservice` worker per open document):
   - Allocate **8–16+ GB RAM** and **4–8+ vCPU** on any node expected to act as Master for large concurrent sheets.
   - Raise Node.js heap limit (`NODE_OPTIONS="--max-old-space-size=8192"`) and file descriptors (`ulimit -n 65536`).
   - Beyond **~300–500 simultaneous users in a single file**, split workloads across different Master nodes or deploy **OnlyOffice Enterprise Cluster** (Redis + RabbitMQ + shared storage).
2. **Nginx (all nodes in `proxy` mode):**
   - `worker_processes auto;` and `worker_connections 4096;` (or higher).
3. **PHP-FPM (all Nextcloud nodes):**
   - Raise `pm.max_children` from default `5` to `50–80+`, and verify `opcache.enable=1`.
4. **PostgreSQL:**
   - Ensure `max_connections >= 200`.
5. **Capacity Planning for 7–8 Servers & ~300 Users:**
   - **Quorum (`priority_quorum`):** For $K$ resource participants, quorum is $\lfloor K/2 \rfloor + 1$ (4 of 7, or 5 of 8). With an even count (8), an exact 4–4 split pushes both halves into `readonly` (preventing split-brain), so odd participant counts (e.g., 7) are preferred for critical documents.
   - **Distribute Masters:** Publish different heavy spreadsheets on different origin nodes so `docservice` CPU/RAM load spreads evenly.
   - **`autoAssembly` interval:** With 6–7 replication peers, `2m–5m` avoids saturating inter-site links on large `.xlsx` files.

---

## 5. Air-Gapped Deployment (No Internet Access)

`mesh_federation` has **zero external internet dependencies** (no CDN scripts/fonts, no runtime `composer` or `npm`).

### Pre-Staging Artifacts
1. Copy `code/mesh_federation` (or extract the release tarball) into `/var/www/nextcloud/custom_apps/mesh_federation` (`chown -R www-data:www-data`) and run `occ app:enable mesh_federation`.
2. Stage the standard `onlyoffice` app archive if needed for local personal files.
3. For Docker VMs, transfer images offline with `docker save` / `docker load`.

### Mandatory Offline Configuration
1. **Disable outbound internet calls in Nextcloud & allow private/internal networks:**
   ```bash
   sudo -u www-data php /var/www/nextcloud/occ config:system:set has_internet_connection --value=false --type=boolean
   sudo -u www-data php /var/www/nextcloud/occ config:system:set allow_local_remote_servers --value=true --type=boolean
   ```
2. **Internal DNS / `/etc/hosts`:** Every server must resolve `base_url` and `ds_internal_url` (or `ds_public_url`) of all connected nodes.
3. **Corporate Root CA (`ca.crt`) & Self-Signed TLS:**
   If your infrastructure uses a private root CA (`ca.crt`) to sign VM certificates for Nextcloud and OnlyOffice DS, configure trust in **three places** so both **`proxy` and `direct` modes** work seamlessly:
   - **User Workstations / Browsers:** Install `ca.crt` into the OS and browser trusted root CA stores (mandatory for HTTPS `direct` mode so browsers trust `ds_public_url`; in `proxy` mode, browsers talk only to their own Nextcloud).
   - **Nextcloud VM (OS + Nextcloud CA Bundle):** Nextcloud maintains its own `ca-bundle.crt` in addition to the OS store, so run **both**:
     ```bash
     sudo cp ca.crt /usr/local/share/ca-certificates/corp-root-ca.crt
     sudo update-ca-certificates
     sudo -u www-data php /var/www/nextcloud/occ security:certificates:import /usr/local/share/ca-certificates/corp-root-ca.crt
     ```
     *(Alternatively, as a fallback for PHP server-to-server and DS requests, enable `--allow-insecure-tls=1` / **"Allow self-signed HTTPS certificates (S2S / DS)"** in Node Settings — note this only affects server-side PHP calls, not browsers.)*
   - **OnlyOffice DS Container (Separate Docker VM):** Mount both the DS VM's generated TLS certificate and the root `ca.crt` into the DS container so DocumentServer trusts Nextcloud's `https://` endpoint when downloading files and posting callbacks.
4. **Internal NTP:** S2S Ed25519 timestamps and OnlyOffice JWTs require synchronized clocks; configure `systemd-timesyncd` or `chrony` against your internal NTP server.

---

## Related Notes
- [infrastructure-checklist.md](infrastructure-checklist.md)
- [user-guide.md](user-guide.md)
- [architecture-spec.md](architecture-spec.md)
- [onlyoffice-federation-problem-analysis.md](onlyoffice-federation-problem-analysis.md)
- [nextcloud-ubuntu-22.04-setup.md](nextcloud-ubuntu-22.04-setup.md)
