#!/usr/bin/env python3
"""Generate a docker-compose.yml and per-node configs for N independent Nextcloud + OnlyOffice nodes."""

from __future__ import annotations

import argparse
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent


def generate(nodes: int, ds_image: str, base_port: int) -> None:
    generated_dir = BASE_DIR / "generated"
    generated_dir.mkdir(parents=True, exist_ok=True)

    nginx_tpl = (BASE_DIR / "nginx" / "nextcloud.conf.template").read_text(encoding="utf-8")
    ds_local_tpl = (BASE_DIR / "onlyoffice" / "local.json").read_text(encoding="utf-8")

    services: list[str] = []
    volumes: list[str] = []

    for i in range(1, nodes + 1):
        node_dir = generated_dir / f"node{i}"
        (node_dir / "nginx").mkdir(parents=True, exist_ok=True)
        (node_dir / "onlyoffice").mkdir(parents=True, exist_ok=True)

        (node_dir / "nginx" / "default.conf").write_text(
            nginx_tpl.replace("__NODE_INDEX__", str(i)), encoding="utf-8"
        )
        (node_dir / "nginx" / "mf-maps.conf").write_text(
            "map $http_x_forwarded_proto $mf_the_scheme {\n"
            "    default $http_x_forwarded_proto;\n"
            '    ""      $scheme;\n'
            "}\n"
            "map $http_x_forwarded_host $mf_the_host {\n"
            "    default $http_x_forwarded_host;\n"
            '    ""      $http_host;\n'
            "}\n"
            "map $http_upgrade $mf_proxy_connection {\n"
            "    default upgrade;\n"
            '    ""      close;\n'
            "}\n",
            encoding="utf-8",
        )
        loc_inc = node_dir / "nginx" / "mf-locations.inc"
        if not loc_inc.exists():
            loc_inc.write_text("# populated by bootstrap_cluster.py\n", encoding="utf-8")

        jwt_secret = f"mesh_ds_secret_node_{i}"
        (node_dir / "onlyoffice" / "local.json").write_text(
            ds_local_tpl.replace("__JWT_SECRET__", jwt_secret), encoding="utf-8"
        )

        nc_port = base_port + i
        ds_port = base_port + 100 + i

        services.append(f"""
  nc{i}-db:
    image: postgres:14-alpine
    restart: unless-stopped
    environment:
      POSTGRES_DB: nextcloud
      POSTGRES_USER: nextcloud
      POSTGRES_PASSWORD: nc_db_pass_{i}
    volumes:
      - nc{i}_db_data:/var/lib/postgresql/data
    networks:
      - mesh_net

  nc{i}-redis:
    image: redis:7-alpine
    restart: unless-stopped
    networks:
      - mesh_net

  nc{i}-app:
    image: nextcloud:31-fpm
    restart: unless-stopped
    depends_on:
      - nc{i}-db
      - nc{i}-redis
    environment:
      POSTGRES_HOST: nc{i}-db
      POSTGRES_DB: nextcloud
      POSTGRES_USER: nextcloud
      POSTGRES_PASSWORD: nc_db_pass_{i}
      NEXTCLOUD_ADMIN_USER: admin
      NEXTCLOUD_ADMIN_PASSWORD: admin_pass_{i}
      NEXTCLOUD_TRUSTED_DOMAINS: "localhost 127.0.0.1 nc{i}-web nc{i}.mesh.local"
      REDIS_HOST: nc{i}-redis
    volumes:
      - nc{i}_html:/var/www/html
      - ../mesh_federation:/opt/mesh_federation:ro
      - ./php/zz-fpm-pool.conf:/usr/local/etc/php-fpm.d/zz-mesh-pool.conf:ro
    healthcheck:
      test: ["CMD", "php", "-r", "exit(@fsockopen('127.0.0.1', 9000) ? 0 : 1);"]
      interval: 5s
      timeout: 3s
      retries: 60
      start_period: 15s
    networks:
      - mesh_net

  nc{i}-web:
    image: nginx:1.26-alpine
    restart: unless-stopped
    depends_on:
      nc{i}-app:
        condition: service_healthy
    ports:
      - "{nc_port}:80"
    volumes:
      - nc{i}_html:/var/www/html:ro
      - ./generated/node{i}/nginx/default.conf:/etc/nginx/conf.d/default.conf:ro
      - ./generated/node{i}/nginx/mf-maps.conf:/etc/nginx/conf.d/mf-maps.conf:ro
      - ./generated/node{i}/nginx/mf-locations.inc:/etc/nginx/conf.d/mf-locations.inc
    networks:
      mesh_net:
        aliases:
          - nc{i}.mesh.local

  nc{i}-cron:
    image: nextcloud:31-fpm
    restart: unless-stopped
    depends_on:
      nc{i}-app:
        condition: service_healthy
    entrypoint: /cron.sh
    volumes:
      - nc{i}_html:/var/www/html
      - ../mesh_federation:/opt/mesh_federation:ro
    networks:
      - mesh_net

  ds{i}:
    image: {ds_image}
    restart: unless-stopped
    ports:
      - "{ds_port}:80"
    environment:
      JWT_ENABLED: "true"
      JWT_SECRET: "{jwt_secret}"
      JWT_HEADER: "Authorization"
    volumes:
      - ./generated/node{i}/onlyoffice/local.json:/etc/onlyoffice/documentserver/local-production-linux.json:ro
    networks:
      mesh_net:
        aliases:
          - ds{i}.mesh.local
""")
        volumes.extend([f"  nc{i}_db_data:", f"  nc{i}_html:"])

    compose = (
        "services:\n"
        + "\n".join(services)
        + "\nvolumes:\n"
        + "\n".join(volumes)
        + "\nnetworks:\n  mesh_net:\n    driver: bridge\n"
    )
    (BASE_DIR / "docker-compose.yml").write_text(compose, encoding="utf-8")
    print(f"Generated docker-compose.yml for {nodes} independent Nextcloud + OnlyOffice nodes.")


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--nodes", type=int, default=5, help="Number of Nextcloud+DS nodes (default: 5)")
    parser.add_argument(
        "--ds-image",
        default="ghcr.io/thomisus/onlyoffice-documentserver-unlimited:latest",
        help="OnlyOffice DocumentServer Docker image",
    )
    parser.add_argument("--base-port", type=int, default=8080, help="Base host port (nc1=8081, ds1=8181)")
    args = parser.parse_args()
    generate(args.nodes, args.ds_image, args.base_port)
