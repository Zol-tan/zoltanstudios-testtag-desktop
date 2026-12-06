# Retest reminder tests. Run server/tests/reminders_setup.sh first.
import json, urllib.request, urllib.parse, subprocess, re, os, sys, html as htmlmod
B="http://127.0.0.1:8792/api/reminders.php"; W="/tmp/remt"; TOK="TESTAPITOKEN"
fails=[]
def check(label, cond, extra=""):
    print(("PASS " if cond else "FAIL ")+label+((" -- "+str(extra)[:300]) if not cond else ""))
    if not cond: fails.append(label)
def req(action, query=None, body=None, token=TOK, method=None):
    q=urllib.parse.urlencode(dict({"action":action}, **(query or {})))
    h={"Content-Type":"application/json"}
    if token: h["Authorization"]="Bearer "+token
    r=urllib.request.Request(B+"?"+q, data=json.dumps(body).encode() if body is not None else None, headers=h, method=method)
    try: resp=urllib.request.urlopen(r, timeout=30); return resp.status, json.loads(resp.read())
    except urllib.error.HTTPError as e: return e.code, json.loads(e.read() or b"{}")
def mails():
    t=open(W+"/mailbox").read()
    return [m for m in t.split("=====MAIL=====") if m.strip()]
def body_html(m):
    # multipart: plain then html; html is 8bit
    i=m.find("<!DOCTYPE html>"); return m[i:m.find("</html>",i)+7] if i>=0 else ""

c,d=req("due", token=None); check("no auth -> 401", c==401)
c,d=req("due", token="WRONG"); check("bad token -> 401", c==401)
c,d=req("due", {"days":30}); rows={r["jobId"]:r for r in d["data"]["rows"]}
check("lists A (due in 5), C (3, no email), D (overdue, opted out), E (20), H (generator)", set(rows)=={"jA","jC","jD","jE","jH"}, sorted(rows))
check("older job at same site (jA0) not listed", "jA0" not in rows)
check("200 days out (jF) and 200 overdue (jG) not listed", "jF" not in rows and "jG" not in rows)
check("A email from the client's portal account", rows["jA"]["email"]=="sam@acmecafe.test" and rows["jA"]["firstName"]=="Sam", rows["jA"])
check("A has 3 items", rows["jA"]["itemCount"]==3)
check("C has no email, phone kept", rows["jC"]["email"]=="" and rows["jC"]["phone"]=="0400 111 222")
check("D opted out", rows["jD"]["optedOut"] is True)
check("sorted by due", [r["jobId"] for r in d["data"]["rows"]][0]=="jD")

c,d=req("preview", {"jobId":"jA"}); p=d["data"]
check("preview subject", p["subject"].startswith("Your test and tag is due on "), p["subject"])
h=p["html"]
check("preview names site, due date, items, cert, phone, book button", all(x in h for x in ["1 Main St, Coburg","ZS000101","3</li>","0411 866 761","Book your retest","Hi Sam,"]), h[:400])
check("preview has stop link and sender footer (ABN)", "Stop retest reminders" in h and "ABN" in h)
c,d=req("preview", {"jobId":"jD"}); check("overdue wording", "was due on" in d["data"]["subject"] and "overdue" in d["data"]["html"])
c,d=req("preview", {"jobId":"jH"}); check("generator wording", "generator inspection" in d["data"]["subject"] and "The generator we inspected" in d["data"]["html"] and "Hi Hal," in d["data"]["html"])

open(W+"/mailbox","w").close()
c,d=req("send", body={"jobIds":["jA","jC","jD"]})
res={r["jobId"]:r for r in d["data"]["results"]}
check("A sent", res["jA"]["status"]=="sent", res)
check("C skipped: no email", res["jC"]["status"]=="skipped" and "No email" in res["jC"]["reason"])
check("D skipped: unsubscribed", res["jD"]["status"]=="skipped" and "Unsubscribed" in res["jD"]["reason"])
ms=mails(); check("exactly one email went out, to Sam", len(ms)==1 and "To: sam@acmecafe.test" in ms[0] or (len(ms)==1 and "sam@acmecafe.test" in ms[0]), [m[:200] for m in ms])
c,d=req("due", {"days":30}); rows={r["jobId"]:r for r in d["data"]["rows"]}
check("A now shows remindedAt", bool(rows["jA"]["remindedAt"]))
c,d=req("send", body={"jobIds":["jA"]}); check("send A again -> skipped (already)", d["data"]["results"][0]["status"]=="skipped" and "Already" in d["data"]["results"][0]["reason"])
c,d=req("send", body={"jobIds":["jA"], "force":True}); check("force resend works", d["data"]["results"][0]["status"]=="sent")
check("two emails now", len(mails())==2)
c,d=req("send", body={"jobIds":[]}); check("empty send refused", c==400)
c,d=req("send", body={"jobIds":["nope"]}); check("unknown job skipped", d["data"]["results"][0]["status"]=="skipped")
c,d=req("send", method="GET"); check("send needs POST", c in (400,405))

