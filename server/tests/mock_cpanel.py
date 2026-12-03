# Tests: bash mcp_fixture.sh; python3 mock_cpanel.py & ; python3 mcp_test.py; python3 mcp_cpanel_test.py
# Stand-in for cPanel's UAPI (/execute) and API 2 (/json-api/cpanel) on 127.0.0.1:8791.
# Accepts "Authorization: cpanel ben:TESTTOKEN123"; logs every call to /tmp/mock_cpanel.jsonl.
import json, time
from http.server import BaseHTTPRequestHandler, HTTPServer
from urllib.parse import urlparse, parse_qs
NOW = int(time.time())
UAPI = {
 ("DomainInfo","list_domains"): {"main_domain":"zoltanstudios.au","addon_domains":["teamencoder.com"],"sub_domains":["shop.zoltanstudios.au"],"parked_domains":[]},
 ("Quota","get_quota_info"): {"megabytes_used":1234.5,"megabyte_limit":10240,"inodes_used":45678,"inode_limit":250000},
 ("Email","list_pops"): [{"email":"zoltan@zoltanstudios.au"},{"email":"ben@zoltanstudios.au"}],
 ("Email","list_forwarders"): [{"dest":"info@zoltanstudios.au","forward":"zoltan@zoltanstudios.au"}],
 ("Mysql","list_databases"): [{"database":"zoltanst_portal","disk_usage":5242880,"users":["zoltanst_app"]}],
 ("SSL","installed_hosts"): [{"domains":["zoltanstudios.au","www.zoltanstudios.au"],"certificate":{"not_after":NOW+40*86400,"issuer.organizationName":"Sectigo"}}],
 ("LangPHP","php_get_vhost_versions"): [{"vhost":"zoltanstudios.au","version":"ea-php82"}],
 ("DNS","parse_zone"): [{"record_type":"A","dname_b64":"QA==","data_b64":["MS4yLjMuNA=="],"line_index":5}],
 ("Email","add_pop"): "test@zoltanstudios.au",
}
class H(BaseHTTPRequestHandler):
    def log_message(self,*a): pass
    def do_POST(self):
        n=int(self.headers.get("Content-Length",0)); body=self.rfile.read(n).decode()
        params={k:v[0] for k,v in parse_qs(body, keep_blank_values=True).items()}
        path=urlparse(self.path).path
        open("/tmp/mock_cpanel.jsonl","a").write(json.dumps({"path":path,"params":params,"auth":self.headers.get("Authorization")})+"\n")
        if self.headers.get("Authorization")!="cpanel ben:TESTTOKEN123":
            self.send_response(401); self.send_header("Content-Type","text/html"); self.end_headers(); self.wfile.write(b"<html>Access denied</html>"); return
        if path=="/json-api/cpanel":
            m,f=params.get("cpanel_jsonapi_module"),params.get("cpanel_jsonapi_func")
            if (m,f)==("Cron","listcron"):
                out={"cpanelresult":{"event":{"result":1},"data":[{"minute":"0","hour":"3","day":"*","month":"*","weekday":"*","command":"php ~/public_html/api/cron.php","linekey":"1"},{"count":1}]}}
            else:
                out={"cpanelresult":{"event":{"result":0},"error":"Unknown API2 function","data":[]}}
        else:
            _,_,m,f=path.split("/")
            if (m,f)==("Email","add_pop") and params.get("email")=="bad":
                out={"status":0,"errors":["The email address is invalid."],"messages":None,"warnings":None,"data":None,"metadata":{}}
            elif (m,f) in UAPI:
                out={"status":1,"errors":None,"messages":None,"warnings":None,"data":UAPI[(m,f)],"metadata":{}}
            else:
                out={"status":0,"errors":[f"Failed to load module “{m}”: no function {f}"],"messages":None,"warnings":None,"data":None,"metadata":{}}
        b=json.dumps(out).encode(); self.send_response(200); self.send_header("Content-Type","application/json"); self.end_headers(); self.wfile.write(b)
HTTPServer(("127.0.0.1",8791),H).serve_forever()
