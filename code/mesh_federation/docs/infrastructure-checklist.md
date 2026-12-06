---
created: 2026-12-02
status: done
tags: [federation, infrastructure, checklist, pfsense, nginx, onlyoffice, nextcloud]
---

# Infrastructure Readiness Checklist for `Mesh Federation`

> [!NOTE] Purpose
> Step-by-step verification of networking, **pfSense** gateways, **DNS**, **Nginx**, **PHP-FPM**, **PostgreSQL**, **OnlyOffice DocumentServer**, and `mesh_federation` before production rollout (including air-gapped environments).

---

## 1. Time, DNS & System Resources (Every Server)

### 1.1. Time Synchronization (NTP)
S2S signatures (`Ed25519` + timestamp/nonce) and OnlyOffice JWT tokens require synchronized clocks across all nodes.
```bash
timedatectl status
chronyc tracking   # or ntpq -p
```
- **Pass criteria:** Clock skew across servers is within a few seconds; `System clock synchronized: yes`.

### 1.2. Domain Name Resolution (Split-DNS / `/etc/hosts`)
Every server must resolve hostnames of **all** peer Nextcloud and DocumentServer VMs (both from client workstations and from server-to-server PHP/Docker processes).
```bash
getent hosts nc1.corp.local ds1.corp.local nc2.corp.local ds2.corp.local
```
- **Pass criteria:** All hostnames resolve without timeout to the expected internal/gateway IPs.

### 1.3. OS Limits & Sizing Under Load
- On servers expecting 50–100+ concurrent editors on a single document:
  ```bash
  ulimit -n   # target 65536 in Nginx and DocumentServer units/containers
  free -h
  nproc
  ```
- **Pass criteria:** For a Master DocumentServer handling ~300 concurrent users in one spreadsheet, allocate **8–16+ GB RAM** and **4–8+ vCPU**, with `NODE_OPTIONS="--max-old-space-size=8192"`.

---

## 2. Network & pfSense Gateways (Inter-Site)

### 2.1. S2S Route Reachability Between Servers
From each server, test reachability of peer Nextcloud instances by hostname:
```bash
curl -ik https://nc2.corp.local/index.php/apps/mesh_federation/s2s/v1/health
```
*(If servers use internal/self-signed TLS, import `ca.crt` into Nextcloud and/or enable `--allow-insecure-tls=1` in `mesh_federation`.)*
- **Pass criteria:** HTTP response arrives from Nextcloud (no `Connection refused`, `Timeout`, or pfSense block).

### 2.2. DocumentServer Reachability Across Sites
From a peer server, test the target DS healthcheck:
```bash
curl -k https://ds1.corp.local/healthcheck
```
- **Pass criteria:** Returns `true` with HTTP `200`.

### 2.3. WebSockets & Timeouts on pfSense (HAProxy / Reverse Proxy)
If a reverse proxy runs on pfSense in front of Nextcloud or DS:
- Allow `Upgrade: websocket` and `Connection: Upgrade` header passthrough.
- Set tunnel/backend timeouts (`timeout tunnel`, `server timeout`) to at least **`3600s`** (otherwise OnlyOffice WebSocket sessions disconnect repeatedly).
- When terminating TLS on pfSense, pass `X-Forwarded-Proto: https` and `X-Forwarded-Host`.

---

## 3. Nextcloud, `config.php`, PHP-FPM & PostgreSQL

### 3.1. Verify `config.php` & TLS Trust
Run the built-in config check on each node:
```bash
sudo -u www-data php /var/www/nextcloud/occ mesh:config:check --offline
```
Additionally verify in `/var/www/nextcloud/config/config.php`:
- `trusted_domains` includes the local node's domain name (e.g., `nc1.corp.local`);
- `'overwriteprotocol' => 'https'` is set if TLS terminates upstream on pfSense;
- `'allow_local_remote_servers' => true`;
- `'has_internet_connection' => false` (for air-gapped environments).
- For private/corporate certificates signed by your internal root `ca.crt`:
  - `ca.crt` is trusted by the OS (`update-ca-certificates`) **AND** imported into Nextcloud (`sudo -u www-data php /var/www/nextcloud/occ security:certificates:import ...`), or `--allow-insecure-tls=1` is enabled for server-side requests;
  - Generated server certificates and root `ca.crt` are mounted into the OnlyOffice DS container on the DS VM;
  - `ca.crt` is installed on user workstations and browsers (mandatory for HTTPS `direct` mode).

### 3.2. PHP-FPM & OPcache
```bash
php -i | grep -E "opcache.enable|memory_limit"
grep -E "pm\.max_children|pm =" /etc/php/*/fpm/pool.d/www.conf
```
- **Pass criteria:** `opcache.enable => On`, `pm.max_children` raised from default `5` to **`40–80+`** according to site load, `memory_limit >= 512M`.

### 3.3. PostgreSQL
```bash
sudo -u postgres psql -c "SHOW max_connections;"
```
- **Pass criteria:** `max_connections >= 150..200` (headroom for PHP-FPM workers + cron).

