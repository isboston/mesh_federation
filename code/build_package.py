#!/usr/bin/env python3
"""Build a clean Nextcloud-ready .tar.gz archive of mesh_federation."""

from __future__ import annotations

import tarfile
import xml.etree.ElementTree as ET
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent
APP_DIR = BASE_DIR / "mesh_federation"
DOCS_SRC_DIR = BASE_DIR.parent / "docs"
DIST_DIR = BASE_DIR / "dist"

EXCLUDE_NAMES = {".git", ".gitignore", "__pycache__", ".DS_Store", "Thumbs.db"}
EXCLUDE_BUNDLED_DOCS = {"nextcloud-federation-analysis.md"}


def sync_docs() -> None:
    if not DOCS_SRC_DIR.is_dir():
        return
    target_dir = APP_DIR / "docs"
    target_dir.mkdir(parents=True, exist_ok=True)
    for existing in target_dir.glob("*.md"):
        if existing.name in EXCLUDE_BUNDLED_DOCS:
            existing.unlink()
    for md in DOCS_SRC_DIR.glob("*.md"):
        if md.name in EXCLUDE_BUNDLED_DOCS:
            continue
        (target_dir / md.name).write_bytes(md.read_bytes())
    ru_src = DOCS_SRC_DIR / "ru"
    if ru_src.is_dir():
        ru_dst = target_dir / "ru"
        ru_dst.mkdir(parents=True, exist_ok=True)
        for existing in ru_dst.glob("*.md"):
            if existing.name in EXCLUDE_BUNDLED_DOCS:
                existing.unlink()
        for md in ru_src.glob("*.md"):
            if md.name in EXCLUDE_BUNDLED_DOCS:
                continue
            (ru_dst / md.name).write_bytes(md.read_bytes())

    assets_src = DOCS_SRC_DIR / "assets"
    if assets_src.is_dir():
        assets_dst = target_dir / "assets"
        assets_dst.mkdir(parents=True, exist_ok=True)
        for asset in assets_src.iterdir():
            if asset.is_file():
                (assets_dst / asset.name).write_bytes(asset.read_bytes())

    for root_file in ("LICENSE", "NOTICE"):
        src_file = BASE_DIR.parent / root_file
        if src_file.is_file():
            (APP_DIR / root_file).write_bytes(src_file.read_bytes())


def read_app_version() -> str:
    info_xml = APP_DIR / "appinfo" / "info.xml"
    tree = ET.parse(info_xml)
    ver = tree.findtext("version")
    return (ver or "0.1.0").strip()


def build_tar_gz() -> Path:
    sync_docs()
    version = read_app_version()
    DIST_DIR.mkdir(parents=True, exist_ok=True)
    out_path = DIST_DIR / f"mesh_federation-{version}.tar.gz"

    file_count = 0
    with tarfile.open(out_path, "w:gz", format=tarfile.USTAR_FORMAT) as tf:
        for path in sorted(APP_DIR.rglob("*")):
            if any(part in EXCLUDE_NAMES for part in path.parts):
                continue
            rel = path.relative_to(APP_DIR).as_posix()
            arcname = f"mesh_federation/{rel}"
            info = tf.gettarinfo(str(path), arcname=arcname)
            info.uid = 0
            info.gid = 0
            info.uname = "www-data"
            info.gname = "www-data"
            info.mode = 0o755 if (path.is_dir() or path.parent.name == "bin") else 0o644
            if path.is_file():
                with path.open("rb") as f:
                    tf.addfile(info, f)
                file_count += 1
            else:
                tf.addfile(info)

    size_kb = out_path.stat().st_size / 1024
    print(f"Built {out_path} ({file_count} files, {size_kb:.1f} KiB)")
    return out_path


if __name__ == "__main__":
    build_tar_gz()
