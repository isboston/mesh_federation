#!/usr/bin/env python3
"""Initialize N nodes in docker-compose, enable mesh_federation, wire peer graph, and apply Nginx proxy snippets."""

from __future__ import annotations

import argparse
import json
import subprocess
import time
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent


def docker_exec(service: str, cmd: list[str]) -> str:
    full = ["docker", "compose", "exec", "-T", service] + cmd
    res = subprocess.run(full, cwd=BASE_DIR, capture_output=True, text=True, check=True)
    return res.stdout


def occ(node_idx: int, args: list[str]) -> str:
    return docker_exec(f"nc{node_idx}-app", ["su", "-s", "/bin/sh", "www-data", "-c", "php occ " + " ".join(args)])


def wait_for_node(node_idx: int) -> None:
    for _ in range(60):
        try:
            out = occ(node_idx, ["status", "--output=json"])
            data = json.loads(out)
            if data.get("installed"):
                return
        except Exception:
            pass
        time.sleep(3)
    raise RuntimeError(f"Node nc{node_idx} did not finish installation in time.")


def build_edges(nodes: int, topology: str) -> list[tuple[int, int]]:
    edges: list[tuple[int, int]] = []
    if topology == "star":
        for i in range(2, nodes + 1):
            edges.append((1, i))
            edges.append((i, 1))
    elif topology == "ring":
        for i in range(1, nodes + 1):
            nxt = (i % nodes) + 1
            edges.append((i, nxt))
            edges.append((nxt, i))
    elif topology == "full":
        for i in range(1, nodes + 1):
            for j in range(1, nodes + 1):
                if i != j:
                    edges.append((i, j))
    elif topology == "partial":
        # Star to 1 + cross links (2<->3 and 4<->5 if present)
        for i in range(2, nodes + 1):
            edges.append((1, i))
            edges.append((i, 1))
        if nodes >= 3:
            edges.extend([(2, 3), (3, 2)])
        if nodes >= 5:
            edges.extend([(4, 5), (5, 4)])
    return sorted(set(edges))


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--nodes", type=int, default=5)
    parser.add_argument("--topology", choices=["star", "ring", "partial", "full"], default="partial")
    parser.add_argument("--mode", choices=["proxy", "direct"], default="proxy")
    parser.add_argument("--base-port", type=int, default=8080, help="Base host port (nc1=8081, ds1=8181)")
    args = parser.parse_args()

    node_tokens: dict[int, str] = {}

    for i in range(1, args.nodes + 1):
        print(f"Waiting for nc{i}...")
        wait_for_node(i)
        docker_exec(
            f"nc{i}-app",
            [
                "sh",
                "-c",
                "rm -rf /var/www/html/custom_apps/mesh_federation && "
                "cp -r /opt/mesh_federation /var/www/html/custom_apps/mesh_federation && "
                "chown -R www-data:www-data /var/www/html/custom_apps/mesh_federation",
            ],
        )
        occ(i, ["app:enable", "mesh_federation"])
        occ(i, ["upgrade"])
        occ(i, ["background:cron"])
        occ(i, ["config:system:set", "allow_local_remote_servers", "--value=true", "--type=boolean"])
        occ(i, ["config:system:set", "trusted_domains", "5", f"--value=nc{i}-web"])
        occ(i, ["config:system:set", "trusted_domains", "6", f"--value=nc{i}.mesh.local"])
        docker_exec(f"nc{i}-app", ["sh", "-c", "kill -USR2 1"])  # Reload php-fpm OPcache cleanly

        # Install & configure official onlyoffice app for local file opening
        try:
            occ(i, ["app:install", "onlyoffice"])
        except subprocess.CalledProcessError:
            occ(i, ["app:enable", "onlyoffice"])
        occ(i, ["config:app:set", "onlyoffice", "DocumentServerUrl", f"--value=http://localhost:{args.base_port + 100 + i}/"])
        occ(i, ["config:app:set", "onlyoffice", "DocumentServerInternalUrl", f"--value=http://ds{i}/"])
        occ(i, ["config:app:set", "onlyoffice", "StorageUrl", f"--value=http://nc{i}-web/"])
        occ(i, ["config:app:set", "onlyoffice", "jwt_secret", f"--value=mesh_ds_secret_node_{i}"])
        occ(i, ["config:app:set", "onlyoffice", "jwt_header", "--value=Authorization"])

        token = f"bootstrap_token_node_{i}"
        out = occ(i, [
            "mesh:node:init",
            f"--name=Node-{i}",
            f"--base-url=http://nc{i}-web",
            f"--ds-public-url=http://localhost:{args.base_port + 100 + i}",
            f"--ds-internal-url=http://ds{i}",
            f"--ds-jwt-secret=mesh_ds_secret_node_{i}",
            f"--bootstrap-token={token}",
        ])
        node_tokens[i] = token
        print(f"Initialized Node-{i}: {out.strip()}")

    edges = build_edges(args.nodes, args.topology)
    for src, dst in edges:
        occ(src, [
            "mesh:peer:add",
            f"--url=http://nc{dst}-web",
            f"--token={node_tokens[dst]}",
            f"--mode={args.mode}",
        ])
        print(f"Linked Node-{src} -> Node-{dst} ({args.mode})")

    for i in range(1, args.nodes + 1):
        snippet = occ(i, ["mesh:nginx:config"])
        map_lines: list[str] = []
        loc_lines: list[str] = []
        in_loc = False
        for line in snippet.splitlines():
            if "# 2) Include the location blocks" in line or (
                not in_loc and line.startswith(("location ", "# Peer:", "# Local DS:"))
            ):
                in_loc = True
            if in_loc:
                loc_lines.append(line)
            else:
                map_lines.append(line)
        nginx_dir = BASE_DIR / "generated" / f"node{i}" / "nginx"
        (nginx_dir / "mf-maps.conf").write_text("\n".join(map_lines) + "\n", encoding="utf-8")
        (nginx_dir / "mf-locations.inc").write_text("\n".join(loc_lines) + "\n", encoding="utf-8")
        docker_exec(f"nc{i}-web", ["nginx", "-s", "reload"])
        print(f"Reloaded Nginx on nc{i}-web with DS proxy routes and upstream keepalive.")


if __name__ == "__main__":
    main()
