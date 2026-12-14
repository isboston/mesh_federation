#!/usr/bin/env python3
"""
Comprehensive scenario test suite for Mesh Federation:
1. manual_branch policy + Master outage -> Read-Only fallback (local DS, mode=view) + recovery.
2. Local resharing on Node-2: Node-1 admin -> Node-2 admin -> Node-2 local user (both Mesh API & standard Nextcloud OCS Share).
3. Share deletion (unshare) via Mesh API & OCS Share API, verifying removal across nodes and access revocation.
"""

from __future__ import annotations

import argparse
import base64
import hashlib
import json
import os
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent.parent


def docker_exec(service: str, cmd: list[str], check: bool = True) -> subprocess.CompletedProcess[str]:
    full = ["docker", "compose", "exec", "-T", service] + cmd
    return subprocess.run(full, cwd=BASE_DIR, capture_output=True, text=True, check=check)


def occ(node_idx: int, args: list[str], check: bool = True) -> str:
    res = docker_exec(
        f"nc{node_idx}-app",
        ["su", "-s", "/bin/sh", "www-data", "-c", "php occ " + " ".join(args)],
        check=check,
    )
    return res.stdout


class NextcloudClient:
    def __init__(self, base_url: str, user: str, password: str) -> None:
        self.base_url = base_url.rstrip("/")
        self.user = user
        self.password = password
        self.auth_header = "Basic " + base64.b64encode(f"{user}:{password}".encode("utf-8")).decode("ascii")

    def api(self, path: str, method: str = "GET", body: dict | None = None) -> tuple[int, dict]:
        url = f"{self.base_url}/index.php/apps/mesh_federation{path}"
        data = json.dumps(body).encode("utf-8") if body is not None else None
        req = urllib.request.Request(url, data=data, method=method)
        req.add_header("Authorization", self.auth_header)
        req.add_header("OCS-APIRequest", "true")
        req.add_header("Accept", "application/json")
        if data is not None:
            req.add_header("Content-Type", "application/json")
        try:
            with urllib.request.urlopen(req, timeout=20) as resp:
                return resp.status, json.loads(resp.read().decode("utf-8"))
        except urllib.error.HTTPError as e:
            raw = e.read().decode("utf-8", errors="replace")
            try:
                parsed = json.loads(raw)
            except Exception:
                parsed = {"raw": raw}
            return e.code, parsed

    def ocs(self, path: str, method: str = "GET", form: dict | None = None) -> tuple[int, dict]:
        url = f"{self.base_url}/ocs/v2.php{path}"
        sep = "&" if "?" in url else "?"
        url = f"{url}{sep}format=json"
        data = urllib.parse.urlencode(form).encode("utf-8") if form is not None else None
        req = urllib.request.Request(url, data=data, method=method)
        req.add_header("Authorization", self.auth_header)
        req.add_header("OCS-APIRequest", "true")
        req.add_header("Accept", "application/json")
        if data is not None:
            req.add_header("Content-Type", "application/x-www-form-urlencoded")
        try:
            with urllib.request.urlopen(req, timeout=20) as resp:
                return resp.status, json.loads(resp.read().decode("utf-8"))
        except urllib.error.HTTPError as e:
            raw = e.read().decode("utf-8", errors="replace")
            try:
                parsed = json.loads(raw)
            except Exception:
                parsed = {"raw": raw}
            return e.code, parsed

    def webdav_put(self, remote_filename: str, content: bytes) -> None:
        url = f"{self.base_url}/remote.php/dav/files/{self.user}/{urllib.parse.quote(remote_filename.lstrip('/'))}"
        req = urllib.request.Request(url, data=content, method="PUT")
        req.add_header("Authorization", self.auth_header)
        with urllib.request.urlopen(req, timeout=15) as resp:
            if resp.status not in (200, 201, 204):
                raise RuntimeError(f"WebDAV PUT failed: HTTP {resp.status}")

    def webdav_get(self, remote_path: str) -> tuple[int, bytes]:
        url = f"{self.base_url}/remote.php/dav/files/{self.user}/{urllib.parse.quote(remote_path.lstrip('/'))}"
        req = urllib.request.Request(url, method="GET")
        req.add_header("Authorization", self.auth_header)
        try:
            with urllib.request.urlopen(req, timeout=15) as resp:
                return resp.status, resp.read()
        except urllib.error.HTTPError as e:
            return e.code, e.read()

    def webdav_delete(self, remote_path: str) -> int:
        url = f"{self.base_url}/remote.php/dav/files/{self.user}/{urllib.parse.quote(remote_path.lstrip('/'))}"
        req = urllib.request.Request(url, method="DELETE")
        req.add_header("Authorization", self.auth_header)
        try:
            with urllib.request.urlopen(req, timeout=15) as resp:
                return resp.status
        except urllib.error.HTTPError as e:
            return e.code


def ensure_local_user(node_idx: int, uid: str, password: str) -> None:
    res = docker_exec(
        f"nc{node_idx}-app",
        [
            "su", "-s", "/bin/sh", "www-data", "-c",
            f"OC_PASS='{password}' php occ user:add --password-from-env --display-name='Local User 2' {uid}",
        ],
        check=False,
    )
    if res.returncode == 0:
        print(f"Created local user '{uid}' on Node-{node_idx}")
    else:
        # Ensure password matches if user already existed
        docker_exec(
            f"nc{node_idx}-app",
            [
                "su", "-s", "/bin/sh", "www-data", "-c",
                f"OC_PASS='{password}' php occ user:resetpassword --password-from-env {uid}",
            ],
            check=True,
        )


