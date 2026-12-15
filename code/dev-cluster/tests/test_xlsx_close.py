"""Verify the final ONLYOFFICE save from two federated browser sessions."""

import io
import time
from uuid import uuid4

from openpyxl import load_workbook
from playwright.sync_api import expect, sync_playwright

from create_sample_docs import make_xlsx_bytes
from test_scenarios import NextcloudClient, ensure_local_user, must_ok


def open_editor(browser, client, uid):
    page = browser.new_page()
    page.set_default_timeout(90000)
    page.goto(f"{client.base_url}/index.php/login")
    page.locator('input[name="user"]').fill(client.user)
    page.locator('input[name="password"]').fill(client.password)
    page.locator('button[type="submit"]').click()
    page.wait_for_url("**/apps/**")
    page.goto(f"{client.base_url}/index.php/apps/mesh_federation/editor/{uid}")
    editor = page.frame_locator("iframe[name=frameEditor]")
    expect(editor.locator("#ce-cell-content")).to_have_value("Node", timeout=90000)
    return page


def select_cell(page, cell):
    editor = page.frame_locator("iframe[name=frameEditor]")
    name = editor.locator("#ce-cell-name")
    name.click()
    name.press("Control+a")
    name.press_sequentially(cell)
    name.press("Enter")
    return editor.locator("#ce-cell-content")


def edit(page, cell, previous, value):
    formula = select_cell(page, cell)
    expect(formula).to_have_value(previous)
    print(cell, formula.evaluate("el => el.ownerDocument.activeElement.outerHTML.slice(0,160)"), flush=True)
    page.context.grant_permissions(["clipboard-read", "clipboard-write"])
    page.evaluate("(text) => navigator.clipboard.writeText(text)", value)
    page.keyboard.press("Control+v")
    expect(formula).to_have_value(value)
    page.keyboard.press("Enter")


def main():
    owner = NextcloudClient("http://localhost:8081", "admin", "admin_pass_1")
    peer = NextcloudClient("http://localhost:8082", "admin", "admin_pass_2")
    user = NextcloudClient(peer.base_url, "user2", "user2_pass_2")
    ensure_local_user(2, user.user, user.password)
    filename = f"close-{uuid4().hex}.xlsx"
    owner.webdav_put(filename, make_xlsx_bytes())
    files = must_ok(*owner.api("/api/v1/local-files"), "list files")["files"]
    file_id = next(f["id"] for f in files if f["name"] == filename)
    resource = must_ok(*owner.api("/api/v1/resources/publish", "POST", {"file_id": file_id}), "publish")
    uid = resource["resource"]["resource_uid"]
    path = f"/api/v1/resources/{uid}"
    nodes = must_ok(*owner.api("/api/v1/topology"), "topology")["nodes"]
    target = next(n["node_uid"] for n in nodes if n["display_name"] == "Node-2")
    for sender, recipient in [(owner, peer), (peer, user)]:
        must_ok(*sender.api(path + "/share", "POST", {
            "target_node_uid": target, "principal_type": "user",
            "principal_id": recipient.user, "permissions": 3,
        }), "share workbook")

    with sync_playwright() as pw:
        browser = pw.chromium.launch()
        first = open_editor(browser, owner, uid)
        last = open_editor(browser, user, uid)
        edit(first, "A1", "Node", "OwnerEdit")
        edit(last, "B1", "Status", "PeerEdit")
        expect(select_cell(last, "A1")).to_have_value("OwnerEdit", timeout=30000)
        expect(select_cell(first, "B1")).to_have_value("PeerEdit", timeout=30000)
        first.close()
        last.close()
        browser.close()

    deadline = time.monotonic() + 120
    while time.monotonic() < deadline:
        events = must_ok(*owner.api(path + "/audit"), "read audit")["audit"]
        if any(e["event_type"] == "document_saved" for e in events):
            status, data = owner.webdav_get(filename)
            assert status == 200, f"WebDAV GET returned {status}"
            sheet = load_workbook(io.BytesIO(data)).active
            values = sheet["A1"].value, sheet["B1"].value
            assert values == ("OwnerEdit", "PeerEdit"), f"Final XLSX contains {values!r}"
            return
        time.sleep(1)
    raise AssertionError("Final save callback did not arrive")


if __name__ == "__main__":
    main()
