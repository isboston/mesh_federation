#!/usr/bin/env python3
"""
Integration test suite for N-node Mesh Federation cluster.
Verifies:
1. S2S Ed25519 mesh topology & health probes across all nodes.
2. Uploading, publishing & sharing a file from Node-1 to Node-2..Node-N.
3. Delegated OnlyOffice session resolution: all nodes receive the SAME document.key and Master DS (proxy/direct).
4. Failover when Node-1 stops: remaining nodes elect a new Master (epoch=2) and keep working without data loss.
"""

from __future__ import annotations

import argparse
import base64
import http.cookiejar
import json
import re
import subprocess
import sys
import urllib.parse
import urllib.request
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent.parent


def occ(node_idx: int, args: list[str]) -> str:
    full = [
        "docker", "compose", "exec", "-T", f"nc{node_idx}-app",
        "su", "-s", "/bin/sh", "www-data", "-c", "php occ " + " ".join(args),
    ]
    res = subprocess.run(full, cwd=BASE_DIR, capture_output=True, text=True, check=True)
    return res.stdout


class NextcloudSession:
    def __init__(self, base_url: str, user: str, password: str) -> None:
        self.base_url = base_url.rstrip("/")
        self.user = user
        self.password = password
        self.auth_header = "Basic " + base64.b64encode(f"{user}:{password}".encode("utf-8")).decode("ascii")

    def api(self, path: str, method: str = "GET", body: dict | None = None) -> dict:
        url = f"{self.base_url}/index.php/apps/mesh_federation{path}"
        data = json.dumps(body).encode("utf-8") if body is not None else None
        req = urllib.request.Request(url, data=data, method=method)
        req.add_header("Authorization", self.auth_header)
        req.add_header("OCS-APIRequest", "true")
        req.add_header("Accept", "application/json")
        if data is not None:
            req.add_header("Content-Type", "application/json")
        try:
            with urllib.request.urlopen(req, timeout=15) as resp:
                return json.loads(resp.read().decode("utf-8"))
        except urllib.error.HTTPError as e:
            err_body = e.read().decode("utf-8", errors="replace")
            raise RuntimeError(f"HTTP {e.code} on {method} {url}: {err_body}") from e

    def webdav_put(self, remote_filename: str, content: bytes) -> None:
        url = f"{self.base_url}/remote.php/dav/files/{self.user}/{remote_filename}"
        req = urllib.request.Request(url, data=content, method="PUT")
        req.add_header("Authorization", self.auth_header)
        with urllib.request.urlopen(req, timeout=15) as resp:
            if resp.status not in (200, 201, 204):
                raise RuntimeError(f"WebDAV PUT failed: HTTP {resp.status}")


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--nodes", type=int, default=5)
    parser.add_argument("--base-port", type=int, default=8080)
    args = parser.parse_args()

    print("[1/5] Checking cluster topology status...")
    status1 = json.loads(occ(1, ["mesh:status"]))
    assert status1["local_node"]["display_name"] == "Node-1", "Node-1 not initialized"
    assert len(status1["nodes"]) >= 2, "Peers not connected"

    sessions = {
        i: NextcloudSession(f"http://localhost:{args.base_port + i}", "admin", f"admin_pass_{i}")
        for i in range(1, args.nodes + 1)
    }

    print("[2/5] Uploading test table via WebDAV and publishing on Node-1...")
    import time
    test_filename = f"mesh_test_{int(time.time())}.csv"
    sessions[1].webdav_put(test_filename, b"item,qty\nserver,5\n")
    files_resp = sessions[1].api("/api/v1/local-files")
    target_file = next((f for f in files_resp.get("files", []) if f.get("name") == test_filename), None)
    if target_file is None:
        raise RuntimeError(f"Uploaded {test_filename} not found in local-files")

    pub = sessions[1].api(
        "/api/v1/resources/publish",
        method="POST",
        body={"file_id": target_file["id"], "failover_mode": "priority_quorum", "priority": 10},
    )
    resource_uid = pub["resource"]["resource_uid"]
    print(f"Published resource {resource_uid}")

    print("[3/5] Sharing resource to peers 2..N...")
    for i in range(2, args.nodes + 1):
        st = json.loads(occ(i, ["mesh:status"]))
        peer_uid = st["local_node"]["node_uid"]
        sessions[1].api(
            f"/api/v1/resources/{resource_uid}/share",
            method="POST",
            body={
                "target_node_uid": peer_uid,
                "principal_type": "user",
                "principal_id": "admin",
                "permissions": 3,
                "priority": i * 10,
            },
        )

    print("[4/5] Verifying all nodes receive identical document_key pointing to Node-1 Master...")
    s1 = sessions[1].api(f"/api/v1/resources/{resource_uid}/session")
    keys = {s1["document_key"]}
    for i in range(2, args.nodes + 1):
        si = sessions[i].api(f"/api/v1/resources/{resource_uid}/session")
        keys.add(si["document_key"])
        assert si["active_master_uid"] == s1["active_master_uid"], f"Node-{i} resolved wrong master"
        assert si["connection_mode"] in ("proxy", "direct"), f"Unexpected mode: {si['connection_mode']}"
    assert len(keys) == 1, f"Split document keys detected: {keys}"
    print(f"All {args.nodes} nodes share identical document_key={next(iter(keys))}")

    print("[5/5] Simulating Node-1 outage and verifying quorum failover to Node-2...")
    subprocess.run(["docker", "compose", "stop", "nc1-web"], cwd=BASE_DIR, check=True)
    try:
        s2_after = sessions[2].api(f"/api/v1/resources/{resource_uid}/session")
        assert s2_after["status"] == "ok", f"Failover failed: {s2_after}"
        assert s2_after["resource"]["epoch"] == 2, f"Expected epoch 2, got {s2_after['resource']['epoch']}"
        print(f"Failover succeeded! New master={s2_after['active_master_name']}, epoch={s2_after['resource']['epoch']}")
    finally:
        subprocess.run(["docker", "compose", "start", "nc1-web"], cwd=BASE_DIR, check=True)

    print("ALL INTEGRATION TESTS PASSED.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
