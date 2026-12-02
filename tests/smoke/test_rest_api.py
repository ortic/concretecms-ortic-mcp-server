"""Usage: python3 test_rest_api.py TOKEN_FILE (see tests/smoke/README.md).

Needs "REST API tools" enabled in the settings, with all scopes and without read-only mode.
"""
import json
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from mcp_client import Client  # noqa: E402

token = open(sys.argv[1]).read().strip()
c = Client(token)
failures = []


def check(label, is_error, payload, expect_error=False):
    ok = is_error == expect_error
    summary = json.dumps(payload)[:300] if not isinstance(payload, str) else payload[:300]
    print(("PASS " if ok else "FAIL ") + label + " -> " + summary)
    if not ok:
        failures.append(label)
    return payload


tools = {t["name"]: t for t in c.rpc("tools/list")["tools"]}
api = [name for name in tools if name.startswith("api_")]
print("REST API tools:", len(api), api)
if not api:
    sys.exit("No api_ tools: enable REST API tools in the settings.")
for name in ("api_get_page_by_id", "api_add_page", "api_delete_page_by_id"):
    if name not in tools:
        failures.append("missing " + name)
if not tools["api_get_page_by_id"]["annotations"]["readOnlyHint"] or tools["api_add_page"]["annotations"]["readOnlyHint"]:
    failures.append("readOnlyHint")
if "$ref" in json.dumps(list(tools.values())):
    failures.append("unresolved $ref in a tool schema")

check("api_get_system_info", *c.call("api_get_system_info"))
account = check("api_get_account", *c.call("api_get_account"))
home = check("api_get_page_by_id", *c.call("api_get_page_by_id", pageID=1, includes=["areas"]))
if "areas" not in home.get("data", {}):
    failures.append("includes ignored")
check("api_get_page_by_id missing page", *c.call("api_get_page_by_id", pageID=999999), expect_error=True)
check("api_get_page_by_id missing argument", *c.call("api_get_page_by_id"), expect_error=True)
check("api_get_pages", *c.call("api_get_pages", limit=2))
check("api_get_users", *c.call("api_get_users", limit=1))

created = check("api_add_page", *c.call("api_add_page", body={"parent": 1, "name": "MCP REST Test Page", "type": "page", "template": "full"}))
pid = created["data"]["id"]
updated = check("api_update_page_by_id", *c.call("api_update_page_by_id", pageID=pid, body={"name": "MCP REST Test Page Renamed"}))
if updated["data"]["name"] != "MCP REST Test Page Renamed":
    failures.append("update not applied")
check("api_add_block_to_page_area", *c.call("api_add_block_to_page_area", pageID=pid, areaHandle="Main", body={"type": "content", "value": {"content": "<p>Hello</p>"}}))
check("api_get_page_versions_by_page_id", *c.call("api_get_page_versions_by_page_id", pageID=pid))
check("api_delete_page_by_id", *c.call("api_delete_page_by_id", pageID=pid))
check("api_add_page invalid", *c.call("api_add_page", body={"parent": 1, "name": "", "type": "missing", "template": "full"}), expect_error=True)

# The request of the MCP call must be back in place for the other tools.
info = check("get_site_info after REST calls", *c.call("get_site_info"))
if info["connected_user"]["id"] != account["data"]["id"]:
    failures.append("REST API tools ran as another user")

print()
print("FAILURES:", failures if failures else "none")
sys.exit(1 if failures else 0)
