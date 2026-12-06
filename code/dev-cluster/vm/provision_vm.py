#!/usr/bin/env python3
"""
Automate creation of an Ubuntu 22.04.5 LTS VirtualBox VM with Docker & Docker Compose
using official Ubuntu cloud-image + cloud-init NoCloud seed.iso.
"""

from __future__ import annotations

import argparse
import io
import os
import subprocess
import sys
import time
import urllib.request
from pathlib import Path

VBOXMANAGE = r"C:\Program Files\Oracle\VirtualBox\VBoxManage.exe"
CLOUD_VMDK_URL = "https://cloud-images.ubuntu.com/jammy/current/jammy-server-cloudimg-amd64.vmdk"


def run(cmd: list[str], check: bool = True) -> subprocess.CompletedProcess[str]:
    print(">", " ".join(cmd))
    return subprocess.run(cmd, text=True, capture_output=True, check=check)


def ensure_pycdlib():
    try:
        import pycdlib  # noqa: F401
    except ImportError:
        run([sys.executable, "-m", "pip", "install", "--quiet", "pycdlib"])


def ensure_ssh_key(key_path: Path) -> str:
    pub_path = Path(str(key_path) + ".pub")
    if not key_path.exists():
        key_path.parent.mkdir(parents=True, exist_ok=True)
        run(["ssh-keygen", "-t", "ed25519", "-N", "", "-f", str(key_path)])
    return pub_path.read_text(encoding="utf-8").strip()


def build_seed_iso(iso_path: Path, vm_name: str, ssh_pubkey: str) -> None:
    import pycdlib

    meta_data = f"instance-id: {vm_name}-01\nlocal-hostname: {vm_name}\n".encode("utf-8")

    # Ubuntu password hash for fallback console login ("ubuntu")
    user_data = f"""#cloud-config
users:
  - name: ubuntu
    sudo: ALL=(ALL) NOPASSWD:ALL
    groups: users, admin, sudo, docker
    shell: /bin/bash
    lock_passwd: false
    plain_text_passwd: ubuntu
    ssh_authorized_keys:
      - {ssh_pubkey}
chpasswd:
  expire: false
ssh_pwauth: true
package_update: true
packages:
  - ca-certificates
  - curl
  - gnupg
  - git
  - python3
  - python3-pip
  - jq
runcmd:
  - |
    if [ ! -f /swapfile ]; then
      fallocate -l 4G /swapfile
      chmod 600 /swapfile
      mkswap /swapfile
      swapon /swapfile
      echo '/swapfile none swap sw 0 0' >> /etc/fstab
    fi
  - install -m 0755 -d /etc/apt/keyrings
  - curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
  - chmod a+r /etc/apt/keyrings/docker.asc
  - echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo $VERSION_CODENAME) stable" > /etc/apt/sources.list.d/docker.list
  - apt-get update
  - DEBIAN_FRONTEND=noninteractive apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
  - usermod -aG docker ubuntu
  - systemctl enable --now docker
  - mkdir -p /opt/mesh-federation
  - chown -R ubuntu:ubuntu /opt/mesh-federation
""".encode("utf-8")

    iso = pycdlib.PyCdlib()
    iso.new(interchange_level=3, joliet=3, rock_ridge="1.09", vol_ident="CIDATA")

    iso.add_fp(
        io.BytesIO(meta_data),
        len(meta_data),
        iso_path="/METADATA.;1",
        joliet_path="/meta-data",
        rr_name="meta-data",
    )
    iso.add_fp(
        io.BytesIO(user_data),
        len(user_data),
        iso_path="/USERDATA.;1",
        joliet_path="/user-data",
        rr_name="user-data",
    )
    iso.write(str(iso_path))
    iso.close()


def download_vmdk(dest: Path) -> None:
    dest.parent.mkdir(parents=True, exist_ok=True)
    if dest.exists() and dest.stat().st_size > 500_000_000:
        print(f"Using cached image: {dest}")
        return
    tmp = Path(str(dest) + ".part")
    print(f"Downloading {CLOUD_VMDK_URL} -> {dest} ...")
    with urllib.request.urlopen(CLOUD_VMDK_URL, timeout=60) as resp, open(tmp, "wb") as fh:
        total = int(resp.headers.get("Content-Length", "0"))
        downloaded = 0
        last_pct = -1
        while True:
            chunk = resp.read(1024 * 1024)
            if not chunk:
                break
            fh.write(chunk)
            downloaded += len(chunk)
            if total > 0:
                pct = int(downloaded * 100 / total)
                if pct // 10 != last_pct // 10:
                    last_pct = pct
                    print(f"  {pct}% ({downloaded // (1024*1024)} / {total // (1024*1024)} MB)")
    tmp.replace(dest)


def vm_exists(vm_name: str) -> bool:
    res = run([VBOXMANAGE, "list", "vms"], check=True)
    return f'"{vm_name}"' in res.stdout