### 3.4. Nextcloud System Cron
Background jobs `HealthCheckJob`, `SyncQueueJob`, and `AutoForceSaveJob` run via Nextcloud system cron:
```bash
sudo crontab -u www-data -l
```
If missing, add `cron.php` and switch Nextcloud to Cron mode:
```bash
(sudo crontab -u www-data -l 2>/dev/null; echo '*/5 * * * * php -f /var/www/nextcloud/cron.php') | sudo crontab -u www-data -
sudo -u www-data php /var/www/nextcloud/occ background:cron
```
- **Pass criteria:** `cron.php` runs every 1–5 minutes, and **Cron** mode is active in Nextcloud Admin Settings.

---

## 4. Nginx (`proxy` Mode & `upstream keepalive`)

On each node after linking peers:
1. Generate the current snippet:
   ```bash
   sudo -u www-data php /var/www/nextcloud/occ mesh:nginx:config
   ```
2. Verify `map` and `upstream` (`keepalive 64`) live in `http{}` (`/etc/nginx/conf.d/mf-maps.conf`), and `location ^~ /mf-ds-proxy/...` lives inside `server{}` (`/etc/nginx/conf.d/mf-locations.inc`):
   ```bash
   ls -l /etc/nginx/conf.d/mf-maps.conf /etc/nginx/conf.d/mf-locations.inc
   sudo grep -Rn 'mf-locations.inc' /etc/nginx/sites-enabled/ /etc/nginx/conf.d/   # must be included inside server{}
   grep -n 'worker_connections' /etc/nginx/nginx.conf
   ```
   If missing, run the helper setup from [deployment-and-testing.md](deployment-and-testing.md#1-production-installation-ubuntu-22045--php-fpm-8283--nginx--postgresql-14) or use **Apply to Nginx** in the Web UI (see [user-guide.md](user-guide.md#automatic-nginx-config-application-ui-button--auto-apply)).
3. Test Nginx syntax and proxy reachability to every peer:
   ```bash
   sudo nginx -t
   curl -k https://nc1.corp.local/mf-ds-proxy/<NODE2_UID>/healthcheck
   ```
- **Pass criteria:** `nginx -t` succeeds, proxied `healthcheck` returns `true` (`HTTP 200`), and `nginx.conf` has `worker_connections 4096;` (or higher).

---

## 5. OnlyOffice DocumentServer (Separate Ubuntu 22.04 + Docker VM)

1. **VM Separation (Nextcloud VM vs DS VM):**
   - Nextcloud (Ubuntu + Nextcloud 31 + PHP 8.2/8.3 + PostgreSQL 14+ + Nginx) and OnlyOffice DocumentServer (Ubuntu 22.04 + Docker DS container) run on **separate VMs**.
   - `--ds-internal-url` in `mesh_federation` must point to the DS VM address/port (e.g., `http://ds1-vm.corp.local:8080`), **not** `127.0.0.1`.
   - From the Nextcloud VM, confirm DS reachability: `curl -s http://ds1-vm.corp.local:8080/healthcheck` -> `true`.
2. **JWT Mode Matches `mesh_federation`:**
   - Either JWT is enabled in both DS (`local-production-linux.json` inside container) and `mesh_federation` (`--ds-jwt-enabled=1` with identical secret);
   - Or disabled on both sides (`--ds-jwt-enabled=0`).
3. **`autoAssembly` Enabled** in the mounted `local-production-linux.json`:
   ```json
   "autoAssembly": { "enable": true, "interval": "2m", "step": "1m" }
   ```
4. **DS VM -> Nextcloud VM Reverse Reachability:** The DocumentServer container must be able to reach its local Nextcloud's `base_url` (to download files from `onlyoffice/download/...` and deliver callbacks to `onlyoffice/callback/...`).

---

## 6. Final Module Verification (`mesh_federation`)

1. **Topology status on every node:**
   ```bash
   sudo -u www-data php /var/www/nextcloud/occ mesh:status
   ```
   - All peers are `online`, `latency_ms` is healthy, links match intended `proxy`/`direct` mode.
2. **End-to-end user test:**
   - Non-admin users on peer servers **do not see** the `Mesh Federation` top-bar icon and get `403` on `/apps/mesh_federation/`.
   - Admin publishes a test `.xlsx` on Server-1 (`manual_branch` or `priority_quorum`) and shares it with a user/group on Server-2..N.
   - Recipients on all servers see the **`Federation`** folder in Nextcloud **Files**.
   - Clicking the file in `Federation` opens OnlyOffice; cursors from users across different servers appear in real time, and after closing or clicking ForceSave, `Rev` increments and replicates across nodes.
3. **Network partition test (per selected policy):**
   - For `manual_branch`: temporarily sever connectivity to Master -> peer nodes enter read-only fallback without seizing Master -> restore link -> live session collaboration resumes.

---

## Related Notes
- [deployment-and-testing.md](deployment-and-testing.md)
- [user-guide.md](user-guide.md)
- [architecture-spec.md](architecture-spec.md)
