---
created: 2026-11-28
status: done
tags: [federation, nextcloud_app, onlyoffice, co-editing, architecture, troubleshooting]
---

# Root-Cause Analysis of Data Loss: 5 Nextcloud Servers + Federation + 5 OnlyOffice DocumentServers

## 1. Original Topology
- **5 distributed Nextcloud servers:** 1 primary (`NC-Main`) and 4 secondary (`NC-2..NC-5`), connected via Nextcloud's built-in federation.
- **5 independent OnlyOffice DocumentServers** (one local `onlyoffice-documentserver-unlimited` per Nextcloud server).
- **Sharing workflow:** `NC-Main` shares a spreadsheet over federation to admins on `NC-2..NC-5`, and those admins reshare it locally to their users.
- **Symptom:** Under concurrent multi-site editing across 5 servers, edits disappear, errors occur, and the file reverts to older snapshots, overwriting other users' work. As long as the "last" user on one server keeps the file open, changes never reach `NC-Main`; once closed, that snapshot overwrites newer edits saved from other servers.

---

## 2. Root Causes (Why the Stack Broke)

The failure is caused not solely by Nextcloud federation, but by three compounding architectural issues:

### Cause #1 (Critical): 5 Isolated DocumentServers = 5 Blind, Unsynchronized Sessions
- OnlyOffice's co-editing engine (OT/CRDT state, WebSockets, in-memory document state) works **strictly inside a single DocumentServer instance** (or a single DS cluster sharing Redis, RabbitMQ, and storage) keyed by `document.key`.
- Independent containers `DS-1 .. DS-5` **do not communicate with each other** and never synchronize edits in real time.
- When a user on `NC-1` opened the spreadsheet on `DS-1` and a user on `NC-2` opened it on `DS-2`, each got an **independent isolated copy** in memory. They could never see each other's cursors or changes in real time.
- *Note on `onlyoffice-documentserver-unlimited`:* That image only removes the 20-connection Community Edition cap; it does not add cross-instance synchronization between separate DS containers.

### Cause #2: Deferred Callback (`status = 2` MustSave) & Blind File Overwrite
- OnlyOffice DocumentServer **does not write every keystroke back to Nextcloud**. As long as at least one browser tab stays open (without periodic `forcesave`), the latest state exists only in memory/cache on that specific `DS-i`.
- Only when the **last** user in that `DS-i` session closes the editor does `DS-i` send `status = 2` (MustSave) to its Nextcloud (`NC-i`), which downloads the blob and writes it over WebDAV to `NC-Main`.
- This creates a classic "last closer wins" race:
  1. Users on `NC-2` edit and close the spreadsheet -> changes save to `NC-Main`.
  2. A user on `NC-3` kept the file open (from *before* `NC-2`'s edits) and closes later -> `DS-3` sends its stale snapshot and **completely overwrites (reverts)** `NC-2`'s work.
- Additionally, `onlyoffice-nextcloud`'s `CallbackController` historically saved via `putContent()` without checking whether the file `ETag`/revision changed since session start (a known class of conflicts, also seen with Desktop Client sync such as issue `#1059`).

### Cause #3: Breakage in Nextcloud Federation + Reshare + `keylock`
- **`onlyoffice-nextcloud` requirement:** For federated co-editing, **all participating Nextcloud servers must connect to the same DocumentServer** and coordinate a shared `document.key` via `/ocs/v2.php/apps/onlyoffice/api/v1/keylock` (`KeyManager`).
- **Transitive reshare chain (`NC-Main` -> `Admin NC-i` -> `User NC-i`):**
  - Double/transitive federated reshares frequently fail key locking (known issues like `#549`: *"Failed to request federated lock"*), generating mismatched `document.key` values or failing save callbacks.
  - Nextcloud's `files_lock` + Redis operates **only within one instance** and does not propagate locks across federation.
  - Every read/write from `NC-2..NC-5` proxies over WebDAV through `NC-Main`, so any timeout, JWT mismatch, or TLS glitch breaks DocumentServer callbacks.

---

## 3. How Other Integrations Approach This

### Contrast with Collabora / Nextcloud Office (`richdocuments`)
`richdocuments` (WOPI protocol) takes a different approach to federation:
- When a guest on `NC-2` opens a file shared from `NC-1`, `NC-2` asks `NC-1` for a WOPI token and the URL of **the owner's DocumentServer (`NC-1`)**.
- The guest's browser opens an iframe directly against `NC-1`'s Collabora instance, and saves (`PutFile`) go directly to `NC-1`.
- In other words, **editing always runs on a single document server — the one owning the file**.

---

## 4. Architectural Options for Reliable Real-Time Co-Editing

To guarantee zero data loss across all 5 sites, **every user editing the same file must enter the exact same session on a single DocumentServer (or unified DS cluster) with a single `document.key`**.

### Option A (Minimal / Centralize DS without Changing Sharing Model)
- Point all 5 Nextcloud servers at **one shared DocumentServer** (or DS cluster).
- **Pros:** OnlyOffice puts users in one session without custom app code.
- **Cons / Risks:** Retains `federatedfilesharing`, double-`reshare`, and OCS `keylock` fragility, and introduces a central SPOF on DS.

### Option B (Delegated Session Routing to File Owner — "Single Source of Truth", Chosen for `mesh_federation`)
Keep local DocumentServers per site (for local office files and offline resilience), while routing *shared* document sessions strictly to the **Active Master DocumentServer**:
1. Replace built-in federation/resharing with explicit Ed25519-signed S2S links, local/group shares, and delegated session establishment.
2. When opening a shared file from any peer, request session config from `Active Master` (signed JWT, unified `document.key`, direct callback to Master), proxying browser->Master-DS traffic via local site Nginx when needed.
3. Combine `autoAssembly` / `forcesave` with monotonic `(epoch, revision, sha256)` replication and failover/conflict protection.
- **Pros:**
  - Local non-federated files on each server continue using local DS.
  - Shared files always co-edit in **one** session on `Active Master DS` -> true real-time co-editing without reverts.
  - Failover promotes a live peer (`epoch + 1`) cleanly if Master goes down.

### Option C (Drop Federation Altogether / Central Nextcloud + SSO/OIDC)
- If all 5 sites belong to one project and can centralize storage behind OIDC/SSO, eliminate multi-node storage completely.

### Essential Safeguards for Any OnlyOffice Setup
1. **Forcesave & `autoAssembly`:** Enable intermediate assembly in DS so edits flush periodically rather than staying solely in RAM for hours.
2. **Version/Hash Verification on Callback:** Never let stale revisions overwrite newer epochs/revisions.
3. **Avoid concurrent Desktop WebDAV writes** while web sessions are active (`files_lock` + Redis).
4. **Healthy system `cron.php` and Redis** on every Nextcloud node.

---

## Related Notes
- [nextcloud-ubuntu-22.04-setup.md](nextcloud-ubuntu-22.04-setup.md)
- [nextcloud-federation-analysis.md](nextcloud-federation-analysis.md)