# Unsubscribe link from the real email
m=body_html(mails()[-1]); link=htmlmod.unescape(re.search(r'href="([^"]*action=unsubscribe[^"]*)"', m).group(1))
g=urllib.request.urlopen(link, timeout=20).read().decode()
check("unsubscribe GET shows a button, doesn't opt out", "Yes, stop reminders" in g)
c,d=req("due", {"days":30}); check("still subscribed after GET (link scanners safe)", {r["jobId"]:r for r in d["data"]["rows"]}["jA"]["optedOut"] is False)
t=urllib.parse.parse_qs(urllib.parse.urlparse(link).query)["t"][0]
pg=urllib.request.urlopen(urllib.request.Request(link, data=urllib.parse.urlencode({"t":t}).encode(), method="POST"), timeout=20).read().decode()
check("unsubscribe POST confirms", "You're unsubscribed" in pg or "unsubscribed" in pg)
c,d=req("due", {"days":30}); check("A now opted out", {r["jobId"]:r for r in d["data"]["rows"]}["jA"]["optedOut"] is True)
bad=urllib.request.urlopen(B+"?action=unsubscribe&t=deadbeefdeadbeefdeadbeefdeadbeef", timeout=20).read().decode()
check("unknown token -> friendly page", "not recognised" in bad)
c,d=req("optouts"); check("optouts lists sam + dana", {o["email"] for o in d["data"]}=={"sam@acmecafe.test","dana@deedental.test"})
c,d=req("optin", body={"email":"sam@acmecafe.test"}); c,d=req("optouts"); check("optin removes", {o["email"] for o in d["data"]}=={"dana@deedental.test"})

# Digest (cron, CLI)
open(W+"/mailbox","w").close()
env=dict(os.environ)
out=subprocess.run(["php","-d","sendmail_path="+W+"/sendmail.sh", W+"/www/api/reminders.php","digest"],capture_output=True,text=True,cwd=W+"/www/api")
check("digest CLI runs", out.returncode==0, out.stdout+out.stderr)
ms=mails(); check("digest emailed admin once", len(ms)==1 and "admin@example.test" in ms[0], [m[:300] for m in ms])
dh=body_html(ms[0]) if ms else ""
check("digest lists Bob (no email, phone) and Hal; not Sam (reminded), not Dana (unsubscribed), not Eve (20 days)",
      "Bob Builds" in dh and "0400 111 222" in dh and "Hal Hire" in dh and "Acme Cafe" not in dh and "Dee Dental" not in dh and "Eve" not in dh, dh[:800])
check("digest links to the app's reminders", "testtag-app.html#reminders" in dh)
out=subprocess.run(["php","-d","sendmail_path="+W+"/sendmail.sh", W+"/www/api/reminders.php","digest"],capture_output=True,text=True,cwd=W+"/www/api")
check("second digest run sends nothing", out.returncode==0 and len(mails())==1)
# Any time frame, typed addresses
open(W+"/mailbox","w").close()
c,d=req("send", body={"jobIds":["jE"]}); check("Eve (due in 20 days) can be sent now", d["data"]["results"][0]["status"]=="sent", d)
c,d=req("send", body={"jobIds":["jC"], "to":{"jC":"Bob@BobBuilds.test"}}); r=d["data"]["results"][0]
check("Bob (no email on file) sent to a typed address", r["status"]=="sent" and r["to"]=="bob@bobbuilds.test", r)
check("typed address used in the email", any("bob@bobbuilds.test" in m for m in mails()))
c,d=req("send", body={"jobIds":["jC"], "to":{"jC":"not-an-email"}, "force":True}); r=d["data"]["results"][0]
check("bad typed address refused", r["status"]=="skipped" and "valid" in r["reason"], r)
c,d=req("send", body={"jobIds":["jC"], "to":{"jC":"dana@deedental.test"}, "force":True}); r=d["data"]["results"][0]
check("typed address that unsubscribed is still respected", r["status"]=="skipped" and "Unsubscribed" in r["reason"], r)
c,d=req("due", {"days":365}); ids365={r["jobId"] for r in d["data"]["rows"]}
check("12-month range includes Fay (200 days)", "jF" in ids365)
log=open(W+"/server.log").read()
check("no PHP warnings/notices in server log", not re.search(r"PHP (Warning|Notice|Deprecated|Fatal)", log), re.findall(r"PHP (?:Warning|Notice|Deprecated|Fatal).*", log)[:3])
print(f"\n{len(fails)} failed")
