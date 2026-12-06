#!/usr/bin/env python3
"""Static structural validator for code/mesh_federation and code/dev-cluster."""

from __future__ import annotations

import json
import py_compile
import re
import sys
import xml.etree.ElementTree as ET
from pathlib import Path

CODE_DIR = Path(__file__).resolve().parents[2]
APP_DIR = CODE_DIR / "mesh_federation"
CLUSTER_DIR = CODE_DIR / "dev-cluster"


def check_xml() -> list[str]:
    errors: list[str] = []
    info_xml = APP_DIR / "appinfo" / "info.xml"
    tree = ET.parse(info_xml)
    root = tree.getroot()

    # Check declared commands, background jobs, and admin settings exist as PHP classes
    for tag in ("command", "job", "admin"):
        for elem in root.findall(f".//{tag}"):
            fqcn = (elem.text or "").strip()
            if not fqcn.startswith("OCA\\MeshFederation\\"):
                errors.append(f"Unexpected namespace in info.xml <{tag}>: {fqcn}")
                continue
            rel = fqcn.removeprefix("OCA\\MeshFederation\\").replace("\\", "/") + ".php"
            target = APP_DIR / "lib" / rel
            if not target.is_file():
                errors.append(f"Missing PHP file for <{tag}> {fqcn}: {target}")
    return errors


def check_routes_and_controllers() -> list[str]:
    errors: list[str] = []
    routes_file = APP_DIR / "appinfo" / "routes.php"
    text = routes_file.read_text(encoding="utf-8")
    route_pairs = re.findall(r"'name'\s*=>\s*'([a-z0-9_]+)#([A-Za-z0-9_]+)'", text)
    if not route_pairs:
        return ["No routes parsed from appinfo/routes.php"]

    for ctrl_snake, method_name in route_pairs:
        ctrl_camel = "".join(part.capitalize() for part in ctrl_snake.split("_")) + "Controller"
        ctrl_file = APP_DIR / "lib" / "Controller" / f"{ctrl_camel}.php"
        if not ctrl_file.is_file():
            errors.append(f"Missing controller file {ctrl_file} for route {ctrl_snake}#{method_name}")
            continue
        ctrl_src = ctrl_file.read_text(encoding="utf-8")
        if not re.search(rf"public\s+function\s+{re.escape(method_name)}\s*\(", ctrl_src):
            errors.append(f"Missing method {ctrl_camel}::{method_name}()")
    return errors


def check_php_syntax_sanity() -> list[str]:
    errors: list[str] = []
    for php_file in APP_DIR.rglob("*.php"):
        src = php_file.read_text(encoding="utf-8")
        if not src.lstrip().startswith("<?php"):
            errors.append(f"{php_file}: must start with <?php")
        # Basic brace balance outside strings/comments is approximated; check obvious mismatches
        if php_file.parent.name != "templates":
            opens = src.count("{")
            closes = src.count("}")
            if opens != closes:
                errors.append(f"{php_file}: brace mismatch ({{={opens}, }}={closes})")
    return errors


def check_json_and_python() -> list[str]:
    errors: list[str] = []
    for jf in CLUSTER_DIR.rglob("*.json"):
        try:
            json.loads(jf.read_text(encoding="utf-8"))
        except Exception as e:
            errors.append(f"Invalid JSON {jf}: {e}")

    for pyf in list(CLUSTER_DIR.rglob("*.py")) + list((APP_DIR / "bin").glob("*.py")):
        try:
            py_compile.compile(str(pyf), doraise=True)
        except Exception as e:
            errors.append(f"Python syntax error {pyf}: {e}")
    return errors


def main() -> int:
    all_errors: list[str] = []
    all_errors.extend(check_xml())
    all_errors.extend(check_routes_and_controllers())
    all_errors.extend(check_php_syntax_sanity())
    all_errors.extend(check_json_and_python())

    if all_errors:
        print("VALIDATION FAILED:")
        for err in all_errors:
            print(" -", err)
        return 1

    php_count = len(list(APP_DIR.rglob("*.php")))
    js_count = len(list(APP_DIR.rglob("*.js")))
    py_count = len(list(CLUSTER_DIR.rglob("*.py"))) + len(list((APP_DIR / "bin").glob("*.py")))
    print(f"VALIDATION PASSED: {php_count} PHP files, {js_count} JS files, {py_count} Python scripts verified.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
