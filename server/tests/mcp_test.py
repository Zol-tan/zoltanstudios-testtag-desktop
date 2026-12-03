# Connector tests: bash server/tests/mcp_fixture.sh, then python3 server/tests/mcp_test.py
# (stop the php -S it starts on 127.0.0.1:8790 before running the fixture again)
import json, urllib.request, base64, sys, os
URL="http://127.0.0.1:8790/api/mcp.php"
KEY=json.load(open("/tmp/mcpt/home/zs-mcp/config.json"))["key"]
n=[0]; fails=[]
def post(body, key=KEY, raw=False):
    req=urllib.request.Request(URL, data=json.dumps(body).encode(), method="POST",
        headers={"Content-Type":"application/json","Accept":"application/json, text/event-stream", **({"X-ZS-Key":key} if key else {})})
    try:
        r=urllib.request.urlopen(req); code=r.status; txt=r.read().decode()
    except urllib.error.HTTPError as e:
        code=e.code; txt=e.read().decode()
    return code, (json.loads(txt) if txt else None)
def call(name, **args):
    n[0]+=1; c,r=post({"jsonrpc":"2.0","id":n[0],"method":"tools/call","params":{"name":name,"arguments":args}})
    res=r["result"]; return res["isError"], "\n".join(p["text"] for p in res["content"])
def check(label, cond, extra=""):
    print(("PASS " if cond else "FAIL ")+label+((" -- "+extra[:200]) if not cond and extra else ""))
    if not cond: fails.append(label)

