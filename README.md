# Mesh Federation for Nextcloud + OnlyOffice

**Flexible multi-node Nextcloud federation with real-time OnlyOffice DocumentServer co-editing, revision-aware replication, automatic failover, and bilingual (`EN | RU`) UI.**

[![License: AGPL v3](https://img.shields.io/badge/License-AGPLv3-blue.svg)](LICENSE)
[![Nextcloud](https://img.shields.io/badge/Nextcloud-31-0082c9.svg)](https://nextcloud.com/)
[![PHP](https://img.shields.io/badge/PHP-8.2%20%2F%208.3-777bb4.svg)](https://www.php.net/)
[![Version](https://img.shields.io/badge/version-0.6.2-green.svg)](code/mesh_federation/appinfo/info.xml)

---

## Overview

Built-in Nextcloud federation (`apps/federation` + `federatedfilesharing`) combined with multiple isolated OnlyOffice DocumentServer instances suffers from **silent edit loss and version rollbacks**: each DocumentServer opens a separate in-memory session and overwrites the file when the last local user closes their tab.

**`mesh_federation`** solves this by decoupling **replica storage** from **active editing session coordination**:

```mermaid
flowchart LR
    U1["User on Node-1"] -->|Local DS| DS1["OnlyOffice DS-1 (Active Master)"]
    U2["User on Node-2"] -->|"Nginx /mf-ds-proxy/ (proxy) or Direct"| DS1
    U3["User on Node-3"] -->|"Nginx /mf-ds-proxy/ (proxy) or Direct"| DS1
    DS1 -->|"Callback status 2 / 6"| NC1["Nextcloud Node-1 (Epoch 1, Rev N)"]
    NC1 -->|"Ed25519 S2S Replication (epoch, rev, sha256)"| NC2["Nextcloud Node-2 (Replica)"]
    NC1 -->|"Ed25519 S2S Replication (epoch, rev, sha256)"| NC3["Nextcloud Node-3 (Replica)"]
```

Every collaborator across $N$ independent Nextcloud sites joins the **exact same session on the Active Master's DocumentServer**, while updates (`ForceSave` / `autoAssembly` `status = 6` and session close `status = 2`) are replicated monotonically across peers with `(epoch, revision, sha256)` protection. Local non-federated files on each server keep using the standard `onlyoffice` connector on their local DocumentServer.

---

## Key Features

- **Arbitrary Mesh Topology:** Link any subset of $N$ Nextcloud nodes (star, partial mesh, or full mesh) with Ed25519-signed Server-to-Server (S2S) API requests and replay protection (`X-MF-Node-Id`, `X-MF-Timestamp`, `X-MF-Nonce`, `X-MF-Signature`).
- **Dual Connectivity Modes per Link (`proxy` / `direct`):**
  - **`proxy`:** Browsers stay inside their local Nextcloud domain (`/mf-ds-proxy/<peer_uid>/...`), while local Nginx proxies HTTP and WebSockets via `upstream keepalive 64` to the Master DS — ideal for air-gapped networks, NAT, and strict firewalls.
  - **`direct`:** Browsers connect straight to the Master DS's public URL.
  - Switch modes directly from the Web UI; **Apply to Nginx** installs and triggers a root helper (`mf-nginx-apply` + `sudoers`, with one-time sudo password prompt if missing) for one-click reload and syntax rollback safety.
- **Anti-Rollback & Split-Brain Protection:** Monotonic `(epoch, revision, sha256)` vector rejects stale payloads (`rejected_stale`) and isolates divergent simultaneous edits as side-by-side conflict copies (`STATE_CONFLICT`).
- **Configurable Per-Resource Failover Policies:**
  - `priority_quorum` ($\lfloor K/2 \rfloor + 1$ quorum with automatic `Read-Only Fallback` for isolated minorities),
  - `priority_auto` (fast priority takeover),
  - `manual_branch` (`Read-Only Fallback` on local DS until an admin/user forks an autonomous local branch).
- **Arbitrary File Sync & Streaming Multi-GB Transfers (up to 5 GB+):** Share any Nextcloud file format (`.zip`, `.pdf`, `.txt`, `.png`, etc.) alongside collaborative OnlyOffice documents. Office files co-edit in OnlyOffice; `.pdf`, `.txt`, archives, and images open with Nextcloud's built-in viewer/download (`File Sync` mode) with **automatic Origin update propagation (`NodeWrittenEvent`)** and **zero-RAM streaming S2S pull (`StreamResponse` + temp-file sink)** for large files (> 4 MiB).
- **Native Nextcloud Integration:** Recursive storage file picker with live path filter across subfolders, automatic `/Federation/` folder provisioning, transparent file-click interception (`files-action.js`) for OnlyOffice formats, bi-directional share & unshare sync (`NextcloudShareListener`), and deletion cleanup (`BeforeNodeDeletedEvent`).
- **Air-Gapped Ready & Internal CA Support:** Zero external CDN/npm/composer dependencies; supports private root `ca.crt` trust (OS + `occ security:certificates:import` + DS container mount) as well as per-node `--allow-insecure-tls` and `--ds-jwt-enabled` toggles.
- **Bilingual UI & Docs (`EN | RU`):** Instant `EN | RU` language switcher in the header (persisted in `localStorage`, defaulting to Nextcloud/browser locale) covering both the dashboard, OnlyOffice editor status bar, and built-in documentation reader.

---

## Repository Layout

```text
.
├── code/
│   ├── mesh_federation/         # Nextcloud 31 application source
│   ├── dev-cluster/             # N-node Docker testbed, VirtualBox VM provisioner, and test suites
│   ├── dist/                    # Portable release archives (built via build_package.py)
│   └── build_package.py         # Packages code/mesh_federation + docs into mesh_federation-<version>.tar.gz
└── docs/
    ├── *.md                     # English documentation & architecture specs
    ├── ru/*.md                  # Russian documentation & guides
    └── assets/                  # UI & editor screenshots
```

---

## Target Production Architecture

In production, each site runs across **two dedicated VMs**:
1. **Nextcloud VM:** Native Ubuntu stack with **Nextcloud 31 + PHP 8.2/8.3 (PHP-FPM) + PostgreSQL 14+ + Nginx** (no Docker). Local Nginx (`mf-maps.conf`, `mf-locations.inc`) and `/usr/local/sbin/mf-nginx-apply` run here.
2. **OnlyOffice DS VM:** Separate **Ubuntu 22.04** VM running **OnlyOffice DocumentServer** in **Docker** (mounted `local-production-linux.json` with `autoAssembly`, JWT secret, and internal/CA certificates).

Point `--ds-internal-url` on each Nextcloud VM to its paired DS VM network address (e.g., `http://ds1-vm.corp.local:8080`).

---

## Quick Start

### 1. Local Multi-Node Test Cluster (Docker)
Run an isolated 3- or 5-node cluster (Nextcloud 31 + PostgreSQL + Redis + Nginx + Cron + OnlyOffice DS):

```bash
cd code/dev-cluster
python3 generate_cluster.py --nodes 3
docker compose up -d
python3 bootstrap_cluster.py --nodes 3 --topology partial --mode proxy

# Static checks, integration tests, and scenario suite
python3 tests/validate_code.py
python3 tests/test_mesh_federation.py --nodes 3
python3 tests/test_scenarios.py
```

For Windows hosts using VirtualBox, see `code/dev-cluster/vm/provision_vm.py` in [docs/deployment-and-testing.md](docs/deployment-and-testing.md).

### 2. Building & Installing on Production VMs
```bash
# Build portable release archive (syncs docs/ and docs/ru/ into the bundle)
python code/build_package.py

# Deploy archive on each Nextcloud VM
sudo tar -xzf mesh_federation-0.6.2.tar.gz -C /var/www/nextcloud/custom_apps/
sudo chown -R www-data:www-data /var/www/nextcloud/custom_apps/mesh_federation
sudo -u www-data php /var/www/nextcloud/occ app:enable mesh_federation
sudo -u www-data php /var/www/nextcloud/occ upgrade
```

Follow [docs/deployment-and-testing.md](docs/deployment-and-testing.md) and [docs/infrastructure-checklist.md](docs/infrastructure-checklist.md) for full node initialization (`occ mesh:node:init`), peer handshakes (`occ mesh:peer:add`), private CA (`ca.crt`) setup, and high-load tuning.

---

## Documentation

| English (`docs/`) | Russian (`docs/ru/`) | Description |
| --- | --- | --- |
| [User & Admin Guide](docs/user-guide.md) | [Руководство пользователя](docs/ru/user-guide.md) | Web UI, `direct` vs `proxy`, co-editing, failover & CLI reference |
| [Deployment & Testing](docs/deployment-and-testing.md) | [Развёртывание и тестирование](docs/ru/deployment-and-testing.md) | Production VM setup, live upgrades, Docker cluster, air-gapped CA |
| [Architecture Specification](docs/architecture-spec.md) | [Архитектурная спецификация](docs/ru/architecture-spec.md) | Epoch/Rev model, S2S Ed25519 protocol, DB schema (`oc_mf_*`) |
| [Infrastructure Checklist](docs/infrastructure-checklist.md) | [Чеклист инфраструктуры](docs/ru/infrastructure-checklist.md) | NTP, Split-DNS, pfSense/HAProxy WebSockets, PHP-FPM, PostgreSQL, Nginx |
| [Ubuntu Nextcloud Setup](docs/nextcloud-ubuntu-22.04-setup.md) | [Установка Nextcloud на Ubuntu](docs/ru/nextcloud-ubuntu-22.04-setup.md) | Base Nextcloud + PHP-FPM + Nginx + PostgreSQL installation |
| [HA Federation Architecture](docs/ha-federation-architecture.md) | [Отказоустойчивая архитектура](docs/ru/ha-federation-architecture.md) | Target 5-node high-availability design decisions |
| [OnlyOffice Problem Analysis](docs/onlyoffice-federation-problem-analysis.md) | [Разбор проблемы OnlyOffice](docs/ru/onlyoffice-federation-problem-analysis.md) | Why stock federation + multiple DS causes silent edit loss |
| [Nextcloud Federation Analysis](docs/nextcloud-federation-analysis.md) | [Анализ встроенной федерации](docs/ru/nextcloud-federation-analysis.md) | Limitations of built-in `apps/federation` and OCM/OCS |

---

## Branching & Workflow

This repository follows a three-branch Git workflow (`main` and `release` are protected against direct pushes):
- **`develop`** — integration branch for completed tasks and new features before release testing (branch feature work off `develop` and open PRs back to `develop`).
- **`release`** (or `release/<version>`, cut from `develop`) — release preparation, version bumps, bug fixes, and documentation updates; merged into `main` and back into `develop` when ready.
- **`main`** — production-ready stable code only; releases are tagged here.

---

## License & Attribution

Copyright © 2026 [razkkman](https://github.com/razkkman) — Upstream repository: [github.com/razkkman/mesh_federation](https://github.com/razkkman/mesh_federation).

This project is licensed under the **GNU Affero General Public License v3.0 or later (AGPL-3.0-or-later)** with an additional attribution notice pursuant to **Section 7(b)** — see [LICENSE](LICENSE) and [NOTICE](NOTICE).

In accordance with AGPLv3 Sections 4, 5, 7(b), and 13, all copies, modifications, derivative works, and networked deployments must:
- Keep [LICENSE](LICENSE), [NOTICE](NOTICE), and the `SPDX-FileCopyrightText` / `SPDX-License-Identifier` headers in source files intact.
- Prominently mark any modifications made to the files (author and date) and make the corresponding modified source code available under AGPLv3.