def must_ok(status: int, data: dict, label: str) -> dict:
    if status >= 400:
        raise AssertionError(f"{label} failed with HTTP {status}: {data}")
    return data


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--base-port", type=int, default=8080)
    args = parser.parse_args()

    nc1 = NextcloudClient(f"http://localhost:{args.base_port + 1}", "admin", "admin_pass_1")
    nc2 = NextcloudClient(f"http://localhost:{args.base_port + 2}", "admin", "admin_pass_2")
    ensure_local_user(2, "user2", "user2_pass_2")
    nc2_user2 = NextcloudClient(f"http://localhost:{args.base_port + 2}", "user2", "user2_pass_2")

    st1, topo1 = nc1.api("/api/v1/topology")
    must_ok(st1, topo1, "topology node1")
    node_uids = {n["display_name"]: n["node_uid"] for n in topo1["nodes"]}
    n2_uid = node_uids["Node-2"]

    ts = int(time.time())

    # Three files from the same origin exhaust both the plain and origin-prefixed names.
    filename = f"same_name_{ts}.csv"
    expected = {}
    for i in range(3):
        source_dir = f"mesh_collision_{ts}_{i}"
        request = urllib.request.Request(
            f"{nc1.base_url}/remote.php/dav/files/{nc1.user}/{source_dir}",
            method="MKCOL", headers={"Authorization": nc1.auth_header},
        )
        with urllib.request.urlopen(request, timeout=15) as response:
            assert response.status == 201
        content = f"item,qty\nserver,{i}\n".encode()
        nc1.webdav_put(f"{source_dir}/{filename}", content)
        files = must_ok(*nc1.api(f"/api/v1/local-files?path={source_dir}"), "list source files")
        file_id = next(f["id"] for f in files["files"] if f["name"] == filename)
        published = must_ok(*nc1.api("/api/v1/resources/publish", "POST", {"file_id": file_id}), "publish")
        uid = published["resource"]["resource_uid"]
        must_ok(*nc1.api(f"/api/v1/resources/{uid}/share", "POST", {
            "target_node_uid": n2_uid, "principal_type": "user", "principal_id": "admin",
        }), "share same-named file")
        expected[uid] = content

    replicas = must_ok(*nc2.api("/api/v1/resources"), "list replicas")["resources"]
    for uid, content in expected.items():
        path = next(r["local_path"] for r in replicas if r["resource_uid"] == uid)
        assert nc2.webdav_get(path) == (200, content), f"Replica overwritten at {path}"

    # Verify recursive local-files listing surfaces nested folder files
    rec_files = must_ok(*nc1.api("/api/v1/local-files?recursive=1"), "recursive local-files").get("files", [])
    expected_nested_paths = {f"/mesh_collision_{ts}_{i}/{filename}" for i in range(3)}
    found_paths = {f.get("path") for f in rec_files}
    assert expected_nested_paths.issubset(found_paths), f"Missing nested files in recursive listing: {expected_nested_paths - found_paths}"
    assert all(not f.get("is_folder") for f in rec_files), "Recursive local-files should only return files"
    assert not any((f.get("path") or "").startswith("/Federation/") for f in rec_files), "Recursive local-files must skip /Federation replicas"
    print("Recursive local-files listing verified across subfolders!")

    # ------------------------------------------------------------------
    # SCENARIO 1: manual_branch + Master outage -> Read-Only fallback
    # ------------------------------------------------------------------
    print("\n[Scenario 1] Testing manual_branch + Master outage -> Read-Only fallback...")
    fname1 = f"manual_ro_{ts}.csv"
    content1 = b"col1,col2\nalpha,100\n"
    nc1.webdav_put(fname1, content1)
    _, files1 = nc1.api("/api/v1/local-files")
    f1 = next(f for f in files1["files"] if f["name"] == fname1)

    _, pub1 = nc1.api("/api/v1/resources/publish", "POST", {
        "file_id": f1["id"],
        "failover_mode": "manual_branch",
        "priority": 10,
    })
    ruid1 = pub1["resource"]["resource_uid"]
    must_ok(*nc1.api(f"/api/v1/resources/{ruid1}/share", "POST", {
        "target_node_uid": n2_uid,
        "principal_type": "user",
        "principal_id": "admin",
        "permissions": 3,
        "priority": 20,
    }), "share1 to Node-2 admin")

    _, s_online = nc2.api(f"/api/v1/resources/{ruid1}/session")
    assert s_online.get("status") == "ok", f"Expected ok online, got: {s_online}"
    assert s_online["editor_config"]["editorConfig"]["mode"] == "edit"

    print("Stopping nc1-web to simulate Master outage...")
    subprocess.run(["docker", "compose", "stop", "nc1-web"], cwd=BASE_DIR, check=True)
    try:
        st_ro, s_ro = nc2.api(f"/api/v1/resources/{ruid1}/session")
        assert st_ro == 200, f"Expected HTTP 200 readonly fallback, got {st_ro}: {s_ro}"
        assert s_ro.get("status") == "readonly_fallback", f"Expected readonly_fallback, got: {s_ro}"
        assert s_ro.get("readonly_reason") == "manual_branch_required", f"Unexpected reason: {s_ro}"
        assert s_ro.get("connection_mode") == "local_readonly", f"Unexpected mode: {s_ro}"
        assert s_ro["editor_config"]["editorConfig"]["mode"] == "view", "Editor must be in view mode"
        assert s_ro["editor_config"]["document"]["permissions"]["edit"] is False, "Edit permission must be false"
        assert s_ro["resource"]["state"] == "readonly", f"Expected state=readonly, got {s_ro['resource']['state']}"

        # Verify local download URL actually works
        dl_url = s_ro["editor_config"]["document"]["url"].replace("http://nc2-web", f"http://localhost:{args.base_port + 2}")
        with urllib.request.urlopen(dl_url, timeout=10) as resp:
            assert resp.status == 200
            assert resp.read() == content1, "Downloaded local replica content mismatch"
        print("Read-Only fallback verified successfully (mode=view, local replica downloadable)!")
    finally:
        print("Restoring nc1-web...")
        subprocess.run(["docker", "compose", "start", "nc1-web"], cwd=BASE_DIR, check=True)
        time.sleep(2)

    _, s_restored = nc2.api(f"/api/v1/resources/{ruid1}/session")
    assert s_restored.get("status") == "ok", f"Expected ok after restore, got: {s_restored}"
    assert s_restored["editor_config"]["editorConfig"]["mode"] == "edit"
    assert s_restored["resource"]["state"] == "synced"
    print("Master recovery verified (back to edit & synced)!")

    # ------------------------------------------------------------------
    # SCENARIO 2: Local resharing on Node-2 (Mesh API) & user2 access
    # ------------------------------------------------------------------
    print("\n[Scenario 2] Testing Node-2 admin -> Node-2 local user2 sharing (Mesh API)...")
    must_ok(*nc2.api(f"/api/v1/resources/{ruid1}/share", "POST", {
        "target_node_uid": n2_uid,
        "principal_type": "user",
        "principal_id": "user2",
        "permissions": 3,
        "priority": 20,
    }), "share1 from Node-2 admin to local user2")

    # Verify user2 sees the file in WebDAV /Federation/
    wd_status, wd_body = nc2_user2.webdav_get(f"/Federation/{fname1}")
    assert wd_status == 200 and wd_body == content1, f"user2 WebDAV /Federation/{fname1} failed: HTTP {wd_status}"

    # Verify files-action resolve works for user2
    _, res_map = nc2_user2.api(f"/api/v1/files/resolve?path={urllib.parse.quote('/Federation/' + fname1)}")
    assert res_map.get("federated") is True and res_map.get("resource_uid") == ruid1, f"Resolve failed for user2: {res_map}"

    # Verify user2 can open federated OnlyOffice session
    st_u2, s_u2 = nc2_user2.api(f"/api/v1/resources/{ruid1}/session")
    assert st_u2 == 200 and s_u2.get("status") == "ok", f"user2 session failed: {st_u2} {s_u2}"
    assert s_u2["document_key"] == s_online["document_key"], "user2 must receive same document_key"
    assert s_u2["editor_config"]["editorConfig"]["mode"] == "edit"
    print("user2 sees share in /Federation and opens unified OnlyOffice session!")

    # ------------------------------------------------------------------
    # SCENARIO 3: Standard Nextcloud OCS Share API auto-sync + Unshare
    # ------------------------------------------------------------------
    print("\n[Scenario 3] Testing standard Nextcloud Share sync & share deletion...")
    fname2 = f"ocs_sync_{ts}.csv"
    content2 = b"x,y\n1,2\n"
    nc1.webdav_put(fname2, content2)
    _, files1b = nc1.api("/api/v1/local-files")
    f2 = next(f for f in files1b["files"] if f["name"] == fname2)

    _, pub2 = nc1.api("/api/v1/resources/publish", "POST", {
        "file_id": f2["id"],
        "failover_mode": "manual_branch",
        "priority": 10,
    })
    ruid2 = pub2["resource"]["resource_uid"]
    must_ok(*nc1.api(f"/api/v1/resources/{ruid2}/share", "POST", {
        "target_node_uid": n2_uid,
        "principal_type": "user",
        "principal_id": "admin",
        "permissions": 3,
        "priority": 20,
    }), "share2 to Node-2 admin")

    # Share /Federation/<fname2> on Node-2 via standard Nextcloud OCS Share API
    ocs_st, ocs_resp = nc2.ocs("/apps/files_sharing/api/v1/shares", "POST", {
        "path": f"/Federation/{fname2}",
        "shareType": "0",
        "shareWith": "user2",
        "permissions": "31",
    })
    assert ocs_st == 200, f"OCS share failed: {ocs_st} {ocs_resp}"
    ocs_share_id = ocs_resp["ocs"]["data"]["id"]

    # Verify NextcloudShareListener synced it to mf_shares on Node-2 and Node-1
    _, r1_list = nc1.api("/api/v1/resources")
    r2_on_n1 = next(r for r in r1_list["resources"] if r["resource_uid"] == ruid2)
    assert any(
        s["target_node_uid"] == n2_uid and s["principal_id"] == "user2"
        for s in r2_on_n1["shares"]
    ), f"OCS share did not propagate to Node-1 mf_shares: {r2_on_n1['shares']}"

    st_u2b, s_u2b = nc2_user2.api(f"/api/v1/resources/{ruid2}/session")
    assert st_u2b == 200 and s_u2b.get("status") == "ok", f"user2 session for ruid2 failed: {st_u2b} {s_u2b}"
    print("Standard Nextcloud Share automatically synced to Mesh Federation & Master!")

    # Delete user2's share on ruid1 via Mesh API DELETE /api/v1/resources/{uid}/shares/{shareId}
    _, r2_list = nc2.api("/api/v1/resources")
    r1_on_n2 = next(r for r in r2_list["resources"] if r["resource_uid"] == ruid1)
    user2_share = next(
        s for s in r1_on_n2["shares"]
        if s["target_node_uid"] == n2_uid and s["principal_id"] == "user2"
    )
    must_ok(*nc2.api(f"/api/v1/resources/{ruid1}/shares/{user2_share['id']}", "DELETE"), "delete user2 share via Mesh API")

    # Verify user2 lost access on Node-2 & Node-1 and file disappeared from user2's WebDAV
    st_u2_after, _ = nc2_user2.api(f"/api/v1/resources/{ruid1}/session")
    assert st_u2_after == 403, f"Expected 403 after unshare, got {st_u2_after}"
    wd_after, _ = nc2_user2.webdav_get(f"/Federation/{fname1}")
    assert wd_after == 404, f"Expected 404 in user2 WebDAV after unshare, got {wd_after}"

    _, r1_list_after = nc1.api("/api/v1/resources")
    r1_on_n1_after = next(r for r in r1_list_after["resources"] if r["resource_uid"] == ruid1)
    assert not any(
        s["target_node_uid"] == n2_uid and s["principal_id"] == "user2"
        for s in r1_on_n1_after["shares"]
    ), "Deleted share still present on Node-1!"

    # Also delete OCS share on ruid2 and verify NextcloudShareListener removes it
    ocs_del_st, ocs_del_resp = nc2.ocs(f"/apps/files_sharing/api/v1/shares/{ocs_share_id}", "DELETE")
    assert ocs_del_st == 200, f"OCS delete share failed: {ocs_del_st} {ocs_del_resp}"
    st_u2b_after, _ = nc2_user2.api(f"/api/v1/resources/{ruid2}/session")
    assert st_u2b_after == 403, f"Expected 403 after OCS unshare, got {st_u2b_after}"

    # Scenario 3b: Node-1 shares directly to wrong user (user2 on Node-2), then Node-1 deletes share -> file must be deleted from user2!
    fname3 = f"wrong_user_{ts}.csv"
    content3 = b"secret,val\n1,42\n"
    nc1.webdav_put(fname3, content3)
    _, files1c = nc1.api("/api/v1/local-files")
    f3 = next(f for f in files1c["files"] if f["name"] == fname3)
    _, pub3 = nc1.api("/api/v1/resources/publish", "POST", {
        "file_id": f3["id"],
        "failover_mode": "manual_branch",
        "priority": 10,
    })
    ruid3 = pub3["resource"]["resource_uid"]
    must_ok(*nc1.api(f"/api/v1/resources/{ruid3}/share", "POST", {
        "target_node_uid": n2_uid,
        "principal_type": "user",
        "principal_id": "user2",
        "permissions": 3,
        "priority": 20,
    }), "share3 directly to Node-2 user2")

    wd3_before, _ = nc2_user2.webdav_get(f"/Federation/{fname3}")
    assert wd3_before == 200, f"Expected 200 for user2 before unshare, got {wd3_before}"

    _, r1_list3 = nc1.api("/api/v1/resources")
    r3_on_n1 = next(r for r in r1_list3["resources"] if r["resource_uid"] == ruid3)
    wrong_share = next(s for s in r3_on_n1["shares"] if s["target_node_uid"] == n2_uid and s["principal_id"] == "user2")
    must_ok(*nc1.api(f"/api/v1/resources/{ruid3}/shares/{wrong_share['id']}", "DELETE"), "delete wrong user2 share from Node-1")

    wd3_after, _ = nc2_user2.webdav_get(f"/Federation/{fname3}")
    assert wd3_after == 404, f"Expected 404 (file deleted) for user2 after unshare, got {wd3_after}"

    print("Share deletion verified via both Mesh API and Nextcloud OCS Share API!")

    # ------------------------------------------------------------------
    # SCENARIO 4: Resource deletion (Mesh API) & WebDAV DELETE auto-cleanup
    # ------------------------------------------------------------------
    print("\n[Scenario 4] Testing resource deletion from Mesh Federation & WebDAV auto-cleanup...")
    # 4a: Delete ruid1 via Mesh API DELETE /api/v1/resources/{uid}
    must_ok(*nc1.api(f"/api/v1/resources/{ruid1}", "DELETE"), "delete ruid1 via Mesh API")
    _, r1_after_del = nc1.api("/api/v1/resources")
    assert not any(r["resource_uid"] == ruid1 for r in r1_after_del["resources"]), "ruid1 still in Node-1 resources!"
    _, r2_after_del = nc2.api("/api/v1/resources")
    assert not any(r["resource_uid"] == ruid1 for r in r2_after_del["resources"]), "ruid1 still in Node-2 resources!"
    # Original file on Node-1 must still exist, replica on Node-2 must be deleted
    wd1_orig, _ = nc1.webdav_get(fname1)
    assert wd1_orig == 200, f"Original file on Node-1 should remain after Mesh unpublish, got {wd1_orig}"
    wd2_rep, _ = nc2.webdav_get(f"/Federation/{fname1}")
    assert wd2_rep == 404, f"Replica on Node-2 should be deleted after Mesh delete, got {wd2_rep}"

    # 4b: Delete source file of ruid2 via WebDAV DELETE on Node-1 -> BeforeNodeDeletedEvent cleans up mf_resources
    del_st = nc1.webdav_delete(fname2)
    assert del_st in (200, 204), f"WebDAV DELETE failed: {del_st}"
    _, r1_after_wd = nc1.api("/api/v1/resources")
    assert not any(r["resource_uid"] == ruid2 for r in r1_after_wd["resources"]), "ruid2 still in Node-1 after file delete!"
    _, r2_after_wd = nc2.api("/api/v1/resources")
    assert not any(r["resource_uid"] == ruid2 for r in r2_after_wd["resources"]), "ruid2 still in Node-2 after file delete!"
    print("Resource deletion & Nextcloud file delete auto-cleanup verified!")

    # ------------------------------------------------------------------
    # SCENARIO 5: direct <-> proxy switching & live Nginx DS proxy healthcheck
    # ------------------------------------------------------------------
    print("\n[Scenario 5] Testing direct <-> proxy switching & Nginx DS proxy route...")
    n1_uid = node_uids["Node-1"]
    n3_uid = node_uids["Node-3"]
    nc3 = NextcloudClient(f"http://localhost:{args.base_port + 3}", "admin", "admin_pass_3")

    fname5 = f"mode_switch_{ts}.csv"
    nc1.webdav_put(fname5, b"k,v\nswitch,1\n")
    _, files1d = nc1.api("/api/v1/local-files")
    f5 = next(f for f in files1d["files"] if f["name"] == fname5)
    _, pub5 = nc1.api("/api/v1/resources/publish", "POST", {
        "file_id": f5["id"],
        "failover_mode": "priority_quorum",
        "priority": 10,
    })
    ruid5 = pub5["resource"]["resource_uid"]
    must_ok(*nc1.api(f"/api/v1/resources/{ruid5}/share", "POST", {
        "target_node_uid": n2_uid,
        "principal_type": "user",
        "principal_id": "admin",
        "permissions": 3,
        "priority": 20,
    }), "share5 to Node-2 admin")
    must_ok(*nc1.api(f"/api/v1/resources/{ruid5}/share", "POST", {
        "target_node_uid": n3_uid,
        "principal_type": "user",
        "principal_id": "admin",
        "permissions": 3,
        "priority": 30,
    }), "share5 to Node-3 admin")

    # Verify Nginx proxy route on Node-2 reaches DS-1 healthcheck
    hc_url = f"http://localhost:{args.base_port + 2}/mf-ds-proxy/{n1_uid}/healthcheck"
    with urllib.request.urlopen(hc_url, timeout=10) as resp:
        assert resp.status == 200 and resp.read().strip() == b"true", "DS proxy healthcheck failed"

    # Toggle Node-2 -> Node-1 to direct and back to proxy
    must_ok(*nc2.api(f"/api/v1/peers/{n1_uid}", "PUT", {"connection_mode": "direct"}), "switch Node-2->Node-1 to direct")
    _, s5_dir = nc2.api(f"/api/v1/resources/{ruid5}/session")
    assert s5_dir["connection_mode"] == "direct", f"Expected direct mode, got {s5_dir}"
    assert s5_dir["ds_browser_url"] == f"http://localhost:{args.base_port + 101}", f"Unexpected ds_browser_url: {s5_dir}"

    must_ok(*nc2.api(f"/api/v1/peers/{n1_uid}", "PUT", {"connection_mode": "proxy"}), "switch Node-2->Node-1 back to proxy")
    _, s5_prx = nc2.api(f"/api/v1/resources/{ruid5}/session")
    assert s5_prx["connection_mode"] == "proxy", f"Expected proxy mode, got {s5_prx}"
    assert s5_prx["ds_browser_url"] == f"/mf-ds-proxy/{n1_uid}", f"Unexpected proxy ds_browser_url: {s5_prx}"
    print("direct <-> proxy switching and Nginx DS proxy healthcheck verified!")

    # ------------------------------------------------------------------
    # SCENARIO 6: Read-only share, Group share, Autonomous branch, Audit log
    # ------------------------------------------------------------------
    print("\n[Scenario 6] Testing read-only share, group share, autonomous branch, and audit log...")
    # 6a: Read-only share (permissions=1) -> mode=view even while Master is online
    must_ok(*nc2.api(f"/api/v1/resources/{ruid5}/share", "POST", {
        "target_node_uid": n2_uid,
        "principal_type": "user",
        "principal_id": "user2",
        "permissions": 1,
        "priority": 20,
    }), "read-only share to user2")
    _, s5_ro_u2 = nc2_user2.api(f"/api/v1/resources/{ruid5}/session")
    assert s5_ro_u2["editor_config"]["editorConfig"]["mode"] == "view", "Read-only share must open in view mode"
    assert s5_ro_u2["editor_config"]["document"]["permissions"]["edit"] is False

    # Delete user2 direct share, then grant access via local group 'editors'
    _, r2_l6 = nc2.api("/api/v1/resources")
    r5_n2 = next(r for r in r2_l6["resources"] if r["resource_uid"] == ruid5)
    u2_sh6 = next(s for s in r5_n2["shares"] if s["target_node_uid"] == n2_uid and s["principal_id"] == "user2")
    must_ok(*nc2.api(f"/api/v1/resources/{ruid5}/shares/{u2_sh6['id']}", "DELETE"), "remove direct user2 share")

    docker_exec("nc2-app", ["su", "-s", "/bin/sh", "www-data", "-c", "php occ group:add editors"], check=False)
    docker_exec("nc2-app", ["su", "-s", "/bin/sh", "www-data", "-c", "php occ group:adduser editors user2"], check=True)
    must_ok(*nc2.api(f"/api/v1/resources/{ruid5}/share", "POST", {
        "target_node_uid": n2_uid,
        "principal_type": "group",
        "principal_id": "editors",
        "permissions": 3,
        "priority": 20,
    }), "group share to editors")
    _, s5_grp_u2 = nc2_user2.api(f"/api/v1/resources/{ruid5}/session")
    assert s5_grp_u2["status"] == "ok" and s5_grp_u2["editor_config"]["editorConfig"]["mode"] == "edit", "Group share edit failed"

    # 6b: Create autonomous branch on Node-2 and verify audit log
    _, br_resp = nc2.api(f"/api/v1/resources/{ruid5}/branch", "POST", {})
    br = br_resp["branch"]
    assert br["state"] == "autonomous" and br["active_master_uid"] == n2_uid and br["resource_uid"] != ruid5
    _, audit_resp = nc2.api(f"/api/v1/resources/{ruid5}/audit")
    assert any(e["event_type"] == "autonomous_branch_created" for e in audit_resp["audit"]), "Audit entry missing"
    must_ok(*nc2.api(f"/api/v1/resources/{br['resource_uid']}", "DELETE"), "cleanup autonomous branch")
    print("Read-only share, group share, autonomous branch, and audit log verified!")

    # ------------------------------------------------------------------
    # SCENARIO 7: priority_quorum no-quorum -> readonly_fallback (anti-split-brain)
    # ------------------------------------------------------------------
    print("\n[Scenario 7] Testing priority_quorum minority isolation -> readonly_fallback...")
    subprocess.run(["docker", "compose", "stop", "nc1-web", "nc3-web"], cwd=BASE_DIR, check=True)
    try:
        st7, s7 = nc2.api(f"/api/v1/resources/{ruid5}/session")
        assert st7 == 200 and s7["status"] == "readonly_fallback", f"Expected readonly_fallback, got {st7} {s7}"
        assert s7["readonly_reason"] == "no_quorum", f"Expected no_quorum, got {s7}"
        assert s7["editor_config"]["editorConfig"]["mode"] == "view"
        assert s7["resource"]["active_master_uid"] == n1_uid, "Minority must NOT hijack mastership"
    finally:
        subprocess.run(["docker", "compose", "start", "nc1-web", "nc3-web"], cwd=BASE_DIR, check=True)
        time.sleep(2)

    _, s7_rec = nc2.api(f"/api/v1/resources/{ruid5}/session")
    assert s7_rec["status"] == "ok" and s7_rec["resource"]["state"] == "synced"
    must_ok(*nc1.api(f"/api/v1/resources/{ruid5}", "DELETE"), "cleanup ruid5")
    nc1.webdav_delete(fname5)
    print("priority_quorum no-quorum protection and recovery verified!")

    # ------------------------------------------------------------------
    # SCENARIO 8: Non-admin access control (403) & CLI commands health
    # ------------------------------------------------------------------
    print("\n[Scenario 8] Testing RBAC (non-admin 403) and occ CLI commands...")
    for admin_path in ["/api/v1/topology", "/api/v1/nginx-config", "/api/v1/local-files"]:
        st_na, _ = nc2_user2.api(admin_path)
        assert st_na == 403, f"Non-admin should get 403 on {admin_path}, got {st_na}"

    for cli_cmd in [
        ["mesh:status"],
        ["mesh:config:check", "--offline"],
        ["mesh:nginx:config", "--maps"],
        ["mesh:nginx:config", "--locations"],
        ["mesh:nginx:apply", "--status"],
        ["mesh:sync"],
    ]:
        out = occ(1, cli_cmd)
        assert len(out.strip()) > 0, f"Empty output from occ {' '.join(cli_cmd)}"

    docs_en = must_ok(*nc1.api("/api/v1/docs?lang=en"), "docs list en").get("docs", [])
    docs_ru = must_ok(*nc1.api("/api/v1/docs?lang=ru"), "docs list ru").get("docs", [])
    assert len(docs_en) >= 7 and len(docs_ru) >= 7, f"Expected EN & RU docs, got en={len(docs_en)} ru={len(docs_ru)}"
    ug_en = must_ok(*nc1.api("/api/v1/docs/user-guide.md?lang=en"), "doc user-guide en").get("content", "")
    ug_ru = must_ok(*nc1.api("/api/v1/docs/user-guide.md?lang=ru"), "doc user-guide ru").get("content", "")
    assert "User & Admin Guide" in ug_en and "Руководство" in ug_ru, "EN/RU docs content mismatch"
    print("RBAC, occ CLI commands, and EN/RU docs API verified!")

    # ------------------------------------------------------------------
    # SCENARIO 9: File Sync (PDF, TXT, PNG, large >4 MiB ZIP pull) & Origin NodeWrittenEvent sync
    # ------------------------------------------------------------------
    print("\n[Scenario 9] Testing non-OnlyOffice File Sync (.pdf, .txt, .png), Origin auto-resync, and streaming >4 MiB pull...")
    pdf_name = f"sync_doc_{ts}.pdf"
    txt_name = f"sync_notes_{ts}.txt"
    zip_name = f"sync_big_{ts}.zip"
    pdf_v1 = b"%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n"
    pdf_v2 = b"%PDF-1.4\n1 0 obj<< /Version 2 >>endobj\ntrailer<<>>\n%%EOF\n"
    txt_v1 = b"plain text note v1\n"
    big_blob = (b"PK\x03\x04MESH_STREAM_5GB_READY_" * 225000)[:5767168]  # ~5.5 MiB (> 4 MiB pull threshold)
    big_sha = hashlib.sha256(big_blob).hexdigest()

    sync_cleanup = []
    try:
        for fname, raw in [(pdf_name, pdf_v1), (txt_name, txt_v1), (zip_name, big_blob)]:
            nc1.webdav_put(fname, raw)
            fmeta = next(f for f in must_ok(*nc1.api("/api/v1/local-files"), f"list {fname}")["files"] if f["name"] == fname)
            pub_r = must_ok(*nc1.api("/api/v1/resources/publish", "POST", {"file_id": fmeta["id"]}), f"publish {fname}")["resource"]
            ruid = pub_r["resource_uid"]
            sync_cleanup.append((ruid, fname))
            must_ok(*nc1.api(f"/api/v1/resources/{ruid}/share", "POST", {
                "target_node_uid": n2_uid, "principal_type": "user", "principal_id": "admin", "permissions": 3,
            }), f"share {fname} to Node-2")

        # Verify classification, non-interception in Nextcloud Files, and /session fallback
        res_map = {r["file_name"]: r for r in must_ok(*nc2.api("/api/v1/resources"), "list Node-2 resources")["resources"]}
        for fname in (pdf_name, txt_name, zip_name):
            assert res_map[fname]["onlyoffice_supported"] is False, f"{fname} must be File Sync (not OnlyOffice)"

        fed_map = must_ok(*nc2.api("/api/v1/files/federated"), "files/federated")
        for fname in (pdf_name, txt_name, zip_name):
            r = res_map[fname]
            assert str(r["local_file_id"]) not in fed_map["by_file_id"], f"{fname} must not be hijacked in Files map"
            st_res, res_info = nc2.api(f"/api/v1/files/resolve?file_id={r['local_file_id']}&path={urllib.parse.quote('/Federation/' + fname)}")
            assert st_res == 200 and res_info.get("federated") is False, f"{fname} resolveFile must return federated=false"
            st_sess, sess = nc2.api(f"/api/v1/resources/{r['resource_uid']}/session")
            assert st_sess == 200 and sess["status"] == "file_sync" and sess["onlyoffice_supported"] is False

        # Trigger sync once in case streaming background pull hasn't finished yet, then wait for big zip
        zip_uid = res_map[zip_name]["resource_uid"]
        deadline = time.time() + 30
        synced_zip = False
        while time.time() < deadline:
            rlist = {x["resource_uid"]: x for x in must_ok(*nc2.api("/api/v1/resources"), "poll big zip")["resources"]}
            if rlist[zip_uid]["state"] == "synced":
                synced_zip = True
                break
            occ(2, ["mesh:sync"])
            time.sleep(1)
        assert synced_zip, f"Streaming pull did not complete for {zip_name}"

        # Download streamed big zip from Node-2 /api/v1/resources/{uid}/download and verify exact SHA-256
        dl_req = urllib.request.Request(
            f"{nc2.base_url}/index.php/apps/mesh_federation/api/v1/resources/{zip_uid}/download",
            headers={"Authorization": nc2.auth_header, "OCS-APIRequest": "true"},
        )
        with urllib.request.urlopen(dl_req, timeout=30) as dl_resp:
            dl_bytes = dl_resp.read()
        assert len(dl_bytes) == len(big_blob) and hashlib.sha256(dl_bytes).hexdigest() == big_sha, "Streamed ZIP SHA-256 mismatch"

        # Verify Origin NodeWrittenEvent auto-resync when overwriting PDF on Node-1 via WebDAV
        pdf_uid = res_map[pdf_name]["resource_uid"]
        nc1.webdav_put(pdf_name, pdf_v2)
        updated_ok = False
        deadline = time.time() + 20
        while time.time() < deadline:
            rlist = {x["resource_uid"]: x for x in must_ok(*nc2.api("/api/v1/resources"), "poll updated pdf")["resources"]}
            if int(rlist[pdf_uid]["revision"]) >= 2 and rlist[pdf_uid]["state"] == "synced":
                pdf_dl_req = urllib.request.Request(
                    f"{nc2.base_url}/index.php/apps/mesh_federation/api/v1/resources/{pdf_uid}/download",
                    headers={"Authorization": nc2.auth_header, "OCS-APIRequest": "true"},
                )
                with urllib.request.urlopen(pdf_dl_req, timeout=15) as pr:
                    if pr.read() == pdf_v2:
                        updated_ok = True
                        break
            occ(1, ["mesh:sync"])
            time.sleep(1)
        assert updated_ok, "Origin NodeWrittenEvent update did not replicate pdf_v2 to Node-2"
        print("Non-OnlyOffice File Sync (.pdf/.txt/.zip), streaming >4 MiB pull, /download, and Origin NodeWrittenEvent auto-resync verified!")
    finally:
        for ruid, fname in sync_cleanup:
            try:
                nc1.api(f"/api/v1/resources/{ruid}", "DELETE")
            except Exception:
                pass
            try:
                nc1.webdav_delete(fname)
            except Exception:
                pass

    # ------------------------------------------------------------------
    # SCENARIO 10: Local & Remote Group Sharing (tren, Cyrillic все, case-mismatch) & Principal Discovery API
    # ------------------------------------------------------------------
    print("\n[Scenario 10] Testing local/remote group sharing (tren / все / case fallback) and principal discovery API...")
    n1_uid = node_uids["Node-1"]
    for n_idx in (1, 2):
        occ(n_idx, ["group:add", "tren"], check=False)
        occ(n_idx, ["group:add", "все"], check=False)
        ensure_local_user(n_idx, "tren_user", "MeshTest_9472!Alpha")
        ensure_local_user(n_idx, "tren_member", "MeshTest_9472!Alpha")
        ensure_local_user(n_idx, "vse_member", "MeshTest_9472!Alpha")
        occ(n_idx, ["group:adduser", "tren", "tren_user"], check=False)
        occ(n_idx, ["group:adduser", "tren", "tren_member"], check=False)
        occ(n_idx, ["group:adduser", "все", "vse_member"], check=False)

    # Reset any prior bruteforce rows on nc1/nc2 so test logins are immediate
    for n_idx in (1, 2):
        docker_exec(f"nc{n_idx}-db", ["psql", "-U", "nextcloud", "-d", "nextcloud", "-c", "DELETE FROM oc_bruteforce_attempts;"], check=False)

    # Verify /api/v1/discovery/principals for BOTH local ("This server") and remote (Node-2)
    disc_local = must_ok(*nc1.api(f"/api/v1/discovery/principals?node_uid={n1_uid}"), "discover local principals")
    assert disc_local["is_local"] is True and disc_local["discovery_available"] is True
    local_user_ids = {u["id"] for u in disc_local.get("users", [])}
    local_group_ids = {g["id"] for g in disc_local.get("groups", [])}
    assert {"admin", "tren_user", "tren_member"}.issubset(local_user_ids), f"Missing local users: {local_user_ids}"
    assert {"tren", "все"}.issubset(local_group_ids), f"Missing local groups: {local_group_ids}"

    disc_remote = must_ok(*nc1.api(f"/api/v1/discovery/principals?node_uid={n2_uid}"), "discover remote principals")
    assert disc_remote["is_local"] is False and disc_remote["discovery_available"] is True
    remote_user_ids = {u["id"] for u in disc_remote.get("users", [])}
    remote_group_ids = {g["id"] for g in disc_remote.get("groups", [])}
    assert {"admin", "user2", "tren_member"}.issubset(remote_user_ids), f"Missing remote users: {remote_user_ids}"
    assert {"editors", "tren", "все"}.issubset(remote_group_ids), f"Missing remote groups: {remote_group_ids}"

    nc1_tren_user = NextcloudClient(f"http://localhost:{args.base_port + 1}", "tren_user", "MeshTest_9472!Alpha")
    nc1_tren_member = NextcloudClient(f"http://localhost:{args.base_port + 1}", "tren_member", "MeshTest_9472!Alpha")
    nc1_vse_member = NextcloudClient(f"http://localhost:{args.base_port + 1}", "vse_member", "MeshTest_9472!Alpha")
    nc2_tren_member = NextcloudClient(f"http://localhost:{args.base_port + 2}", "tren_member", "MeshTest_9472!Alpha")
    nc2_vse_member = NextcloudClient(f"http://localhost:{args.base_port + 2}", "vse_member", "MeshTest_9472!Alpha")

    g_file_local = f"grp_local_{ts}.txt"
    g_file_remote = f"grp_remote_{ts}.txt"
    g_payload = b"group share verification content\n"
    grp_cleanup = []
    try:
        # 1) Local share on "This server" to direct user + group 'Tren' (case-insensitive) + Cyrillic group 'все'
        nc1.webdav_put(g_file_local, g_payload)
        lf_local = next(f for f in must_ok(*nc1.api("/api/v1/local-files"), "list local grp file")["files"] if f["name"] == g_file_local)
        uid_local = must_ok(*nc1.api("/api/v1/resources/publish", "POST", {"file_id": lf_local["id"]}), "publish local grp")["resource"]["resource_uid"]
        grp_cleanup.append((uid_local, g_file_local))

        must_ok(*nc1.api(f"/api/v1/resources/{uid_local}/share", "POST", {
            "target_node_uid": n1_uid, "principal_type": "user", "principal_id": "tren_user", "permissions": 3,
        }), "share local user tren_user")
        must_ok(*nc1.api(f"/api/v1/resources/{uid_local}/share", "POST", {
            "target_node_uid": n1_uid, "principal_type": "group", "principal_id": "Tren", "permissions": 3,
        }), "share local group Tren (case-insensitive)")
        must_ok(*nc1.api(f"/api/v1/resources/{uid_local}/share", "POST", {
            "target_node_uid": n1_uid, "principal_type": "group", "principal_id": "все", "permissions": 3,
        }), "share local group все")

        assert nc1_tren_user.webdav_get(f"/Federation/{g_file_local}") == (200, g_payload)
        assert nc1_tren_member.webdav_get(f"/Federation/{g_file_local}") == (200, g_payload)
        assert nc1_vse_member.webdav_get(f"/Federation/{g_file_local}") == (200, g_payload)

        # Unshare group 'tren': tren_member must lose /Federation access, while tren_user (direct user share) keeps it
        local_res = next(r for r in must_ok(*nc1.api("/api/v1/resources"), "list for unshare")["resources"] if r["resource_uid"] == uid_local)
        tren_grp_share = next(s for s in local_res["shares"] if s["target_node_uid"] == n1_uid and s["principal_type"] == "group" and s["principal_id"] == "tren")
        must_ok(*nc1.api(f"/api/v1/resources/{uid_local}/shares/{tren_grp_share['id']}", "DELETE"), "unshare local group tren")
        assert nc1_tren_member.webdav_get(f"/Federation/{g_file_local}")[0] == 404, "Group member should lose access after group unshare"
        assert nc1_tren_user.webdav_get(f"/Federation/{g_file_local}") == (200, g_payload), "Direct user share must survive overlapping group unshare"

        # 2) Remote share to Node-2 groups 'TREN' (case-insensitive) and 'все'
        nc1.webdav_put(g_file_remote, g_payload)
        lf_remote = next(f for f in must_ok(*nc1.api("/api/v1/local-files"), "list remote grp file")["files"] if f["name"] == g_file_remote)
        uid_remote = must_ok(*nc1.api("/api/v1/resources/publish", "POST", {"file_id": lf_remote["id"]}), "publish remote grp")["resource"]["resource_uid"]
        grp_cleanup.append((uid_remote, g_file_remote))

        must_ok(*nc1.api(f"/api/v1/resources/{uid_remote}/share", "POST", {
            "target_node_uid": n2_uid, "principal_type": "group", "principal_id": "TREN", "permissions": 3,
        }), "share remote group TREN")
        must_ok(*nc1.api(f"/api/v1/resources/{uid_remote}/share", "POST", {
            "target_node_uid": n2_uid, "principal_type": "group", "principal_id": "все", "permissions": 3,
        }), "share remote group все")

        assert nc2_tren_member.webdav_get(f"/Federation/{g_file_remote}") == (200, g_payload), "Node-2 tren_member missing file"
        assert nc2_vse_member.webdav_get(f"/Federation/{g_file_remote}") == (200, g_payload), "Node-2 vse_member missing file"
        print("Local & remote group sharing (tren / все / case-insensitive / overlap / discovery) verified!")
    finally:
        for ruid, fname in grp_cleanup:
            try:
                nc1.api(f"/api/v1/resources/{ruid}", "DELETE")
            except Exception:
                pass
            try:
                nc1.webdav_delete(fname)
            except Exception:
                pass

    print("\nALL SCENARIO TESTS PASSED.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
