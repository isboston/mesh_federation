---
created: 2026-11-28
status: done
tags: [federation, nextcloud_app, onlyoffice, ha, failover, architecture]
---

# Target High-Availability Architecture: 5 Independent (Nextcloud + DocumentServer) Nodes

## 1. Constraints to Account For
1. **5 independent `(NC-i + DS-i)` nodes:** Each node must be able to operate autonomously if the primary server fails or inter-site connectivity drops.
2. **Backup copy on every node:** Files from the origin (primary) node are replicated (via `rclone` or the built-in replication mechanism) to the remaining 4 servers.
3. **Fundamental OnlyOffice DocumentServer constraint:**
   - Real-time co-editing works **only inside a single session of one DocumentServer** (or a unified DS cluster) sharing the same `document.key`.
   - There is no real-time OT operation synchronization across 5 independent DS containers.
   - By default, DS saves a document back to Nextcloud storage only when the last user closes the file (`status = 2`), unless `autoAssembly` (`local.json`, `status = 6`) or explicit `forcesave` via the Command Service is enabled.

---

## 2. Core Idea: "Active Primary DS + Failover + Revision-Aware Replication"

Instead of Nextcloud's fragile built-in federation (`apps/federation` + `federatedfilesharing` + double `reshare`), the custom app in `/code` separates **storage/replication** from **active editing session routing**:

### Mode 1. Normal Operation (Master Reachable)
1. Each shared document (or document group) has a designated **current Master node** (by default `NC-1 + DS-1`) and an `epoch` (ownership era counter).
2. When a user on **any** of the 5 servers (`NC-1 .. NC-5`) opens a shared document:
   - The local app on `NC-i` performs a short healthcheck against `Master` (`NC-1`) and requests session parameters over S2S.
   - `NC-1` issues:
     - a unified `document.key` (bound to `doc_id + epoch + session_nonce`);
     - the URL of **its own** `DS-1` (plus download URL on `NC-1`);
     - a JWT token signed with `DS-1`'s secret;
     - a direct `callbackUrl` pointing to `NC-1`.
   - The user's browser on `NC-2..NC-5` connects to the **exact same session on `DS-1`**. All 5 sites edit the spreadsheet in **real time** without lag or lost edits.
   - Meanwhile, each site's local files continue to open on its own local `DS-i`.

### Mode 2. Saving & Revision-Aware Replication to Peer Servers
- **Problem with plain scheduled `rclone`:** If a spreadsheet stays open in `DS-1` all day, disk storage on `NC-1` holds the morning snapshot and `rclone` distributes a stale file.
- **Solution:**
  1. Enable `autoAssembly` in DocumentServer (`/etc/onlyoffice/documentserver/local.json`, e.g. interval `2m–5m`) and/or periodically invoke `forcesave` via the Command Service (`POST /command`, `{"c": "forcesave", "key": "..."}`).
  2. On `NC-1`, when handling callbacks `status = 6` (ForceSave) and `status = 2` (MustSave), update the revision record (`epoch`, `revision++`, `sha256`) and trigger push replication of the updated file + version metadata to `NC-2..NC-5`.
  3. On peer servers `NC-2..NC-5`, an incoming replica **must never** blindly overwrite the local copy if the node has promoted itself into an autonomous epoch (`epoch` advanced).

### Mode 3. Master Failure (Failover to Local Nextcloud + Local DS)
1. If `NC-1` or `DS-1` becomes unreachable (timeout / link failure):
   - The app on `NC-i` transitions the document into **Failover / Autonomous** handling.
   - To avoid **Split-Brain** (when `NC-2` loses sight of `NC-1` while `NC-3` can still reach `NC-1`):
     - *Option 1 (Automatic with priority/quorum):* Nodes have priorities (`NC-1 > NC-2 > NC-3 > NC-4 > NC-5`); the reachable node with the highest priority becomes the new temporary Master if seen by a majority of participants (quorum >= 3 of 5), and all other live nodes connect to its `DS-2`.
     - *Option 2 (Full site isolation / manual autonomous branch):* If a site is completely partitioned (no quorum), a user/admin can explicitly fork the latest local replica onto local `DS-i` as an autonomous branch ("Autonomous copy (pending reconciliation)") so edits never silently overwrite other branches when connectivity returns.
2. When `NC-1` recovers, the app compares `(epoch, revision, sha256)`:
   - If `NC-1` received no edits while down, data from the new Master replicates cleanly back onto `NC-1`.
   - If split-brain occurred (edits in two isolated partitions within the same epoch), **silent overwriting is forbidden**: a conflict copy is created alongside notifications for admins/users.

---

## 3. Architectural Decisions Implemented in `mesh_federation`
1. **Browser connectivity:** Both per-link modes are implemented (`proxy` via local site Nginx with `upstream keepalive 64`, and `direct` directly to `ds_public_url`).
2. **Network partition behavior:** Configurable per-resource `failover_policy`: `priority_quorum` ($\lfloor K/2 \rfloor + 1$ quorum with `readonly_fallback` for the minority), `priority_auto` (fast takeover with conflict-copy protection), or `manual_branch` (`readonly_fallback` until an autonomous branch is manually created).
3. **Coexistence with `onlyoffice-nextcloud`:** Standard `onlyoffice` continues serving local non-federated files per site, while federated resources are intercepted (`files-action.js`) and opened via `mesh_federation` on the `Active Master DS`.

Detailed specification and guide: [architecture-spec.md](architecture-spec.md), [user-guide.md](user-guide.md), [deployment-and-testing.md](deployment-and-testing.md).

---

## Related Notes
- [nextcloud-ubuntu-22.04-setup.md](nextcloud-ubuntu-22.04-setup.md)
- [nextcloud-federation-analysis.md](nextcloud-federation-analysis.md)
- [onlyoffice-federation-problem-analysis.md](onlyoffice-federation-problem-analysis.md)
