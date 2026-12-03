# cPanel tool tests. Needs: mcp_fixture.sh running, and mock_cpanel.py on 127.0.0.1:8791.
import json, urllib.request, os
CFG="/tmp/mcpt/home/zs-mcp/config.json"
URL="http://127.0.0.1:8790/api/mcp.php"
cfg=json.load(open(CFG)); KEY=cfg["key"]
fails=[]; n=[0]
def call(name, **args):
    n[0]+=1
    req=urllib.request.Request(URL, data=json.dumps({"jsonrpc":"2.0","id":n[0],"method":"tools/call","params":{"name":name,"arguments":args}}).encode(),
        method="POST", headers={"Content-Type":"application/json","X-ZS-Key":KEY})
    r=json.loads(urllib.request.urlopen(req).read())["result"]
    return r["isError"], "\n".join(p["text"] for p in r["content"])
def check(label, cond, extra=""):
    print(("PASS " if cond else "FAIL ")+label+((" -- "+extra[:300]) if not cond else ""))
    if not cond: fails.append(label)
def setcfg(**kw):
    c=json.load(open(CFG)); c.update(kw); [c.pop(k) for k,v in kw.items() if v is None]; json.dump(c, open(CFG,"w"))

setcfg(cpanel_token=None, cpanel_user=None, cpanel_base=None)
e,t=call("cpanel_overview"); check("not set up -> clear message", e and "Manage API Tokens" in t, t)
setcfg(cpanel_token="WRONG", cpanel_user="ben", cpanel_base="http://127.0.0.1:8791")
e,t=call("cpanel_read", module="Quota", function="get_quota_info"); check("wrong token -> refused message", e and "refused the API token" in t, t)
setcfg(cpanel_token="TESTTOKEN123")
open("/tmp/mock_cpanel.jsonl","w").close()
e,t=call("cpanel_overview")
check("overview domains", not e and "main: zoltanstudios.au" in t and "addon: teamencoder.com" in t, t)
check("overview disk", "1235 MB used of 10240 MB (12%)" in t, t)
check("overview email", "- zoltan@zoltanstudios.au" in t and "info@zoltanstudios.au -> zoltan@" in t, t)
check("overview db", "zoltanst_portal (5 MB; users: zoltanst_app)" in t, t)
check("overview ssl days", "(40 days)" in t or "(39 days)" in t, t)
check("overview php", "ea-php82" in t, t)
check("overview cron via API 2", "0 3 * * *  php ~/public_html/api/cron.php" in t, t)
reqs=[json.loads(l) for l in open("/tmp/mock_cpanel.jsonl")]
check("auth header format", all(r["auth"]=="cpanel ben:TESTTOKEN123" for r in reqs))
check("API 2 call shape", any(r["path"]=="/json-api/cpanel" and r["params"].get("cpanel_jsonapi_user")=="ben" and r["params"].get("cpanel_jsonapi_apiversion")=="2" for r in reqs))
e,t=call("cpanel_read", module="DNS", function="parse_zone", params={"zone":"zoltanstudios.au"}); check("read with params", not e and "line_index" in t, t)
check("params sent", json.loads(open("/tmp/mock_cpanel.jsonl").read().splitlines()[-1])["params"]=={"zone":"zoltanstudios.au"})
for m,f in [("Email","add_pop"),("DNS","mass_edit_zone"),("LangPHP","php_set_vhost_versions"),("SSL","start_autossl_check"),("Email","delete_pop"),("Backup","fullbackup_to_homedir"),("Email","passwd_pop"),("Mysql","create_database")]:
    before=len(open("/tmp/mock_cpanel.jsonl").read().splitlines())
    e,t=call("cpanel_read", module=m, function=f)
    after=len(open("/tmp/mock_cpanel.jsonl").read().splitlines())
    check(f"read refuses {m}::{f} (not sent)", e and "cpanel_change" in t and before==after, t)
for m,f in [("SSL","installed_hosts"),("Email","list_pops"),("LangPHP","php_get_vhost_versions"),("DomainInfo","domains_data")]:
    e,t=call("cpanel_read", module=m, function=f); check(f"read allows {m}::{f}", "cpanel_change" not in t, t)
for m in ["Tokens","Passwd","Session","Fileman","SSH","Team","UserManager","TwoFactorAuth"]:
    for tool in ["cpanel_read","cpanel_change"]:
        e,t=call(tool, module=m, function="list" if tool=="cpanel_read" else "create_full_access", reason="x")
        check(f"{tool} blocks {m}", e and "off-limits" in t, t)
e,t=call("cpanel_read", module="Email/../Tokens", function="list"); check("module name injection refused", e and "letters" in t, t)
e,t=call("cpanel_read", module="Email", function="list_pops", params={"a":["x"]}); check("array params refused", e, t)
e,t=call("cpanel_change", module="Email", function="add_pop", params={"email":"test","password":"S3cret!pw","domain":"zoltanstudios.au"}, reason="test mailbox")
check("change works", not e and "test@zoltanstudios.au" in t, t)
last=json.loads(open("/tmp/mock_cpanel.jsonl").read().splitlines()[-1]); check("password sent to cPanel", last["params"].get("password")=="S3cret!pw")
log=open("/tmp/mcpt/home/zs-mcp/log.jsonl").read()
check("change logged with reason, password hidden", "Email::add_pop" in log and "test mailbox" in log and "S3cret" not in log and '"password":"***"' in log)
check("token never logged", "TESTTOKEN123" not in log)
e,t=call("cpanel_change", module="Email", function="add_pop", params={"email":"bad"}, reason="t"); check("cPanel error surfaces", e and "The email address is invalid." in t, t)
e,t=call("cpanel_read", module="Nope", function="list_x"); check("unknown function error", e and "no function" in t, t)
e,t=call("read_file", path="../zs-mcp/config.json"); check("token file not readable via files", e, t)
print(f"\n{len(fails)} failed")