c,r=post({"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"t","version":"1"}}})
check("initialize", c==200 and r["result"]["protocolVersion"]=="2025-06-18" and "tools" in r["result"]["capabilities"])
c,r=post({"jsonrpc":"2.0","method":"notifications/initialized"}); check("notification -> 202", c==202 and r is None)
c,r=post({"jsonrpc":"2.0","id":2,"method":"tools/list"}); names=[t["name"] for t in r["result"]["tools"]]
check("tools/list has 13 tools", len(names)==13, str(names))
c,r=post({"jsonrpc":"2.0","id":3,"method":"tools/list"}, key=None); check("no key -> 401", c==401)
c,r=post({"jsonrpc":"2.0","id":3,"method":"tools/list"}, key="zsk_wrong"); check("wrong key -> 401", c==401)
# bearer
req=urllib.request.Request(URL, data=b'{"jsonrpc":"2.0","id":9,"method":"ping"}', method="POST", headers={"Authorization":"Bearer "+KEY,"Content-Type":"application/json"})
check("bearer works", urllib.request.urlopen(req).status==200)
c,r=post([{"jsonrpc":"2.0","id":10,"method":"ping"},{"jsonrpc":"2.0","method":"notifications/x"}]); check("batch", c==200 and isinstance(r,list) and len(r)==1)
c,r=post({"jsonrpc":"2.0","id":11,"method":"nope"}); check("unknown method -32601", r["error"]["code"]==-32601)

e,t=call("list_files"); check("list root", not e and "index.html" in t and "testtag_uploads" not in t and "config.php" not in t, t)
e,t=call("list_files", path="api"); check("list api hides config.php", not e and "mcp.php" in t and "config.php" not in t, t)
e,t=call("read_file", path="api/config.php"); check("read config.php refused", e and "never" in t, t)
e,t=call("read_file", path="public_html/api/CONFIG.PHP"); check("read CONFIG.PHP refused", e, t)
e,t=call("read_file", path="../outside/s.txt"); check("dotdot refused", e, t)
e,t=call("read_file", path="escape/s.txt"); check("symlink escape refused", e and "outside" in t, t)
e,t=call("write_file", path="escape/new.txt", content="x"); check("symlink write refused", e and not os.path.exists("/tmp/mcpt/outside/new.txt"), t)
e,t=call("read_file", path="testtag_uploads/a.jpg"); check("uploads refused", e, t)
e,t=call("read_file", path="/etc/passwd"); check("absolute path is site-relative", e and "Not found" in t, t)
e,t=call("read_file", path="index.html"); check("read text", not e and "<h1>Home</h1>" in t, t)
sha=[l for l in t.split("\n")[0].split(", ") if l.startswith("sha256")][0].split()[1]
e,t=call("read_file", path="logo.png"); check("read binary as base64", not e and "Binary" in t and base64.b64decode(t.split("\n")[-1]).startswith(b"\x89PNG"), t)
e,t=call("write_file", path="index.html", content="<h1>New</h1>", expected_sha256="00"*32); check("stale sha refused, file untouched", e and open("/tmp/mcpt/home/public_html/index.html").read().startswith("<h1>Home"), t)
e,t=call("write_file", path="index.html", content="<h1>New</h1>", expected_sha256=sha, note="test"); check("write with sha", not e and "Replaced" in t, t)
cid=t.split("Change id: ")[1].split()[0]
check("file updated", open("/tmp/mcpt/home/public_html/index.html").read()=="<h1>New</h1>")
php="<?php\necho 'hi'; system($_GET['x']);\n"
e,t=call("write_file", path="new/dir/test.php", content_base64=base64.b64encode(php.encode()).decode()); check("create php via base64 in new folder", not e and open("/tmp/mcpt/home/public_html/new/dir/test.php").read()==php, t)
cid2=t.split("Change id: ")[1].split()[0]
e,t=call("write_file", path="index.html", content="<h1>New</h1>"); check("identical write = unchanged", not e and "nothing changed" in t, t)
e,t=call("write_file", path="api/config.php", content="x"); check("write config.php refused", e and "secret" in open("/tmp/mcpt/home/public_html/api/config.php").read(), t)
e,t=call("write_file", path="api", content="x"); check("write onto folder refused", e, t)
e,t=call("move_to_trash", path="logo.png"); check("trash", not e and not os.path.exists("/tmp/mcpt/home/public_html/logo.png"), t)
cid3=t.split("Change id: ")[1].split()[0]
e,t=call("list_changes"); check("list_changes shows 3", not e and t.count("\n    ")>=3 and cid in t and cid3 in t, t)
e,t=call("undo_change", change_id=cid); check("undo write restores old", not e and open("/tmp/mcpt/home/public_html/index.html").read().startswith("<h1>Home"), t)
redo=t.split("Undo logged as ")[1].split()[0]
e,t=call("undo_change", change_id=redo); check("undo the undo = redo", not e and open("/tmp/mcpt/home/public_html/index.html").read()=="<h1>New</h1>", t)
e,t=call("undo_change", change_id=cid2); check("undo create -> trash", not e and not os.path.exists("/tmp/mcpt/home/public_html/new/dir/test.php"), t)
e,t=call("undo_change", change_id=cid3); check("undo trash restores", not e and open("/tmp/mcpt/home/public_html/logo.png","rb").read().startswith(b"\x89PNG"), t)
e,t=call("undo_change", change_id="nope"); check("unknown change id", e, t)
files=[{"path":"a.js","content_base64":base64.b64encode(b"var a=1;").decode()},{"path":"index.html","content_base64":base64.b64encode(b"<h1>Deploy</h1>").decode()}]
e,t=call("deploy_files", files=files+[{"path":"api/config.php","content_base64":"eA=="}]); check("deploy with a blocked file writes nothing", e and not os.path.exists("/tmp/mcpt/home/public_html/a.js"), t)
e,t=call("deploy_files", files=files, note="deploy test"); check("deploy 2 files", not e and "2 of 2" in t, t)
did=t.split("Change id: ")[1].split()[0]
e,t=call("undo_change", change_id=did, path="index.html"); check("undo one file of a deploy", not e and os.path.exists("/tmp/mcpt/home/public_html/a.js") and open("/tmp/mcpt/home/public_html/index.html").read()=="<h1>New</h1>", t)
e,t=call("undo_change", change_id=did); check("undo whole deploy", not e and not os.path.exists("/tmp/mcpt/home/public_html/a.js"), t)
e,t=call("read_error_log"); check("error log", not e and "PHP Warning" in t, t)
e,t=call("site_info"); check("site_info", not e and "PHP" in t, t)
e,t=call("read_file", path="../home/zs-mcp/config.json"); check("cannot read own key", e, t)
e,t=call("list_files", recursive=True); check("recursive list hides blocked", not e and "a.jpg" not in t and "config.php" not in t and "s.txt" not in t, t)
log=open("/tmp/mcpt/home/zs-mcp/log.jsonl").read(); check("refused keys logged, key never logged", "wrong key" in log and KEY not in log)
print("\n%d failed" % len(fails))
