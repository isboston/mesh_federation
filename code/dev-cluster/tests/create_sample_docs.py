#!/usr/bin/env python3
"""
Generate valid minimal OOXML .xlsx and .docx test files, upload them to Node-1 via WebDAV,
publish them in Mesh Federation, and share them with all connected peer nodes.
"""

from __future__ import annotations

import argparse
import base64
import io
import json
import subprocess
import urllib.request
import zipfile
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent.parent


def make_xlsx_bytes() -> bytes:
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, "w", zipfile.ZIP_DEFLATED) as z:
        z.writestr(
            "[Content_Types].xml",
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            '<Default Extension="xml" ContentType="application/xml"/>'
            '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            "</Types>",
        )
        z.writestr(
            "_rels/.rels",
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            "</Relationships>",
        )
        z.writestr(
            "xl/workbook.xml",
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            '<sheets><sheet name="MeshTest" sheetId="1" r:id="rId1"/></sheets>'
            "</workbook>",
        )
        z.writestr(
            "xl/_rels/workbook.xml.rels",
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            "</Relationships>",
        )
        z.writestr(
            "xl/worksheets/sheet1.xml",
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            "<sheetData>"
            '<row r="1">'
            '<c r="A1" t="inlineStr"><is><t>Node</t></is></c>'
            '<c r="B1" t="inlineStr"><is><t>Status</t></is></c>'
            '<c r="C1" t="inlineStr"><is><t>Counter</t></is></c>'
            "</row>"
            '<row r="2">'
            '<c r="A2" t="inlineStr"><is><t>Node-1</t></is></c>'
            '<c r="B2" t="inlineStr"><is><t>Ready</t></is></c>'
            '<c r="C2"><v>100</v></c>'
            "</row>"
            "</sheetData>"
            "</worksheet>",
        )
    return buf.getvalue()


def make_docx_bytes() -> bytes:
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, "w", zipfile.ZIP_DEFLATED) as z:
        z.writestr(
            "[Content_Types].xml",
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            '<Default Extension="xml" ContentType="application/xml"/>'
            '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            "</Types>",
        )
        z.writestr(
            "_rels/.rels",
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            "</Relationships>",
        )
        z.writestr(
            "word/document.xml",
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            "<w:body>"
            "<w:p><w:r><w:t>Mesh Federation Co-Editing Test Document (DOCX)</t></w:r></w:p>"
            "<w:p><w:r><w:t>Edit this document simultaneously across Node-1, Node-2, and Node-3.</t></w:r></w:p>"
            "</w:body>"
            "</w:document>",
        )
    return buf.getvalue()


def occ(node_idx: int, args: list[str]) -> str:
    full = [
        "docker", "compose", "exec", "-T", f"nc{node_idx}-app",
        "su", "-s", "/bin/sh", "www-data", "-c", "php occ " + " ".join(args),
    ]
    res = subprocess.run(full, cwd=BASE_DIR, capture_output=True, text=True, check=True)
    return res.stdout


def api(port: int, path: str, user: str, password: str, method: str = "GET", body: dict | None = None) -> dict:
    url = f"http://localhost:{port}/index.php/apps/mesh_federation{path}"
    data = json.dumps(body).encode("utf-8") if body is not None else None
    req = urllib.request.Request(url, data=data, method=method)
    auth = base64.b64encode(f"{user}:{password}".encode("utf-8")).decode("ascii")
    req.add_header("Authorization", f"Basic {auth}")
    req.add_header("OCS-APIRequest", "true")
    req.add_header("Accept", "application/json")
    if data is not None:
        req.add_header("Content-Type", "application/json")
    with urllib.request.urlopen(req, timeout=15) as resp:
        return json.loads(resp.read().decode("utf-8"))


def webdav_put(port: int, filename: str, user: str, password: str, content: bytes) -> None:
    url = f"http://localhost:{port}/remote.php/dav/files/{user}/{filename}"
    req = urllib.request.Request(url, data=content, method="PUT")
    auth = base64.b64encode(f"{user}:{password}".encode("utf-8")).decode("ascii")
    req.add_header("Authorization", f"Basic {auth}")
    with urllib.request.urlopen(req, timeout=15) as resp:
        if resp.status not in (200, 201, 204):
            raise RuntimeError(f"WebDAV PUT failed: {resp.status}")


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--nodes", type=int, default=3)
    parser.add_argument("--base-port", type=int, default=8080)
    args = parser.parse_args()

    samples = [
        ("test_table.xlsx", make_xlsx_bytes()),
        ("test_document.docx", make_docx_bytes()),
    ]

    peer_uids = {
        i: json.loads(occ(i, ["mesh:status"]))["local_node"]["node_uid"]
        for i in range(2, args.nodes + 1)
    }

    for fname, content in samples:
        webdav_put(args.base_port + 1, fname, "admin", "admin_pass_1", content)

    files_resp = api(args.base_port + 1, "/api/v1/local-files", "admin", "admin_pass_1")
    by_name = {f["name"]: f for f in files_resp.get("files", [])}

    for fname, _ in samples:
        f = by_name[fname]
        pub = api(
            args.base_port + 1,
            "/api/v1/resources/publish",
            "admin",
            "admin_pass_1",
            method="POST",
            body={"file_id": f["id"], "failover_mode": "priority_quorum", "priority": 10},
        )
        ruid = pub["resource"]["resource_uid"]
        for i, puid in peer_uids.items():
            api(
                args.base_port + 1,
                f"/api/v1/resources/{ruid}/share",
                "admin",
                "admin_pass_1",
                method="POST",
                body={
                    "target_node_uid": puid,
                    "principal_type": "user",
                    "principal_id": "admin",
                    "permissions": 3,
                    "priority": i * 10,
                },
            )
        print(f"Ready: {fname} -> resource_uid={ruid}")
        for i in range(1, args.nodes + 1):
            print(f"  Node-{i}: http://localhost:{args.base_port + i}/index.php/apps/mesh_federation/editor/{ruid}")


if __name__ == "__main__":
    main()