def wait_for_ssh(ssh_key: Path, port: int, timeout_sec: int = 300) -> None:
    deadline = time.time() + timeout_sec
    while time.time() < deadline:
        res = run(
            [
                "ssh",
                "-i", str(ssh_key),
                "-o", "StrictHostKeyChecking=no",
                "-o", "UserKnownHostsFile=/dev/null",
                "-o", "ConnectTimeout=5",
                "-p", str(port),
                "ubuntu@127.0.0.1",
                "echo ready",
            ],
            check=False,
        )
        if res.returncode == 0 and "ready" in res.stdout:
            return
        time.sleep(5)
    raise RuntimeError("Timed out waiting for SSH on VM")


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--name", default="mesh-docker")
    parser.add_argument("--base-dir", default=r"D:\VB-VM's")
    parser.add_argument("--ram-mb", type=int, default=8192)
    parser.add_argument("--cpus", type=int, default=4)
    parser.add_argument("--disk-mb", type=int, default=51200)
    parser.add_argument("--ssh-port", type=int, default=2222)
    parser.add_argument("--base-port", type=int, default=8080)
    args = parser.parse_args()

    ensure_pycdlib()

    base_dir = Path(args.base_dir)
    vm_dir = base_dir / args.name
    img_cache = base_dir / "_images" / "jammy-server-cloudimg-amd64.vmdk"
    vdi_path = vm_dir / f"{args.name}.vdi"
    seed_iso = vm_dir / "seed.iso"
    ssh_key = Path.home() / ".ssh" / "mesh_docker_ed25519"

    ssh_pubkey = ensure_ssh_key(ssh_key)

    if vm_exists(args.name):
        print(f"VM '{args.name}' already exists.")
    else:
        download_vmdk(img_cache)
        run([VBOXMANAGE, "createvm", "--name", args.name, "--ostype", "Ubuntu22_LTS_64", "--basefolder", str(base_dir), "--register"])

        if not vdi_path.exists():
            run([VBOXMANAGE, "clonemedium", "disk", str(img_cache), str(vdi_path), "--format", "VDI"])
            run([VBOXMANAGE, "modifymedium", "disk", str(vdi_path), "--resize", str(args.disk_mb)])

        build_seed_iso(seed_iso, args.name, ssh_pubkey)
        run([
            VBOXMANAGE, "modifyvm", args.name,
            "--memory", str(args.ram_mb),
            "--cpus", str(args.cpus),
            "--vram", "16",
            "--acpi", "on",
            "--ioapic", "on",
            "--rtcuseutc", "on",
            "--graphicscontroller", "vmsvga",
            "--nic1", "nat",
            "--natpf1", f"ssh,tcp,127.0.0.1,{args.ssh_port},,22",
        ])

        # Forward Nextcloud ports (base+1..base+5) and OnlyOffice DS ports (base+101..base+105)
        for idx in range(1, 6):
            nc_p = args.base_port + idx
            ds_p = args.base_port + 100 + idx
            run([VBOXMANAGE, "modifyvm", args.name, "--natpf1", f"nc{idx},tcp,127.0.0.1,{nc_p},,{nc_p}"])
            run([VBOXMANAGE, "modifyvm", args.name, "--natpf1", f"ds{idx},tcp,127.0.0.1,{ds_p},,{ds_p}"])

        run([VBOXMANAGE, "storagectl", args.name, "--name", "SATA", "--add", "sata", "--controller", "IntelAhci", "--portcount", "2"])
        run([VBOXMANAGE, "storageattach", args.name, "--storagectl", "SATA", "--port", "0", "--device", "0", "--type", "hdd", "--medium", str(vdi_path)])
        run([VBOXMANAGE, "storageattach", args.name, "--storagectl", "SATA", "--port", "1", "--device", "0", "--type", "dvddrive", "--medium", str(seed_iso)])

    state_res = run([VBOXMANAGE, "showvminfo", args.name, "--machinereadable"])
    if 'VMState="running"' not in state_res.stdout:
        run([VBOXMANAGE, "startvm", args.name, "--type", "headless"])

    print(f"Waiting for SSH on 127.0.0.1:{args.ssh_port} ...")
    wait_for_ssh(ssh_key, args.ssh_port, timeout_sec=360)

    print("Waiting for cloud-init (Docker installation) to complete...")
    subprocess.run([
        "ssh", "-i", str(ssh_key),
        "-o", "StrictHostKeyChecking=no",
        "-o", "UserKnownHostsFile=/dev/null",
        "-p", str(args.ssh_port),
        "ubuntu@127.0.0.1",
        "cloud-init status --wait && docker --version && docker compose version && free -h && df -h /",
    ], check=True)
    print("VM is ready with Docker!")
    return 0


if __name__ == "__main__":
    sys.exit(main())
